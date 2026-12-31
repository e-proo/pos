<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\FxRetail;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;

final class FxRetailTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use ItemFixtureTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
    }

    public function testSaleDisplayData_UsesRecordedSourceAcrossCurrenciesWithoutFxLookup(): void
    {
        $fx = model(FxRetail::class);
        $ids = [];
        foreach (['SAR', 'USD', 'YER'] as $currency) {
            $id = $this->createTestItem();
            $ids[$currency] = $id;
            $fx->source($id, $currency, '2.50000000', 'Verified fixture ' . $currency, 'fixed', '1', 1);
        }
        $fallback = $this->createTestItem();
        $rows = $fx->saleDisplayData([...array_values($ids), $fallback]);
        foreach ($ids as $currency => $id) {
            self::assertSame($currency, $rows[$id]['original_currency']);
            self::assertSame('2.50000000', $rows[$id]['original_cost']);
            self::assertSame('1.000', $rows[$id]['original_unit_qty']);
            self::assertSame(0, bccomp('1', $rows[$id]['cost_price'], 8));
        }
        self::assertArrayNotHasKey('original_currency', $rows[$fallback]);
        self::assertSame(0, bccomp('1', $rows[$fallback]['cost_price'], 8));
        // A changed source pack must not be reinterpreted by the display path.
        $this->db->table('fx_retail_sources')->where('item_id', $ids['SAR'])->update(['source_unit_qty' => '3.000']);
        self::assertArrayNotHasKey('original_currency', $fx->saleDisplayData([$ids['SAR']])[$ids['SAR']]);
        self::assertSame('USD', $fx->saleDisplayData([$ids['USD']])[$ids['USD']]['original_currency']);
    }
}
