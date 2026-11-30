<?php
/**
 ***********************************************************************************************
 * Jahreswahl je Buchungskreis (docs/konzept-ohne-profilfelder.md, Abschnitt L)
 *
 * Reine Regeln ohne Admidio: Startjahr, gueltige Eingaben und die angebotenen Jahre der Umschaltung.
 * Mitgliedsbeitrag: Beitragsjahr, Startwert aus der Einstellung „Beitragsjahr beim Start“ (sonst laufendes Jahr).
 * Arbeitsdienst: Leistungsjahr, abgerechnet wird nachtraeglich – bis Ende Juni das Vorjahr, danach das laufende Jahr.
 * Gewaehlt wird je Sitzung (mf_selected_year() in common_function.php), die Einstellung aendert sich dabei nicht.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

namespace Plugins\MembershipFee\classes\Bookings;

final class YearChoice
{
    public const MIN_YEAR = 2000;
    public const MAX_YEAR = 2100;

    /**
     * Startjahr eines Buchungskreises.
     *
     * @param string $scopeKey CollectionScope::MEMBERSHIP oder CollectionScope::WORK
     * @param int $configuredYear Einstellung „Beitragsjahr beim Start“ (0 = keine)
     * @param string $today heutiges Datum (Y-m-d)
     */
    public static function defaultYear(string $scopeKey, int $configuredYear, string $today): int
    {
        $year = (int) substr($today, 0, 4);
        if ($scopeKey === CollectionScope::WORK) {
            // Leistungsjahr: bis 30.06. wird noch das Vorjahr abgerechnet
            return ((int) substr($today, 5, 2) <= 6) ? $year - 1 : $year;
        }
        return self::valid($configuredYear) ?? $year;
    }

    /**
     * Prueft eine Jahreseingabe (Parameter, Sitzung).
     *
     * @return int|null das Jahr oder null, wenn ungueltig
     */
    public static function valid(mixed $value): ?int
    {
        if (is_int($value)) {
            $year = $value;
        } elseif (is_string($value) && preg_match('/^\d{4}$/', $value) === 1) {
            $year = (int) $value;
        } else {
            return null;
        }
        return ($year >= self::MIN_YEAR && $year <= self::MAX_YEAR) ? $year : null;
    }

    /**
     * Jahre der Umschaltung, absteigend: Folgejahr, laufendes Jahr, Vorjahr, dazu Start- und gewaehltes Jahr.
     *
     * @return list<int>
     */
    public static function choices(int $selected, int $default, string $today): array
    {
        $year = (int) substr($today, 0, 4);
        $years = array_unique(array($year + 1, $year, $year - 1, $default, $selected));
        rsort($years);
        return $years;
    }
}
