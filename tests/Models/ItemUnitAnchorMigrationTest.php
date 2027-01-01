<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Database\Migrations\ItemUnitAnchorTables;
use App\Database\Migrations\ItemUnitRelativePrices;
use App\Libraries\ItemUnitMath;
use App\Libraries\Linked_sale_return;
use App\Models\ItemUnitProfile;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;

/** @internal */
final class ItemUnitAnchorMigrationTest extends CIUnitTestCase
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

    private function checksums(): array
    {
        $map = [];
        foreach ($this->db->listTables() as $table) {
            if (in_array($table, [$this->db->prefixTable('migrations'), $this->db->prefixTable('sessions')], true)) {
                continue;
            }
            $this->assertMatchesRegularExpression('/\\A[a-zA-Z0-9_]+\\z/D', $table);
            $row = $this->db->query("CHECKSUM TABLE `{$table}` EXTENDED")->getRowArray();
            $this->assertNotNull($row['Checksum']);
            $map[$table] = (string) $row['Checksum'];
        }

        return $map;
    }

    public function testBothMigrationsRestoreOldTableChecksumsAndPreserveIntermediateAnchors(): void
    {
        $forge = Database::forge($this->db);
        // This test owns a freshly reset synthetic PHPUnit schema. Recreate
        // the exact previous application shape, without either anchor table.
        $this->assertTrue($forge->dropTable('pos_sale_unit_price_anchors'));
        $this->assertTrue($forge->dropTable('pos_item_unit_price_anchors'));
        $id = $this->createTestItem();
        $this->db->table('items')->where('item_id', $id)->update(['unit_price' => '400.00']);
        $this->assertTrue($this->db->table('item_quantities')->insert(['item_id' => $id, 'location_id' => 1, 'quantity' => '25.000']));
        $this->assertTrue($this->db->table('pos_item_unit_profiles')->insert(['item_id' => $id, 'base_code' => 'piece', 'purchase_key' => 'base', 'revision' => 1]));
        $this->assertTrue($this->db->table('pos_item_unit_options')->insertBatch([
            ['item_id' => $id, 'unit_key' => 'u1', 'label' => 'Pack', 'factor' => '10.000', 'sale_price' => '3800.00', 'barcode' => 'MIG-ANCHOR-' . $id],
            ['item_id' => $id, 'unit_key' => 'u2', 'label' => 'Auto', 'factor' => '5.000', 'sale_price' => null, 'barcode' => null],
        ]) !== false);
        $this->assertTrue($this->db->table('sales')->insert(['employee_id' => 1, 'sale_time' => '2026-12-31 10:00:00', 'comment' => 'old synthetic paid sale']));
        $saleId = (int) $this->db->insertID();
        $this->assertTrue($this->db->table('sales_items')->insert([
            'sale_id' => $saleId, 'item_id' => $id, 'line' => 0, 'quantity_purchased' => '1.000',
            'item_cost_price' => '10.00', 'item_unit_price' => '3800.00', 'item_location' => 1,
            'unit_key' => 'u1', 'unit_factor' => '10.000', 'unit_revision' => 1, 'unit_label' => 'Pack',
            'unit_base_code' => 'piece', 'unit_fixed_price' => '3800.00', 'base_quantity' => '10.000', 'base_cost_price' => '1.00',
        ]));
        $before = $this->checksums();
        $this->assertGreaterThan(20, count($before));

        (new ItemUnitRelativePrices($forge))->up();
        $this->assertSame('400.00', $this->db->table('pos_item_unit_options')->where('item_id', $id)->where('unit_key', 'u1')->get()->getRowArray()['sale_price_base']);
        // Exercise already-applied development history: a pre-existing sale
        // anchor can be non-null in the intermediate development schema.
        $this->db->table('sales_items')->where('sale_id', $saleId)->update(['unit_price_base' => '350.00']);
        (new ItemUnitAnchorTables($forge))->up();

        $after = $this->checksums();
        foreach ($before as $table => $hash) {
            $this->assertSame($hash, $after[$table] ?? null, 'Historical table checksum changed: ' . $table);
        }
        $this->assertCount(count($before) + 2, $after);
        $this->assertFalse($this->db->fieldExists('sale_price_base', 'pos_item_unit_options'));
        $this->assertFalse($this->db->fieldExists('unit_price_base', 'sales_items'));
        $profile = model(ItemUnitProfile::class)->forItem($id);
        $this->assertSame('400.00', $profile['units']['u1']['sale_price_base']);
        $this->assertNull($profile['units']['u2']['sale_price_base']);
        $historical = model(Sale::class)->get_sale_items_ordered($saleId)->getRowArray();
        $this->assertSame('350.00', $historical['unit_price_base']);
        $this->assertSame('3800.00', $historical['item_unit_price']);
        $this->assertSame('4275.00', ItemUnitMath::sellingPrice('450.00', ItemUnitProfile::snapshot($profile, 'u1')));
        $this->assertSame('2250.00', ItemUnitMath::sellingPrice('450.00', ItemUnitProfile::snapshot($profile, 'u2')));
        $this->assertSame(25.0, $this->getItemQuantity($id, 1));

        // The first real post-migration sale writes its own exact anchor
        // atomically with the receipt and decrements base stock by ten.
        $this->db->table('items')->where('item_id', $id)->update(['unit_price' => '450.00']);
        $snapshot = ItemUnitProfile::snapshot($profile, 'u1');
        $cart = [[
            'item_id' => $id, 'line' => 0, 'description' => 'Pack', 'serialnumber' => '',
            'quantity' => '1.000', 'discount' => '0.00', 'discount_type' => 0,
            'cost_price' => '10.00', 'base_cost_price' => '1.00', 'price' => '4275.00',
            'item_location' => 1, 'print_option' => 0, 'unit_snapshot' => $snapshot,
            'fx_catalog_price' => '450.00',
        ]];
        $payments = [[
            'payment_type' => lang('Sales.cash'), 'payment_amount' => '4275.00',
            'cash_refund' => '0.00', 'cash_adjustment' => '0.00', 'reference_code' => null,
        ]];
        $saleStatus = (string) COMPLETED;
        $salesTaxes = [[], []];
        $newSale = model(Sale::class)->save_value(NEW_ENTRY, $saleStatus, $cart, NEW_ENTRY, 1,
            'post-migration fixture sale', null, null, null, SALE_TYPE_POS, $payments, null, $salesTaxes);
        $this->assertGreaterThan(0, $newSale);
        $receipt = model(Sale::class)->get_sale_items_ordered($newSale)->getRowArray();
        $this->assertSame('400.00', $receipt['unit_price_base']);
        $this->assertSame('4275.00', $receipt['item_unit_price']);
        $this->assertSame('10.000', $receipt['base_quantity']);
        $this->assertSame(15.0, $this->getItemQuantity($id, 1));
        // Return authorization must read the historical anchor, not compare
        // the historical cart against a sales_items row missing that anchor.
        $return = $cart;
        $return[0]['quantity'] = '-1.000';
        $return[0]['return_original_line'] = (int) $receipt['line'];
        $review = Linked_sale_return::authorize($this->db, $newSale, NEW_ENTRY, $return, null, false);
        $this->assertNotNull($review);
        $this->assertSame('4275.00', $review['refund_amount']);
        $return[0]['unit_snapshot']['price_base'] = '450.00';
        $this->assertNull(Linked_sale_return::authorize($this->db, $newSale, NEW_ENTRY, $return, null, false));
        $oldReceipt = model(Sale::class)->get_sale_items_ordered($saleId)->getRowArray();
        $this->assertSame($historical, $oldReceipt);
    }
}
