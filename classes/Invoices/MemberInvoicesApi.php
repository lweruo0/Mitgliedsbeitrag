<?php
/**
 ***********************************************************************************************
 * Schnittstelle Rechnungen: Belege eines Mitglieds per UUID auflisten und als PDF ausliefern
 *
 * Fuer andere Plugins (WpUserSync, REST-API fuer WordPress; docs/konzept-rechnungen-wordpress.md). Die Klasse
 * braucht nur ein geladenes Admidio ($gDb, $gCurrentOrgId) und keine Seite des Plugins.
 *
 * Regeln:
 *  - Nur Rechnungen der aktuellen Organisation, die auf das Mitglied lauten (mfi_usr_id).
 *  - Ausgeliefert wird immer der in Admidio abgelegte Beleg (wie system/invoice_file.php). Fehlt die Datei,
 *    wird sie erzeugt und abgelegt. Der Aufrufer speichert nichts.
 *  - Belege je Rechnung: die Rechnung, eine Mahnung (nach Ruecklastschrift) und die Stornorechnungen.
 *  - Rechnungen vor 7.0.0 ohne Stornorechnung, die storniert sind, liefern die Fassung mit Storno-Vermerk.
 *
 * Die Pruefung, ob der Anfragende das Mitglied ist, macht der Aufrufer (WordPress: angemeldeter Benutzer).
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

namespace Plugins\MembershipFee\classes\Invoices;

use Plugins\MembershipFee\classes\Bookings\CollectionScope;
use Plugins\MembershipFee\classes\Config\ConfigTable;
use Plugins\MembershipFee\classes\Work\WorkApiException;

final class MemberInvoicesApi
{
    public const TYPE_INVOICE = PdfBridge::TYPE_INVOICE;
    public const TYPE_DUNNING = PdfBridge::TYPE_DUNNING;
    public const TYPE_CANCELLATION = PdfBridge::TYPE_CANCELLATION;

    /** groesste ausgelieferte Datei (Base64 im JSON) */
    private const MAX_BYTES = 10 * 1024 * 1024;

    /**
     * Alle Rechnungen eines Mitglieds mit ihren Belegen, neueste zuerst.
     *
     * @return array{user_uuid: string, invoices: list<array<string, mixed>>}
     */
    public static function listInvoices(string $userUuid): array
    {
        $usrId = self::userIdByUuid($userUuid);
        $invoices = InvoiceStore::search(array('usr_ids' => array($usrId)));
        $numbers = array_map(static fn (array $i): string => (string) $i['mfi_invoice_no'], $invoices);
        $cancellations = array();
        foreach (CancellationStore::search(array('invoice_nos' => $numbers)) as $c) {
            $cancellations[(string) $c['mfc_invoice_no']][] = $c;
        }

        $result = array();
        foreach ($invoices as $invoice) {
            $result[] = self::invoiceEntry($invoice, $cancellations[(string) $invoice['mfi_invoice_no']] ?? array());
        }
        usort($result, static fn (array $a, array $b): int => array($b['date'], $b['number']) <=> array($a['date'], $a['number']));

        return array('user_uuid' => strtolower(trim($userUuid)), 'invoices' => $result);
    }

    /**
     * Einen Beleg des Mitglieds als PDF.
     *
     * @param string $type   rechnung | mahnung | storno
     * @param string $number Rechnungsnummer (rechnung, mahnung) oder Stornonummer (storno)
     * @return array{type: string, number: string, invoice_no: string, file_name: string, mime: string, size: int, sha256: string, content_base64: string}
     */
    public static function document(string $userUuid, string $type, string $number): array
    {
        $usrId = self::userIdByUuid($userUuid);
        $number = strtoupper(trim($number));

        if ($type === self::TYPE_CANCELLATION) {
            if (!InvoiceNumber::isValidCancellation($number)) {
                throw new WorkApiException('Invalid cancellation number.', 'validation_failed', 422);
            }
            $cancellation = CancellationStore::find($number);
            if ($cancellation === null || (int) $cancellation['mfc_usr_id'] !== $usrId) {
                throw new WorkApiException('Document not found.', 'document_not_found', 404);
            }
            $invoiceNo = (string) $cancellation['mfc_invoice_no'];
            $kind = (string) $cancellation['mfc_kind'];
            $file = (string) ($cancellation['mfc_pdf_file'] ?? '');
            if (PdfBridge::filePath($kind, $file) === '') {
                self::assertPdf(InvoiceService::createCancellationPdf($number));
                $file = (string) (CancellationStore::find($number)['mfc_pdf_file'] ?? '');
            }
            return self::file($type, $number, $invoiceNo, PdfBridge::filePath($kind, $file));
        }

        if ($type !== self::TYPE_INVOICE && $type !== self::TYPE_DUNNING) {
            throw new WorkApiException('Type must be rechnung, mahnung or storno.', 'validation_failed', 422);
        }
        if (!InvoiceNumber::isValid($number)) {
            throw new WorkApiException('Invalid invoice number.', 'validation_failed', 422);
        }
        $invoice = InvoiceStore::find($number);
        if ($invoice === null || (int) $invoice['mfi_usr_id'] !== $usrId) {
            throw new WorkApiException('Document not found.', 'document_not_found', 404);
        }
        $kind = (string) $invoice['mfi_kind'];

        if ($type === self::TYPE_DUNNING) {
            if ((string) ($invoice['mfi_dunning_date'] ?? '') === '') {
                throw new WorkApiException('Document not found.', 'document_not_found', 404);
            }
            $file = (string) ($invoice['mfi_dunning_file'] ?? '');
            if (PdfBridge::filePath($kind, $file) === '') {
                self::assertPdf(InvoiceService::createDunningPdf($number));
                $file = (string) (InvoiceStore::find($number)['mfi_dunning_file'] ?? '');
            }
            return self::file($type, $number, $number, PdfBridge::filePath($kind, $file));
        }

        $column = self::legacyCancelled($invoice) ? 'mfi_cancel_file' : 'mfi_pdf_file';
        $file = (string) ($invoice[$column] ?? '');
        if (PdfBridge::filePath($kind, $file) === '') {
            global $gCurrentOrgId;
            $config = new ConfigTable();
            $config->read();
            $service = new InvoiceService($config->config, CollectionScope::fromKey($kind, (int) $gCurrentOrgId));
            self::assertPdf($service->createPdf($number));
            $file = (string) (InvoiceStore::find($number)[$column] ?? '');
        }
        return self::file($type, $number, $number, PdfBridge::filePath($kind, $file));
    }

    /**
     * @param array<string, mixed>             $invoice       Zeile aus InvoiceStore::search()
     * @param list<array<string, mixed>>       $cancellations Stornorechnungen der Rechnung
     * @return array<string, mixed>
     */
    private static function invoiceEntry(array $invoice, array $cancellations): array
    {
        $number = (string) $invoice['mfi_invoice_no'];
        $status = (string) $invoice['status'];
        $dunning = (string) ($invoice['mfi_dunning_date'] ?? '') !== '';

        $documents = array(array(
            'type' => self::TYPE_INVOICE,
            'number' => $number,
            'date' => (string) $invoice['mfi_invoice_date'],
            'amount' => (float) $invoice['mfi_amount'],
        ));
        if ($dunning) {
            $documents[] = array(
                'type' => self::TYPE_DUNNING,
                'number' => $number,
                'date' => (string) $invoice['mfi_dunning_date'],
                'due_date' => (string) ($invoice['mfi_dunning_due'] ?? ''),
            );
        }
        foreach ($cancellations as $c) {
            $documents[] = array(
                'type' => self::TYPE_CANCELLATION,
                'number' => (string) $c['mfc_number'],
                'date' => (string) $c['mfc_date'],
                'amount' => -abs((float) $c['mfc_amount']),
                'reason' => (string) ($c['mfc_reason'] ?? ''),
            );
        }

        return array(
            'number' => $number,
            'kind' => $invoice['mfi_kind'] === CollectionScope::WORK ? 'arbeitsdienst' : 'beitrag',
            'year' => (int) $invoice['mfi_year'],
            'date' => (string) $invoice['mfi_invoice_date'],
            'due_date' => (string) ($invoice['mfi_due_date'] ?? ''),
            'amount' => (float) $invoice['mfi_amount'],
            'open_amount' => (float) $invoice['open_amount'],
            'status' => $status,
            'method' => (string) ($invoice['mfi_method'] ?? ''),
            // tatsaechlicher Zahlweg: Lastschrift, ausser das Mitglied ist fuer das Jahr auf Ueberweisung umgestellt
            // (Verschieben, Mahnung nach Ruecklastschrift); bei sepa ist due_date der Einzugstag
            'payment' => self::payment($invoice),
            'dunning' => $dunning && $status !== InvoiceStatus::PAID && $status !== InvoiceStatus::CANCELLED,
            'documents' => $documents,
        );
    }

    /**
     * Zahlweg der Rechnung: sepa oder transfer.
     *
     * @param array<string, mixed> $invoice Zeile aus InvoiceStore
     */
    private static function payment(array $invoice): string
    {
        if ((string) ($invoice['mfi_method'] ?? '') !== InvoicePlanner::METHOD_SEPA) {
            return 'transfer';
        }
        $override = PaymentMethodStore::get((int) $invoice['mfi_usr_id'], (int) $invoice['mfi_year'], (string) $invoice['mfi_kind']);
        return $override === InvoicePlanner::METHOD_MANUAL ? 'transfer' : 'sepa';
    }

    /**
     * Storniert und ohne Stornorechnung (vor 7.0.0): Beleg ist die Fassung mit Storno-Vermerk.
     *
     * @param array<string, mixed> $invoice Zeile aus InvoiceStore::find()
     */
    private static function legacyCancelled(array $invoice): bool
    {
        return $invoice['status'] === InvoiceStatus::CANCELLED
            && count(CancellationStore::byInvoice((string) $invoice['mfi_invoice_no'])) === 0;
    }

    /**
     * @return array{type: string, number: string, invoice_no: string, file_name: string, mime: string, size: int, sha256: string, content_base64: string}
     */
    private static function file(string $type, string $number, string $invoiceNo, string $path): array
    {
        if ($path === '') {
            throw new WorkApiException('PDF file is missing.', 'pdf_missing', 500);
        }
        $size = (int) filesize($path);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new WorkApiException('PDF file has an unexpected size.', 'pdf_missing', 500);
        }
        $content = (string) file_get_contents($path);
        return array(
            'type' => $type,
            'number' => $number,
            'invoice_no' => $invoiceNo,
            'file_name' => basename($path),
            'mime' => 'application/pdf',
            'size' => strlen($content),
            'sha256' => hash('sha256', $content),
            'content_base64' => base64_encode($content),
        );
    }

    private static function assertPdf(string $error): void
    {
        if ($error !== '') {
            throw new WorkApiException('PDF could not be created: ' . $error, 'pdf_failed', PdfBridge::isAvailable() ? 500 : 501);
        }
    }

    private static function userIdByUuid(string $userUuid): int
    {
        global $gDb;

        $userUuid = trim($userUuid);
        if ($userUuid === '') {
            throw new WorkApiException('User not found.', 'user_not_found', 404);
        }
        $usrId = (int) $gDb->queryPrepared('SELECT usr_id FROM ' . TBL_USERS . ' WHERE usr_uuid = ? AND usr_valid = true', array($userUuid))->fetchColumn();
        if ($usrId <= 0) {
            throw new WorkApiException('User not found.', 'user_not_found', 404);
        }
        return $usrId;
    }
}
