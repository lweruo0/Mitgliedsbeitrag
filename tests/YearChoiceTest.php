<?php
namespace Plugins\MembershipFee\Tests;

use PHPUnit\Framework\TestCase;
use Plugins\MembershipFee\classes\Bookings\CollectionScope;
use Plugins\MembershipFee\classes\Bookings\YearChoice;

/**
 * Jahreswahl je Buchungskreis (docs/konzept-ohne-profilfelder.md, Abschnitt L).
 */
final class YearChoiceTest extends TestCase
{
    public function testMembershipStartsWithTheConfiguredYear(): void
    {
        self::assertSame(2027, YearChoice::defaultYear(CollectionScope::MEMBERSHIP, 2027, '2026-11-30'));
        // 0 = keine Einstellung: laufendes Jahr
        self::assertSame(2026, YearChoice::defaultYear(CollectionScope::MEMBERSHIP, 0, '2026-11-30'));
        self::assertSame(2026, YearChoice::defaultYear(CollectionScope::MEMBERSHIP, 99, '2026-11-30'));
    }

    public function testWorkStartsWithThePreviousYearUntilJune(): void
    {
        self::assertSame(2025, YearChoice::defaultYear(CollectionScope::WORK, 2027, '2026-01-15'));
        self::assertSame(2025, YearChoice::defaultYear(CollectionScope::WORK, 2027, '2026-06-30'));
        self::assertSame(2026, YearChoice::defaultYear(CollectionScope::WORK, 2027, '2026-07-01'));
        self::assertSame(2026, YearChoice::defaultYear(CollectionScope::WORK, 0, '2026-11-30'));
    }

    public function testValid(): void
    {
        self::assertSame(2026, YearChoice::valid(2026));
        self::assertSame(2026, YearChoice::valid('2026'));
        self::assertNull(YearChoice::valid('26'));
        self::assertNull(YearChoice::valid('2026; DROP'));
        self::assertNull(YearChoice::valid(1999));
        self::assertNull(YearChoice::valid(2101));
        self::assertNull(YearChoice::valid(null));
        self::assertNull(YearChoice::valid(array(2026)));
    }

    public function testChoicesContainNextCurrentPreviousStartAndSelectedYear(): void
    {
        self::assertSame(array(2027, 2026, 2025), YearChoice::choices(2027, 2027, '2026-11-30'));
        // Korrektur eines aelteren Jahres: das gewaehlte Jahr bleibt sichtbar
        self::assertSame(array(2027, 2026, 2025, 2023), YearChoice::choices(2023, 2027, '2026-11-30'));
        self::assertSame(array(2028, 2027, 2026, 2025), YearChoice::choices(2026, 2028, '2026-11-30'));
    }
}
