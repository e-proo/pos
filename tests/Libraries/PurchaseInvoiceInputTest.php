<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\PurchaseInvoiceInput;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class PurchaseInvoiceInputTest extends CIUnitTestCase
{
    public function testBuildLine_RoundsOnceAndKeepsOriginalCurrencyNet(): void
    {
        $line = PurchaseInvoiceInput::buildLine('12', '٣', '10', 'rate', '٠٫٨', [
            'currency_code' => 'USD', 'yer_per_unit' => '1300.00000000',
        ]);

        $this->assertSame('12.000', $line['base_quantity']);
        $this->assertSame('3.00000000', $line['original_unit_price']);
        $this->assertSame('33.2000', $line['original_line_total']);
        $this->assertSame('43160.0000', $line['historical_yer_total']);
        $this->assertSame('3596.6667', $line['historical_yer_unit_cost']);
    }

    public function testBuildLine_RetainsEveryDecimalBeforeFinancialRounding(): void
    {
        $line = PurchaseInvoiceInput::buildLine('0.001', '0.05243734', '4.6481', 'rate', '0', [
            'currency_code' => 'YER', 'yer_per_unit' => '1.00000000',
        ]);

        $this->assertSame('0.0000', $line['original_line_total']);
        $this->assertSame('0.0000', $line['historical_yer_total']);
    }

    public function testBuildLine_RejectsDiscountLargerThanGrossEvenWithCharges(): void
    {
        $this->expectException(DomainException::class);
        PurchaseInvoiceInput::buildLine('1.25', '2.00', '3.00', 'fixed', '9.00', [
            'currency_code' => 'SAR', 'yer_per_unit' => '413.00000000',
        ]);
    }

    public function testCartFields_RejectsMismatchedArrays(): void
    {
        $this->expectException(DomainException::class);
        PurchaseInvoiceInput::cartFields([0 => '5', 1 => '10'], [1 => '0'], [1 => 'fixed'], [1 => '0']);
    }

    public function testQuoteTime_RespectsShopDayAndNeverReadsFutureQuotes(): void
    {
        $zone = new DateTimeZone('Asia/Aden');
        $now = new DateTimeImmutable('2026-12-18T14:00:00', $zone);
        $previous = PurchaseInvoiceInput::date('2026-12-17', $zone, $now);
        $today = PurchaseInvoiceInput::date('2026-12-18', $zone, $now);

        $this->assertSame('2026-12-17T23:59:59+03:00', PurchaseInvoiceInput::quoteTime($previous, $now)->format(DATE_ATOM));
        $this->assertSame($now, PurchaseInvoiceInput::quoteTime($today, $now));
    }
}
