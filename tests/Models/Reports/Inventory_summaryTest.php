<?php

declare(strict_types=1);

namespace Tests\Models\Reports;

use App\Models\FxRetail;
use App\Models\PurchaseFxRate;
use App\Models\Reports\Inventory_summary;
use App\Models\Stock_location;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeSessionFixture;
use Tests\Support\ItemFixtureTrait;

/**
 * @internal
 */
final class Inventory_summaryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use ItemFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
        session()->set(EmployeeSessionFixture::data(['person_id' => 1]));
    }

    public function testCurrencyBucketsReconcileAndDoNotInventLotCosts(): void
    {
        $rows = [];

        foreach ([1 => ['2', '28800'], 2 => ['-3', '-300'], 3 => ['0', '0'], 4 => ['5', '50'], 5 => ['4', '40'], 6 => ['1', '150'], 7 => ['2', '20'], 8 => ['1', '10'], 9 => ['1', '25']] as $id => [$quantity, $value]) {
            $rows[] = ['item_id' => $id, 'location_id' => 1, 'quantity' => $quantity, 'sub_total_value' => $value];
        }
        $references = [
            1 => ['original_currency' => 'SAR', 'original_cost' => '33'],
            2 => ['original_currency' => 'USD', 'original_cost' => '2.5'],
            3 => ['original_currency' => 'SAR', 'original_cost' => '3'],
            6 => ['original_currency' => 'SAR', 'original_cost' => '1'],
        ];
        $sources = [7 => ['currency_code' => 'SAR', 'margin_kind' => 'fixed']];
        $history = [4 => [1 => ['YER']], 6 => [1 => ['YER', 'SAR']], 8 => [1 => ['USD']], 9 => [1 => ['YER', 'SAR']]];
        $result  = Inventory_summary::summarizeCurrencies($rows, $references, $sources, $history);
        $this->assertSame(0, bccomp('28970', $result['SAR']['accounting'], 12));
        $this->assertSame(0, bccomp('67', $result['SAR']['estimate'], 12));
        $this->assertSame(0, bccomp('-290', $result['USD']['accounting'], 12));
        $this->assertSame(0, bccomp('-7.5', $result['USD']['estimate'], 12));
        $this->assertSame(0, bccomp('90', $result['YER']['accounting'], 12));
        $this->assertSame(0, bccomp('50', $result['YER']['documented'], 12));
        $this->assertSame(0, bccomp('40', $result['YER']['undocumented'], 12));
        $this->assertSame(0, bccomp('25', $result['unknown']['accounting'], 12));
        $this->assertSame(0, bccomp('20', $result['SAR']['missing_accounting'], 12));
        $this->assertSame(1, $result['SAR']['missing_count']);
        $this->assertSame(0, bccomp('10', $result['USD']['missing_accounting'], 12));
        $this->assertSame(1, $result['USD']['missing_count']);
        $sum = '0';

        foreach ($result as $group) {
            $sum = bcadd($sum, $group['accounting'], 12);
        }
        $this->assertSame(0, bccomp('28795', $sum, 12));
    }

    public function testReportUsesOriginalReferenceAndSameQuantityAndLocationScope(): void
    {
        $id = $this->createTestItem();
        $this->db->table('items')->where('item_id', $id)->update(['cost_price' => '14400', 'unit_price' => '15000']);
        $location = (int) array_key_first(model(Stock_location::class)->get_allowed_locations());
        $this->assertGreaterThan(0, $location);
        $this->db->table('item_quantities')->replace(['item_id' => $id, 'location_id' => $location, 'quantity' => '2']);
        $this->db->transBegin();
        model(FxRetail::class)->saveItemCardSource($id, 'SAR', '33', 0, 1);
        $this->assertTrue($this->db->transCommit());
        $report = model(Inventory_summary::class);
        $inputs = ['location_id' => (string) $location, 'item_count' => 'more_than_zero'];
        $rows   = array_values(array_filter($report->getData($inputs), static fn (array $row): bool => (int) $row['item_id'] === $id));
        $this->assertCount(1, $rows);
        $rates = model(PurchaseFxRate::class);
        $now   = new DateTimeImmutable();
        $rates->recordManual('SAR', '450', $now->modify('-1 day'), 'Prior quote', 1, 'inventory-currency-rate-before-test', $now);
        $before = $report->getCurrencyBreakdown($rows);
        $this->assertSame(0, bccomp('66', $before['SAR']['estimate'], 12));
        $this->assertSame(0, bccomp('28800', $before['SAR']['accounting'], 12));
        $this->assertSame(28800.0, $report->getSummaryData($rows)['total_inventory_value']);

        $rates->recordManual('SAR', '500', $now, 'Current quote', 1, 'inventory-currency-rate-after-test', $now);
        $this->assertSame($before, $report->getCurrencyBreakdown($rows));
        $this->assertSame(28800.0, $report->getSummaryData($rows)['total_inventory_value']);

        $this->db->table('fx_retail_sources')->where('item_id', $id)->update(['source_unit_qty' => '3']);
        $invalid = $report->getCurrencyBreakdown($rows);
        $this->assertSame(0, bccomp('28800', $invalid['SAR']['accounting'], 12));
        $this->assertSame(0, bccomp('0', $invalid['SAR']['estimate'], 12));
        $this->assertSame(0, bccomp('28800', $invalid['SAR']['missing_accounting'], 12));
        $this->assertSame(1, $invalid['SAR']['missing_count']);
        $this->assertSame(0, bccomp('0', $invalid['unknown']['accounting'], 12));
        $this->assertSame([], $report->getData(['location_id' => '999999', 'item_count' => 'all']));
        $filtered = $report->getData(['location_id' => (string) $location, 'item_count' => 'zero_and_less']);
        $this->assertNotContains($id, array_map('intval', array_column($filtered, 'item_id')));
    }
}
