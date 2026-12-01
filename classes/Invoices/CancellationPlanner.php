<?php
/**
 ***********************************************************************************************
 * Welche stornierten Positionen eine Stornorechnung bekommen (ohne Datenbankzugriff)
 *
 * Eine Stornorechnung ist ein eigener Beleg mit eigener Nummer zu einer ausgestellten Rechnung, die selbst
 * unveraendert bleibt (docs/konzept-stornorechnungen.md). Sie entsteht, wenn Positionen einer Rechnung endgueltig
 * storniert werden. Keine Stornorechnung bekommen:
 *  - Positionen ohne Rechnungsnummer (noch nicht in Rechnung gestellt),
 *  - Positionen, die "erneut eingezogen" werden: die Forderung bleibt als neue offene Position auf derselben
 *    Rechnung, die Rechnung gilt weiter (z. B. nach einer Ruecklastschrift),
 *  - Positionen, die schon auf einer Stornorechnung stehen.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

namespace Plugins\MembershipFee\classes\Invoices;

final class CancellationPlanner
{
    /**
     * Gruppiert die stornierten Positionen je Rechnung.
     *
     * @param array<int, array<string, mixed>> $cancelled   eben stornierte Positionen (Stand vor dem Storno genuegt)
     * @param array<int, int>                  $recollected mfb_id der Positionen, die erneut eingezogen werden
     * @return array<string, array{year: int, amount: float, positions: list<array<string, mixed>>}>
     *         Rechnungsnummer => Positionen der Stornorechnung und Summe (Vorzeichen wie auf der Rechnung)
     */
    public static function plan(array $cancelled, array $recollected = array()): array
    {
        $recollected = array_map('intval', $recollected);
        $result = array();
        foreach ($cancelled as $position) {
            $invoiceNo = (string) ($position['mfb_invoice_no'] ?? '');
            if ($invoiceNo === '' || (string) ($position['mfb_cancel_no'] ?? '') !== ''
                || in_array((int) $position['mfb_id'], $recollected, true)) {
                continue;
            }
            $result[$invoiceNo] ??= array('year' => (int) $position['mfb_year'], 'amount' => 0.0, 'positions' => array());
            $result[$invoiceNo]['positions'][] = $position;
            $result[$invoiceNo]['amount'] = round($result[$invoiceNo]['amount'] + (float) $position['mfb_amount'], 2);
        }
        ksort($result);
        return $result;
    }
}
