<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\SaleSourceCost;
use CodeIgniter\Test\CIUnitTestCase;

final class SaleSourceCostTest extends CIUnitTestCase
{
    public function testQuote_PreservesSourceCurrencyAndSelectedMeasure(): void
    {
        $row = ['cost_price' => '250.0000', 'original_cost' => '12.00000000', 'original_unit_qty' => '30.000', 'original_currency' => 'SAR'];
        self::assertSame(['amount' => '0.4', 'currency' => 'SAR', 'label' => 'SalesSourceCost.source'], SaleSourceCost::quote($row, '1'));
        self::assertSame(['amount' => '12', 'currency' => 'SAR', 'label' => 'SalesSourceCost.source'], SaleSourceCost::quote($row, '30'));
        $row['original_currency'] = 'USD';
        self::assertSame('0.0004', SaleSourceCost::quote($row, '0.001')['amount']);
        self::assertSame('USD', SaleSourceCost::quote($row, '0.001')['currency']);
        $row['original_currency'] = 'YER';
        self::assertSame('YER', SaleSourceCost::quote($row, '5')['currency']);
    }

    public function testCartVisibilityExplicitPreferenceOverridesOnlyLegacyCartVisibility(): void
    {
        $suggestions = ['suggestions_second_column' => 'cost_price'];
        $this->assertTrue(SaleSourceCost::cartEnabled($suggestions));
        $this->assertFalse(SaleSourceCost::cartEnabled([]));
        $this->assertTrue(SaleSourceCost::cartEnabled(['sales_show_purchase_cost' => '1']));
        $this->assertFalse(SaleSourceCost::cartEnabled($suggestions + ['sales_show_purchase_cost' => '0']));
        $this->assertFalse(SaleSourceCost::cartEnabled($suggestions + ['sales_show_purchase_cost' => 'invalid']));
        $this->assertTrue(SaleSourceCost::enabled($suggestions + ['sales_show_purchase_cost' => '0']));
        $this->assertFalse(SaleSourceCost::enabled(['sales_show_purchase_cost' => '1']));
    }

    public function testQuote_FallsBackOnlyToRecordedAccountingCost(): void
    {
        self::assertSame(['amount' => '7500', 'currency' => 'YER', 'label' => 'SalesSourceCost.accounting'], SaleSourceCost::quote(['cost_price' => '250.0000'], '30'));
        self::assertSame('12.3457', SaleSourceCost::quote(['cost_price' => '99.0000'], '30', '12.34567890')['amount']);
        self::assertNull(SaleSourceCost::quote([], '1'));
        self::assertNull(SaleSourceCost::quote(['cost_price' => '1.0000'], '0'));
        self::assertFalse(SaleSourceCost::enabled(['suggestions_first_column' => 'name']));
        self::assertTrue(SaleSourceCost::enabled(['suggestions_third_column' => 'cost_price']));
    }
}
