<?php
/**
 ***********************************************************************************************
 * Pruefung "Offene Positionen frueherer Jahre" (ab 7.0.0, docs/konzept-ohne-profilfelder.md T-F8)
 *
 * Der Einzug wirkt nur fuer das gewaehlte Beitrags- bzw. Leistungsjahr (E10). Was aus einem frueheren Jahr noch
 * offen oder exportiert ist, wird deshalb nicht mehr nebenbei mit eingezogen und auch nicht mehr am Jahresende
 * geleert („Löschen am Jahresende“ entfaellt, E8). Diese Pruefung meldet solche Positionen je Mitglied und Jahr,
 * damit sie gezielt eingezogen, storniert oder erlassen werden.
 *
 * Die Klasse arbeitet nur mit uebergebenen Daten (ohne Datenbank) und ist dadurch testbar.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

namespace Plugins\MembershipFee\classes\Checks;

use Plugins\MembershipFee\classes\Bookings\BookingStore;

final class OldOpenPositionsCheck
{
    /**
     * @param array<int, array<string, mixed>> $positions Positionen eines Buchungskreises (beliebige Status und Jahre)
     * @param int $year Startjahr des Buchungskreises: gemeldet werden Positionen aelterer Jahre
     * @param string $today heutiges Datum (Y-m-d) fuer das Alter
     * @return list<array{usr_id: int, year: int, amount: float, count: int, exported: bool, invoices: list<string>, since: string, days: int}>
     *         je Mitglied und Jahr; since = aeltestes Rechnungs- bzw. Erfassungsdatum, days = Alter in Tagen
     */
    public static function evaluate(array $positions, int $year, string $today): array
    {
        $groups = array();
        foreach ($positions as $position) {
            $status = (string) $position['mfb_status'];
            $positionYear = (int) $position['mfb_year'];
            if ($positionYear >= $year || !in_array($status, array(BookingStore::STATUS_OPEN, BookingStore::STATUS_EXPORTED), true)) {
                continue;
            }
            $key = (int) $position['mfb_usr_id'] . '-' . $positionYear;
            if (!isset($groups[$key])) {
                $groups[$key] = array('usr_id' => (int) $position['mfb_usr_id'], 'year' => $positionYear, 'amount' => 0.0, 'count' => 0,
                    'exported' => false, 'invoices' => array(), 'since' => '', 'days' => 0);
            }
            $groups[$key]['amount'] += (float) $position['mfb_amount'];
            $groups[$key]['count']++;
            $groups[$key]['exported'] = $groups[$key]['exported'] || $status === BookingStore::STATUS_EXPORTED;
            $invoiceNo = (string) ($position['mfb_invoice_no'] ?? '');
            if ($invoiceNo !== '' && !in_array($invoiceNo, $groups[$key]['invoices'], true)) {
                $groups[$key]['invoices'][] = $invoiceNo;
            }
            $since = substr((string) ($position['mfb_timestamp_create'] ?? ''), 0, 10);
            if ($since !== '' && ($groups[$key]['since'] === '' || $since < $groups[$key]['since'])) {
                $groups[$key]['since'] = $since;
            }
        }
        $result = array();
        foreach ($groups as $group) {
            $group['amount'] = round($group['amount'], 2);
            if (abs($group['amount']) < 0.005 && !$group['exported']) {
                continue;   // z. B. Position und gleich hoher Nachlass: nichts mehr offen
            }
            sort($group['invoices']);
            if ($group['since'] !== '') {
                $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $group['since']);
                $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
                $group['days'] = ($from !== false && $to !== false) ? max(0, (int) $from->diff($to)->days) : 0;
            }
            $result[] = $group;
        }
        usort($result, static fn (array $a, array $b): int => array($a['year'], $a['usr_id']) <=> array($b['year'], $b['usr_id']));
        return $result;
    }
}
