<?php
namespace Plugins\MembershipFee\Tests;

use PHPUnit\Framework\TestCase;
use Plugins\MembershipFee\classes\Bookings\BookingStore;
use Plugins\MembershipFee\classes\Bookings\MemberAccount;

/**
 * Beitragsstand aus der Buchungshistorie (docs/konzept-ohne-profilfelder.md, 6.15.0).
 */
final class MemberAccountTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function position(int $year, float $amount, string $status, string $bookingDate = ''): array
    {
        return array('mfb_year' => $year, 'mfb_amount' => $amount, 'mfb_status' => $status, 'mfb_booking_date' => $bookingDate,
            'mfb_text' => '', 'mfb_rol_name' => 'Rolle');
    }

    public function testOpenPositionsOfAllYearsAreDue(): void
    {
        $state = MemberAccount::workState(array(
            self::position(2027, 60.0, BookingStore::STATUS_OPEN),
            self::position(2026, 20.0, BookingStore::STATUS_OPEN),
            self::position(2026, 60.0, BookingStore::STATUS_COLLECTED, '2026-03-15'),
            self::position(2026, 5.0, BookingStore::STATUS_CANCELLED)
        ), 2027);

        self::assertSame(80.0, $state['amount']);
        self::assertCount(2, $state['positions']);
        self::assertSame('', $state['paid']);
    }

    public function testRunningCollectionShowsTheExportedAmountOnly(): void
    {
        $state = MemberAccount::workState(array(
            self::position(2027, 60.0, BookingStore::STATUS_EXPORTED),
            self::position(2027, 3.0, BookingStore::STATUS_OPEN)
        ), 2027);

        self::assertSame(60.0, $state['amount']);
        self::assertSame(BookingStore::STATUS_EXPORTED, $state['positions'][0]['mfb_status']);
    }

    public function testPaidOnlyForTheChosenYear(): void
    {
        $positions = array(
            self::position(2026, 40.0, BookingStore::STATUS_COLLECTED, '2026-03-01'),
            self::position(2026, 20.0, BookingStore::STATUS_COLLECTED, '2026-05-10 00:00:00')
        );
        $state = MemberAccount::workState($positions, 2026);
        self::assertSame(60.0, $state['amount']);
        self::assertSame('2026-05-10', $state['paid']);

        $none = MemberAccount::workState($positions, 2027);
        self::assertNull($none['amount']);
        self::assertSame('', $none['paid']);
    }

    public function testYearSummary(): void
    {
        $positions = array(
            self::position(2027, 60.0, BookingStore::STATUS_COLLECTED, '2027-03-01'),
            self::position(2027, 20.0, BookingStore::STATUS_OPEN),
            self::position(2027, 10.0, BookingStore::STATUS_CANCELLED),
            self::position(2026, 20.0, BookingStore::STATUS_OPEN)
        );
        $summary = MemberAccount::yearSummary($positions, 2027);
        self::assertSame(80.0, $summary['total']);
        self::assertSame(20.0, $summary['open']);
        self::assertSame(60.0, $summary['collected']);
        self::assertSame(10.0, $summary['cancelled']);
        self::assertSame(MemberAccount::STATE_PARTIAL, $summary['state']);
        self::assertSame('', $summary['paid']);

        self::assertSame(MemberAccount::STATE_OPEN, MemberAccount::yearSummary($positions, 2026)['state']);
        self::assertSame(MemberAccount::STATE_NONE, MemberAccount::yearSummary($positions, 2025)['state']);
        $paid = MemberAccount::yearSummary(array(self::position(2027, 60.0, BookingStore::STATUS_COLLECTED, '2027-03-01')), 2027);
        self::assertSame(MemberAccount::STATE_PAID, $paid['state']);
        self::assertSame('2027-03-01', $paid['paid']);
        self::assertSame(MemberAccount::STATE_IN_COLLECTION,
            MemberAccount::yearSummary(array(self::position(2027, 60.0, BookingStore::STATUS_EXPORTED)), 2027)['state']);
    }

    public function testCompareProfileWithHistory(): void
    {
        $open = MemberAccount::workState(array(self::position(2027, 60.0, BookingStore::STATUS_OPEN)), 2027);
        self::assertSame(array(), MemberAccount::compare('60.00', '', $open));
        self::assertSame(array('fee'), MemberAccount::compare('55,00', '', $open));
        self::assertSame(array('fee'), MemberAccount::compare('', '', $open));
        self::assertSame(array('paid_open'), MemberAccount::compare('60.00', '2027-01-10', $open));

        $none = MemberAccount::workState(array(), 2027);
        self::assertSame(array('unpaid_none'), MemberAccount::compare('60.00', '', $none));
        self::assertSame(array(), MemberAccount::compare('60.00', '2026-03-01', $none));
        self::assertSame(array(), MemberAccount::compare('', '', $none));

        $paid = MemberAccount::workState(array(self::position(2027, 60.0, BookingStore::STATUS_COLLECTED, '2027-03-01')), 2027);
        self::assertSame(array(), MemberAccount::compare('60.00', '2027-03-01', $paid));
        self::assertSame(array('unpaid_none'), MemberAccount::compare('60.00', '', $paid));
    }

    public function testParseAmount(): void
    {
        self::assertSame(1234.5, MemberAccount::parseAmount('1.234,50 €'));
        self::assertSame(12.5, MemberAccount::parseAmount('12.50'));
        self::assertSame(-3.0, MemberAccount::parseAmount('-3'));
        self::assertNull(MemberAccount::parseAmount(''));
        self::assertNull(MemberAccount::parseAmount('abc'));
    }
}
