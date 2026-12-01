<?php
/**
 ***********************************************************************************************
 * Beitragsstand eines Mitglieds aus der Buchungshistorie (docs/konzept-ohne-profilfelder.md, 6.15.0)
 *
 * Reine Rechenlogik ohne Admidio: Aus den Positionen eines Mitglieds (eines Buchungskreises) werden die Werte
 * berechnet, die bisher in den Profilfeldern Beitrag, Beitragstext und Bezahlt standen, sowie der Stand je Jahr.
 * Gespeichert wird nichts.
 *
 * Arbeitsstand (workState) – entspricht dem, was syncWorkFields()/markPaid() bisher ins Profil geschrieben haben:
 *  - laufender Einzug (Positionen "exportiert"): Betrag und Text der exportierten Positionen, nicht bezahlt
 *  - sonst offene Positionen: deren Summe und Text, nicht bezahlt
 *  - sonst eingezogene Positionen des gewaehlten Jahres: deren Summe, bezahlt am letzten Einzugsdatum
 *  - sonst kein Beitrag
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

namespace Plugins\MembershipFee\classes\Bookings;

final class MemberAccount
{
    public const STATE_NONE = 'keine';
    public const STATE_OPEN = 'offen';
    public const STATE_IN_COLLECTION = 'im_einzug';
    public const STATE_PARTIAL = 'teilweise';
    public const STATE_PAID = 'bezahlt';

    /**
     * Arbeitsstand fuer Einzug und Anzeige (ersetzt die Profilfelder Beitrag, Beitragstext, Bezahlt).
     *
     * @param array<int, array<string, mixed>> $positions Positionen eines Mitglieds in einem Buchungskreis
     * @param int $year gewaehltes Jahr (fuer "bezahlt", wenn nichts mehr offen ist)
     * @return array{amount: ?float, positions: list<array<string, mixed>>, paid: string}
     *         amount null = kein Beitrag; positions = Grundlage des Beitragstextes; paid = Datum (Y-m-d) oder ''
     */
    public static function workState(array $positions, int $year): array
    {
        $exported = self::withStatus($positions, BookingStore::STATUS_EXPORTED);
        if (count($exported) > 0) {
            return array('amount' => self::sum($exported), 'positions' => $exported, 'paid' => '');
        }
        $open = self::withStatus($positions, BookingStore::STATUS_OPEN);
        if (count($open) > 0) {
            return array('amount' => self::sum($open), 'positions' => $open, 'paid' => '');
        }
        $collected = array_values(array_filter(self::withStatus($positions, BookingStore::STATUS_COLLECTED),
            static fn (array $position): bool => (int) $position['mfb_year'] === $year));
        if (count($collected) > 0) {
            $dates = array_map(static fn (array $position): string => substr((string) ($position['mfb_booking_date'] ?? ''), 0, 10), $collected);
            return array('amount' => self::sum($collected), 'positions' => $collected, 'paid' => (string) max($dates));
        }
        return array('amount' => null, 'positions' => array(), 'paid' => '');
    }

    /**
     * Naechste Lastschrift eines Mitglieds im gewaehlten Jahr (ab 7.0.0, docs/konzept-ohne-profilfelder.md E1/E4/E10).
     *
     * Eingezogen wird nur, was auf einer Lastschrift-Rechnung mit Einzugsdatum steht: Unter den offenen Positionen
     * zaehlen die, deren Rechnung Zahlart SEPA und ein Einzugsdatum hat. Je Mitglied gibt es einen Posten zum
     * fruehesten dieser Einzugsdaten mit allen offenen Positionen der Rechnungen zu diesem Datum (alle
     * Rechnungsnummern im Verwendungszweck). Positionen ohne Rechnung, auf Ueberweisungsrechnungen oder auf
     * Rechnungen mit spaeterem Einzugsdatum bleiben offen. Betrag 0 oder Gutschrift: keine Lastschrift.
     *
     * @param array<int, array<string, mixed>> $positions Positionen eines Mitglieds im Buchungskreis und Jahr
     * @param array<string, array<string, mixed>> $invoices Rechnungskoepfe nach Rechnungsnummer (mfi_method, mfi_due_date, mfi_sequence_type)
     * @return array{due: string, sequence: string, amount: float, positions: list<array<string, mixed>>, invoices: list<string>}|null
     *         sequence = Sequenztyp von Hand an der Rechnung ('' = automatisch)
     */
    public static function debit(array $positions, array $invoices): ?array
    {
        $byDate = array();
        foreach (self::withStatus($positions, BookingStore::STATUS_OPEN) as $position) {
            $invoiceNo = (string) ($position['mfb_invoice_no'] ?? '');
            $invoice = $invoices[$invoiceNo] ?? null;
            if ($invoiceNo === '' || $invoice === null || (string) $invoice['mfi_method'] !== BookingStore::METHOD_SEPA) {
                continue;
            }
            $due = substr((string) ($invoice['mfi_due_date'] ?? ''), 0, 10);
            if ($due === '') {
                continue;
            }
            $byDate[$due][] = $position;
        }
        if (count($byDate) === 0) {
            return null;
        }
        ksort($byDate);
        $due = (string) array_key_first($byDate);
        $chosen = $byDate[$due];
        $amount = self::sum($chosen);
        if ($amount < 0.005) {
            return null;
        }
        $numbers = array();
        $sequence = '';
        foreach ($chosen as $position) {
            $invoiceNo = (string) $position['mfb_invoice_no'];
            if (!in_array($invoiceNo, $numbers, true)) {
                $numbers[] = $invoiceNo;
                $sequence = $sequence !== '' ? $sequence : (string) ($invoices[$invoiceNo]['mfi_sequence_type'] ?? '');
            }
        }
        sort($numbers);
        return array('due' => $due, 'sequence' => $sequence, 'amount' => $amount, 'positions' => $chosen, 'invoices' => $numbers);
    }

    /**
     * Stand eines Mitglieds in einem Jahr (Beitragsanalyse, Beitragszahlungen).
     *
     * @param array<int, array<string, mixed>> $positions
     * @return array{total: float, open: float, exported: float, collected: float, cancelled: float, state: string, paid: string}
     *         total = Forderung des Jahres (ohne Storno); paid = letztes Einzugsdatum, wenn alles bezahlt ist
     */
    public static function yearSummary(array $positions, int $year): array
    {
        $sums = array(
            BookingStore::STATUS_OPEN => 0.0,
            BookingStore::STATUS_EXPORTED => 0.0,
            BookingStore::STATUS_COLLECTED => 0.0,
            BookingStore::STATUS_CANCELLED => 0.0
        );
        $counts = array_fill_keys(array_keys($sums), 0);
        $lastDate = '';
        foreach ($positions as $position) {
            if ((int) $position['mfb_year'] !== $year || !isset($sums[$position['mfb_status']])) {
                continue;
            }
            $sums[$position['mfb_status']] += (float) $position['mfb_amount'];
            $counts[$position['mfb_status']]++;
            if ($position['mfb_status'] === BookingStore::STATUS_COLLECTED) {
                $lastDate = max($lastDate, substr((string) ($position['mfb_booking_date'] ?? ''), 0, 10));
            }
        }
        $open = $counts[BookingStore::STATUS_OPEN] > 0;
        $exported = $counts[BookingStore::STATUS_EXPORTED] > 0;
        $collected = $counts[BookingStore::STATUS_COLLECTED] > 0;
        if ($collected && !$open && !$exported) {
            $state = self::STATE_PAID;
        } elseif ($collected) {
            $state = self::STATE_PARTIAL;
        } elseif ($exported) {
            $state = self::STATE_IN_COLLECTION;
        } elseif ($open) {
            $state = self::STATE_OPEN;
        } else {
            $state = self::STATE_NONE;
        }
        return array(
            'total' => round($sums[BookingStore::STATUS_OPEN] + $sums[BookingStore::STATUS_EXPORTED] + $sums[BookingStore::STATUS_COLLECTED], 2),
            'open' => round($sums[BookingStore::STATUS_OPEN], 2),
            'exported' => round($sums[BookingStore::STATUS_EXPORTED], 2),
            'collected' => round($sums[BookingStore::STATUS_COLLECTED], 2),
            'cancelled' => round($sums[BookingStore::STATUS_CANCELLED], 2),
            'state' => $state,
            'paid' => $state === self::STATE_PAID ? $lastDate : ''
        );
    }

    /**
     * Stand je Jahr fuer die Mitgliedersicht (Profil-Registerkarte, Kachel; docs/konzept-ohne-profilfelder.md, T-F7).
     *
     * @param array<int, array<string, mixed>> $positions Positionen eines Mitglieds in einem Buchungskreis
     * @return array<int, array{total: float, open: float, exported: float, collected: float, cancelled: float, state: string, paid: string}>
     *         Jahr => yearSummary(), nur Jahre mit Forderung (nicht nur Stornos), neuestes Jahr zuerst
     */
    public static function overview(array $positions): array
    {
        $years = array();
        foreach ($positions as $position) {
            $years[(int) $position['mfb_year']] = true;
        }
        krsort($years);

        $overview = array();
        foreach (array_keys($years) as $year) {
            $summary = self::yearSummary($positions, $year);
            if ($summary['state'] !== self::STATE_NONE) {
                $overview[$year] = $summary;
            }
        }
        return $overview;
    }

    /**
     * Abgleich Profilfelder ↔ Arbeitsstand fuer die Pruefung "Profilfelder ↔ Buchungshistorie".
     * Verglichen wird, was fuer den Einzug zaehlt: Betrag (nur wenn nicht bezahlt) und bezahlt/offen.
     *
     * @param string $profileFee Profilfeld Beitrag (wie gespeichert)
     * @param string $profilePaid Profilfeld Bezahlt (Y-m-d oder '')
     * @param array{amount: ?float, positions: list<array<string, mixed>>, paid: string} $state workState()
     * @return list<string> Abweichungen (Schluessel: fee, paid_open, unpaid_none)
     */
    public static function compare(string $profileFee, string $profilePaid, array $state): array
    {
        $fee = self::parseAmount($profileFee);
        $due = count(array_filter($state['positions'], static fn (array $position): bool => $position['mfb_status'] !== BookingStore::STATUS_COLLECTED)) > 0;
        $problems = array();
        if ($profilePaid !== '' && $due) {
            $problems[] = 'paid_open';
        } elseif ($profilePaid === '' && $fee !== null && abs($fee) >= 0.005 && !$due) {
            $problems[] = 'unpaid_none';
        } elseif ($profilePaid === '' && $due && abs(($fee ?? 0.0) - (float) $state['amount']) >= 0.005) {
            $problems[] = 'fee';
        }
        return $problems;
    }

    /**
     * Betrag aus einem Profilfeld ("12,50", "12.50", leer).
     */
    public static function parseAmount(string $value): ?float
    {
        $value = trim(str_replace(array(' ', "\u{a0}", '€'), '', $value));
        if ($value === '') {
            return null;
        }
        if (strpos($value, ',') !== false && strpos($value, '.') !== false) {
            $value = str_replace('.', '', $value);
        }
        $value = str_replace(',', '.', $value);
        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    /**
     * @param array<int, array<string, mixed>> $positions
     * @return list<array<string, mixed>>
     */
    private static function withStatus(array $positions, string $status): array
    {
        return array_values(array_filter($positions, static fn (array $position): bool => $position['mfb_status'] === $status));
    }

    /**
     * @param list<array<string, mixed>> $positions
     */
    private static function sum(array $positions): float
    {
        $sum = 0.0;
        foreach ($positions as $position) {
            $sum += (float) $position['mfb_amount'];
        }
        return round($sum, 2);
    }
}
