<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\FxRetail;
use App\Models\PurchaseFxRate;
use App\Models\Reports\Inventory_summary;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeSessionFixture;
use Tests\Support\ItemFixtureTrait;

final class Inventory_summaryTest extends CIUnitTestCase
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
        session()->set(EmployeeSessionFixture::data(['person_id' => 1]));
    }

    public function testCurrencyBucketsReconcileAndDoNotInventLotCosts(): void
    {
        $rows = [];
        foreach ([1 => ['2', '28800'], 2 => ['-3', '-300'], 3 => ['0', '0'], 4 => ['5', '50'], 5 => ['4', '40'], 6 => ['1', '150'], 7 => ['2', '20'], 8 => ['1', '10']] as $id => [$quantity, $value]) {
            $rows[] = ['item_id' => $id, 'location_id' => 1, 'quantity' => $quantity, 'sub_total_value' => $value];
        }
        $references = [
            1 => ['original_currency' => 'SAR', 'original_cost' => '33'],
            2 => ['original_currency' => 'USD', 'original_cost' => '2.5'],
            3 => ['original_currency' => 'SAR', 'original_cost' => '3'],
            6 => ['original_currency' => 'SAR', 'original_cost' => '1'],
        ];
        $sources = [7 => ['currency_code' => 'SAR', 'margin_kind' => 'fixed']];
        $history = [4 => [1 => ['YER']], 6 => [1 => ['YER', 'SAR']], 8 => [1 => ['USD']]];
        $result = Inventory_summary::summarizeCurrencies($rows, $references, $sources, $history);
        self::assertSame(0, bccomp('28800', $result['SAR']['accounting'], 12));
        self::assertSame(0, bccomp('66', $result['SAR']['estimate'], 12));
        self::assertSame(0, bccomp('-300', $result['USD']['accounting'], 12));
        self::assertSame(0, bccomp('-7.5', $result['USD']['estimate'], 12));
        self::assertSame(0, bccomp('90', $result['YER']['accounting'], 12));
        self::assertSame(0, bccomp('50', $result['YER']['documented'], 12));
        self::assertSame(0, bccomp('40', $result['YER']['undocumented'], 12));
        self::assertSame(0, bccomp('180', $result['unknown']['accounting'], 12));
        $sum = '0';
        foreach ($result as $group) {
            $sum = bcadd($sum, $group['accounting'], 12);
        }
        self::assertSame(0, bccomp('28770', $sum, 12));
    }

    public function testReportUsesOriginalReferenceAndSameQuantityAndLocationScope(): void
    {
        $id = $this->createTestItem();
        $this->db->table('items')->where('item_id', $id)->update(['cost_price' => '14400', 'unit_price' => '15000']);
        $location = (int) array_key_first(model(\App\Models\Stock_location::class)->get_allowed_locations());
        self::assertGreaterThan(0, $location);
        $this->db->table('item_quantities')->replace(['item_id' => $id, 'location_id' => $location, 'quantity' => '2']);
        model(FxRetail::class)->source($id, 'SAR', '33', 'Test supplier reference', 'fixed', '600', 1);
        $report = model(Inventory_summary::class);
        $inputs = ['location_id' => (string) $location, 'item_count' => 'more_than_zero'];
        $rows = array_values(array_filter($report->getData($inputs), static fn (array $row): bool => (int) $row['item_id'] === $id));
        self::assertCount(1, $rows);
        $rates = model(PurchaseFxRate::class);
        $now = new DateTimeImmutable();
        $rates->recordManual('SAR', '450', $now->modify('-1 day'), 'Prior quote', 1, 'inventory-currency-rate-before-test', $now);
        $before = $report->getCurrencyBreakdown($rows);
        self::assertSame(0, bccomp('66', $before['SAR']['estimate'], 12));
        self::assertSame(0, bccomp('28800', $before['SAR']['accounting'], 12));
        self::assertEquals(28800, $report->getSummaryData($rows)['total_inventory_value']);

        $rates->recordManual('SAR', '500', $now, 'Current quote', 1, 'inventory-currency-rate-after-test', $now);
        self::assertSame($before, $report->getCurrencyBreakdown($rows));
        self::assertEquals(28800, $report->getSummaryData($rows)['total_inventory_value']);

        $this->db->table('fx_retail_sources')->where('item_id', $id)->update(['source_unit_qty' => '3']);
        $invalid = $report->getCurrencyBreakdown($rows);
        self::assertSame(0, bccomp('28800', $invalid['unknown']['accounting'], 12));
        self::assertSame(0, bccomp('0', $invalid['SAR']['estimate'], 12));
        self::assertSame([], $report->getData(['location_id' => '999999', 'item_count' => 'all']));
        $filtered = $report->getData(['location_id' => (string) $location, 'item_count' => 'zero_and_less']);
        self::assertNotContains($id, array_map('intval', array_column($filtered, 'item_id')));
    }
}
