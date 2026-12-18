<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Receiving;
use App\Models\Item_quantity;
use Config\Database;
use Config\OSPOS;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;

/**
 * Regression tests: Receiving::reverse() must
 * correctly reverse the stock quantity change it applied via
 * Item_quantity::changeQuantity(), using the same atomic upsert as the
 * sale-checkout and sale-cancel paths.
 */
class ReceivingTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;
    use ItemFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    private const LOCATION_ID = 1;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
    }

    protected function createSupplier(): int
    {
        $db = \Config\Database::connect();

        $db->table('people')->insert([
            'first_name'   => 'Test',
            'last_name'    => 'Supplier',
            'phone_number' => '555-0400',
            'email'        => 'supplier-' . uniqid() . '@test.com',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $db->table('suppliers')->insert([
            'person_id' => $personId,
            'deleted'   => 0,
        ]);

        return $personId;
    }

    protected function buildReceivingLine(int $itemId, float $quantity, float $costPrice): array
    {
        return [
            0 => [
                'item_id'            => $itemId,
                'line'               => 0,
                'description'        => 'Test Item',
                'serialnumber'       => '',
                'quantity'           => $quantity,
                'receiving_quantity' => 1,
                'discount'           => 0,
                'discount_type'      => 0,
                'price'              => $costPrice,
                'item_location'      => self::LOCATION_ID,
            ],
        ];
    }

    public function testReverse_RestoresStockAndPreservesOriginal(): void
    {
        $employeeId = $this->createEmployee();
        $supplierId = $this->createSupplier();
        $itemId     = $this->createTestItem(HAS_STOCK);

        // Deliberately no pre-existing item_quantities row for this item/location.

        $receivingModel = model(Receiving::class);
        $items          = $this->buildReceivingLine($itemId, 5, 1.00);

        $receivingId = $receivingModel->save_value(
            $items,
            $supplierId,
            $employeeId,
            'test receiving',
            'REF-' . uniqid(),
            'Cash'
        );

        $this->assertGreaterThan(0, $receivingId);
        $this->assertEqualsWithDelta(5.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);

        $reversal = $receivingModel->reverse($receivingId, $employeeId, 'Test correction', [self::LOCATION_ID => 'Stock']);

        $this->assertNotNull($reversal);
        $this->assertTrue($receivingModel->exists($receivingId));
        $this->assertEqualsWithDelta(0.0, $this->getItemQuantity($itemId, self::LOCATION_ID), 0.001);
    }

    public function testLateStockCoversDeficitWithoutRevaluingAtAnyBoundary(): void
    {
        $employeeId = $this->createEmployee();
        $supplierId = $this->createSupplier();
        $receiving = model(Receiving::class);
        $balance = model(Item_quantity::class);
        $db = Database::connect();
        $config = config(OSPOS::class);
        $prior = $config->settings['receiving_calculate_average_price'] ?? null;
        $config->settings['receiving_calculate_average_price'] = true;

        try {
            foreach ([3, 5, 30] as $quantity) {
                $itemId = $this->createTestItem(HAS_STOCK);
                $db->table('items')->where('item_id', $itemId)->update(['cost_price' => 300]);
                $this->assertTrue($balance->changeQuantity($itemId, self::LOCATION_ID, -5));
                $items = $this->buildReceivingLine($itemId, 1, 350);
                $items[0]['receiving_quantity'] = $quantity;
                $id = $receiving->save_value($items, $supplierId, $employeeId, 'late stock', '', 'Cash');
                $this->assertGreaterThan(0, $id);
                $this->assertEquals((float) ($quantity - 5), $this->getItemQuantity($itemId, self::LOCATION_ID));
                $this->assertSame('300.00', $db->table('items')->where('item_id', $itemId)->get()->getRow()->cost_price);
                $this->assertSame('300.00', $receiving->get_receiving_items($id)->getRow()->item_cost_price);
                $rows = $db->table('inventory')->where('trans_comment', 'RECV ' . $id)->get()->getResultArray();
                $this->assertCount(1, $rows);
                $this->assertEquals($quantity, (float) $rows[0]['trans_inventory']);
            }
        } finally {
            $config->settings['receiving_calculate_average_price'] = $prior;
        }
    }

    public function testZeroFactorReversalIsAppliedOnce(): void
    {
        $employeeId = $this->createEmployee();
        $supplierId = $this->createSupplier();
        $itemId = $this->createTestItem(HAS_STOCK);
        $items = $this->buildReceivingLine($itemId, 2.5, 350);
        $items[0]['receiving_quantity'] = 0;
        $receiving = model(Receiving::class);
        $id = $receiving->save_value($items, $supplierId, $employeeId, '', '', 'Cash');

        $this->assertGreaterThan(0, $id);
        $this->assertSame(2.5, $this->getItemQuantity($itemId, self::LOCATION_ID));
        $undo = $receiving->reverse($id, $employeeId, 'Legacy unit factor correction', [self::LOCATION_ID => 'Stock']);
        $this->assertNotNull($undo);
        $this->assertSame($undo, $receiving->reverse($id, $employeeId, 'Legacy unit factor correction', [self::LOCATION_ID => 'Stock']));
        $this->assertSame(0.0, $this->getItemQuantity($itemId, self::LOCATION_ID));
        $reversed = Database::connect()->table('inventory')->where('trans_comment', 'RECV ' . $undo)->get()->getResultArray();
        $this->assertCount(1, $reversed);
        $this->assertSame(-2.5, (float) $reversed[0]['trans_inventory']);
    }

    public function testInvalidLineRollsBackEarlierLineStock(): void
    {
        $employeeId = $this->createEmployee();
        $supplierId = $this->createSupplier();
        $itemId = $this->createTestItem(HAS_STOCK);
        $items = $this->buildReceivingLine($itemId, 2, 350);
        $items[1] = [...$items[0], 'line' => 1, 'item_id' => 2147483647];
        $receiving = model(Receiving::class);
        $before = Database::connect()->table('receivings')->countAllResults();
        $id = $receiving->save_value($items, $supplierId, $employeeId, '', '', 'Cash');

        $this->assertSame(NEW_ENTRY, $id);
        $this->assertSame($before, Database::connect()->table('receivings')->countAllResults());
        $this->assertSame(0.0, $this->getItemQuantity($itemId, self::LOCATION_ID));
    }

}
