<?php
namespace Plugins\MembershipFee\Tests;

use PHPUnit\Framework\TestCase;
use Plugins\MembershipFee\classes\Bookings\BookingStore;
use Plugins\MembershipFee\classes\Invoices\CancellationPlanner;
use Plugins\MembershipFee\classes\Invoices\InvoiceNumber;

/**
 * Stornorechnungen (docs/konzept-stornorechnungen.md): Nummern und Auswahl der Positionen.
 */
final class CancellationTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function position(int $id, float $amount, string $invoiceNo, string $cancelNo = ''): array
    {
        return array('mfb_id' => $id, 'mfb_year' => 2027, 'mfb_amount' => $amount, 'mfb_status' => BookingStore::STATUS_EXPORTED,
            'mfb_invoice_no' => $invoiceNo, 'mfb_cancel_no' => $cancelNo, 'mfb_rol_name' => 'Aktiv');
    }

    public function testNumbersHaveTheirOwnRange(): void
    {
        self::assertSame('2027-BS-0001', InvoiceNumber::formatCancellation(2027, 'mf', 1));
        self::assertSame('2025-ADS-0012', InvoiceNumber::formatCancellation(2025, 'ad', 12));
        self::assertTrue(InvoiceNumber::isValidCancellation('2027-BS-0001'));
        self::assertFalse(InvoiceNumber::isValidCancellation('2027-B-0001'));
        self::assertFalse(InvoiceNumber::isValid('2027-BS-0001'));
        self::assertSame('storno_2027-ADS-0003.pdf', InvoiceNumber::cancellationFileName('2027-ADS-0003'));
        self::assertTrue(InvoiceNumber::isValidFileName('storno_2027-BS-0001.pdf'));
        self::assertFalse(InvoiceNumber::isValidFileName('storno_2027-B-0001.pdf'));
        self::assertFalse(InvoiceNumber::isValidFileName('storno_2027-BS-0001.pdf.php'));
    }

    public function testInvalidCancellationFileNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        InvoiceNumber::cancellationFileName('../2027-BS-0001');
    }

    public function testOneCancellationPerInvoice(): void
    {
        $plan = CancellationPlanner::plan(array(
            self::position(1, 310.0, '2027-B-0012'),
            self::position(2, 20.0, '2027-B-0012'),
            self::position(3, 50.0, '2027-B-0013')
        ));

        self::assertSame(array('2027-B-0012', '2027-B-0013'), array_keys($plan));
        self::assertSame(330.0, $plan['2027-B-0012']['amount']);
        self::assertCount(2, $plan['2027-B-0012']['positions']);
        self::assertSame(2027, $plan['2027-B-0013']['year']);
    }

    public function testRecollectedPositionsAndPositionsWithoutInvoiceGetNoCancellation(): void
    {
        $plan = CancellationPlanner::plan(array(
            self::position(1, 310.0, '2027-B-0012'),
            self::position(2, 20.0, '2027-B-0012'),
            self::position(3, 50.0, ''),
            self::position(4, 10.0, '2027-B-0014', '2027-BS-0001')
        ), array(1));

        self::assertSame(array('2027-B-0012'), array_keys($plan));
        self::assertSame(20.0, $plan['2027-B-0012']['amount']);
    }

    public function testWaivedPositionWithDiscountsCancelsTheOpenAmount(): void
    {
        $plan = CancellationPlanner::plan(array(
            self::position(5, 15.0, '2027-B-0012'),
            self::position(6, -5.0, '2027-B-0012')
        ));

        self::assertSame(10.0, $plan['2027-B-0012']['amount']);
    }

    public function testNothingToCancel(): void
    {
        self::assertSame(array(), CancellationPlanner::plan(array()));
        self::assertSame(array(), CancellationPlanner::plan(array(self::position(1, 10.0, '2027-B-0012')), array(1)));
    }
}
