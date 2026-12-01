<?php
namespace Plugins\MembershipFee\Tests;

use PHPUnit\Framework\TestCase;
use Plugins\MembershipFee\classes\Bookings\BookingStore;
use Plugins\MembershipFee\classes\Bookings\ContributionPlanner;

/**
 * Neuberechnung beim Jahreswechsel ohne "Loeschen am Jahresende" (docs/konzept-ohne-profilfelder.md, T-F9).
 */
final class ContributionPlannerTest extends TestCase
{
    /** @return array<int, array{name:string, cost:float, description:string, group:?int}> */
    private static function roles(): array
    {
        return array(10 => array('name' => 'Aktiv', 'cost' => 60.0, 'description' => '', 'group' => null));
    }

    /** @return array<string, mixed> */
    private static function position(int $id, int $year, string $status): array
    {
        return array('mfb_id' => $id, 'mfb_year' => $year, 'mfb_status' => $status, 'mfb_source' => BookingStore::SOURCE_ROLE,
            'mfb_rol_id' => 10, 'mfb_rol_name' => 'Aktiv', 'mfb_amount' => 60.0, 'mfb_text' => 'Aktiv', 'mfb_invoice_no' => null);
    }

    public function testNewYearIsPlannedAndPreviousYearStaysUntouched(): void
    {
        $plan = ContributionPlanner::planMember(self::roles(), array(10), array(
            self::position(1, 2027, BookingStore::STATUS_COLLECTED),
            self::position(2, 2026, BookingStore::STATUS_OPEN)
        ), 2028);

        self::assertFalse($plan['waiting']);
        self::assertCount(1, $plan['ops']);
        self::assertSame('insert', $plan['ops'][0]['op']);
        self::assertSame(2028, $plan['ops'][0]['data']['mfb_year']);
    }

    public function testRunningCollectionOfAnotherYearDoesNotBlock(): void
    {
        $plan = ContributionPlanner::planMember(self::roles(), array(10), array(
            self::position(1, 2027, BookingStore::STATUS_EXPORTED)
        ), 2028);

        self::assertFalse($plan['waiting']);
        self::assertSame('insert', $plan['ops'][0]['op']);
    }

    public function testRunningCollectionOfTheSameYearBlocks(): void
    {
        $plan = ContributionPlanner::planMember(self::roles(), array(10), array(
            self::position(1, 2028, BookingStore::STATUS_EXPORTED)
        ), 2028);

        self::assertTrue($plan['waiting']);
        self::assertSame(array(), $plan['ops']);
    }
}
