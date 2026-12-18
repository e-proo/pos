<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\SupplierPayable;
use CodeIgniter\Test\CIUnitTestCase;
use DomainException;

final class SupplierPayableTest extends CIUnitTestCase
{
    public function testAllocatesAtHistoricalRatioAndClosesExactResidual(): void
    {
        self::assertSame('16520.0000', SupplierPayable::historicalAllocation('40', '100', '41300', '100', '41300.0000'));
        self::assertSame('0.3333', SupplierPayable::historicalAllocation('1', '3', '1', '3', '1.0000'));
        self::assertSame('0.3334', SupplierPayable::historicalAllocation('1', '3', '1', '1', '0.3334'));
        self::assertSame('0.0000', SupplierPayable::historicalAllocation('1', '3', '0.0001', '2', '0.0000'));
    }

    public function testCompensatingEntriesCancelTheExactHistoricalAllocation(): void
    {
        $invoice = ['invoice_total' => '100.0000', 'historical_yer_total' => '41300.0000'];
        $one = ['invoice_amount' => '40.0000', 'historical_yer_amount' => '16520.0000', 'reversal_of_id' => null];
        $two = ['invoice_amount' => '60.0000', 'historical_yer_amount' => '24780.0000', 'reversal_of_id' => null];
        self::assertSame(['0.0000', '0.0000'], SupplierPayable::balances($invoice, [$one, $two]));
        self::assertSame(['60.0000', '24780.0000'], SupplierPayable::balances($invoice, [$one, $two, array_replace($two, ['reversal_of_id' => 2])]));
    }

    public function testOverpaymentDoesNotFitByRounding(): void
    {
        $this->expectException(DomainException::class);
        SupplierPayable::historicalAllocation('40.0001', '100', '41300', '40.0000', '16520.0000');
    }
}
