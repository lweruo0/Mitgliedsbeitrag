<?php
namespace Plugins\MembershipFee\Tests;

use PHPUnit\Framework\TestCase;
use Plugins\MembershipFee\classes\Bookings\BookingStore;
use Plugins\MembershipFee\classes\Checks\OldOpenPositionsCheck;

/**
 * Pruefung "Offene Positionen frueherer Jahre" (docs/konzept-ohne-profilfelder.md, T-F8).
 */
final class OldOpenPositionsCheckTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function position(int $usrId, int $year, float $amount, string $status, string $invoiceNo = '', string $created = '2026-01-10 08:00:00'): array
    {
        return array('mfb_usr_id' => $usrId, 'mfb_year' => $year, 'mfb_amount' => $amount, 'mfb_status' => $status,
            'mfb_invoice_no' => $invoiceNo, 'mfb_timestamp_create' => $created);
    }

    public function testReportsOpenAndExportedPositionsOfEarlierYearsPerMemberAndYear(): void
    {
        $findings = OldOpenPositionsCheck::evaluate(array(
            self::position(7, 2026, 20.0, BookingStore::STATUS_OPEN, '2026-B-0005'),
            self::position(7, 2026, 3.0, BookingStore::STATUS_OPEN, '2026-B-0009', '2026-02-01 10:00:00'),
            self::position(7, 2027, 60.0, BookingStore::STATUS_OPEN, '2027-B-0001'),     // laufendes Jahr
            self::position(5, 2025, 10.0, BookingStore::STATUS_EXPORTED, '2025-B-0002', '2025-12-01 10:00:00'),
            self::position(5, 2025, 10.0, BookingStore::STATUS_COLLECTED),
            self::position(5, 2024, 10.0, BookingStore::STATUS_CANCELLED)
        ), 2027, '2026-12-01');

        self::assertCount(2, $findings);
        self::assertSame(array(5, 2025, 10.0, true, array('2025-B-0002'), 0), array($findings[0]['usr_id'], $findings[0]['year'], $findings[0]['amount'],
            $findings[0]['exported'], $findings[0]['invoices'], $findings[0]['days'] - 365));
        self::assertSame(7, $findings[1]['usr_id']);
        self::assertSame(23.0, $findings[1]['amount']);
        self::assertSame(2, $findings[1]['count']);
        self::assertSame(array('2026-B-0005', '2026-B-0009'), $findings[1]['invoices']);
        self::assertSame('2026-01-10', $findings[1]['since']);
        self::assertSame(325, $findings[1]['days']);
    }

    public function testOpenPositionCompletelyWaivedIsNotReported(): void
    {
        self::assertSame(array(), OldOpenPositionsCheck::evaluate(array(
            self::position(7, 2026, 5.0, BookingStore::STATUS_OPEN, '2026-B-0005'),
            self::position(7, 2026, -5.0, BookingStore::STATUS_OPEN, '2026-B-0005')
        ), 2027, '2026-12-01'));
    }
}
