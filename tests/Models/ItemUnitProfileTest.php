<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Libraries\ItemUnitMath;
use App\Models\Inventory_control;
use App\Models\Item;
use App\Models\ItemUnitProfile;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use DomainException;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;

/**
 * @internal
 */
final class ItemUnitProfileTest extends CIUnitTestCase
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
    }

    public function testUnitSetupAndCountPreserveSingleStockBalance(): void
    {
        $id = $this->createTestItem();
        $db = db_connect();
        $db->table('item_quantities')->insert(['item_id' => $id, 'location_id' => 1, 'quantity' => '595.000']);
        $profile = ItemUnitProfile::parse(json_encode(['base_code' => 'piece', 'revision' => 0, 'purchase_key' => 'u1', 'units' => [
            ['key' => 'u1', 'label' => 'Carton', 'factor' => '30', 'sale_price' => '2700', 'barcode' => 'UNIT-TEST-' . $id],
            ['key' => 'u2', 'label' => 'Bundle', 'factor' => '6', 'sale_price' => '550'],
        ]]));
        $db->transBegin();
        model(Item::class)->lockInventoryItem($id, true);
        model(ItemUnitProfile::class)->saveProfile($id, $profile, model(Item::class)->getInfo($id));
        $this->assertTrue($db->transCommit());
        $this->assertSame(595.0, $this->getItemQuantity($id, 1));
        $saved = model(ItemUnitProfile::class)->forItem($id);
        $this->assertSame(1, $saved['revision']);
        $this->assertSame('30.000', $saved['units']['u1']['factor']);
        $selected = model(ItemUnitProfile::class)->resolveSelection('UNIT-TEST-' . $id);
        $this->assertSame($id, $selected['item_id']);
        $this->assertSame('2700.00', $selected['snapshot']['fixed_price']);
        $control    = model(Inventory_control::class);
        $components = ['key' => 'u1', 'factor' => '30.000', 'revision' => 1, 'packs' => '18', 'loose' => '25'];
        $request    = bin2hex(random_bytes(16));
        $control->countStock($id, 1, 1, '565', '595', 'Count test', $request, $components);
        $this->assertSame(565.0, $this->getItemQuantity($id, 1));
        $control->countStock($id, 1, 1, '565', '595', 'Count test', $request, $components);
        $this->assertSame(565.0, $this->getItemQuantity($id, 1));
        $this->assertSame(1, $db->table('inventory_control_events')->where('request_key', $request)->countAllResults());

        try {
            $control->countStock($id, 1, 1, '566', '565', 'Mismatch', bin2hex(random_bytes(16)), $components);
            $this->fail('Wrong converted total accepted');
        } catch (DomainException) {
            $this->assertSame(565.0, $this->getItemQuantity($id, 1));
        }
    }

    public function testRelativePriceSurvivesBaseEditsAndUnchangedPackageSave(): void
    {
        $id       = $this->createTestItem();
        $db       = db_connect();
        $item     = model(Item::class);
        $profiles = model(ItemUnitProfile::class);
        $db->table('items')->where('item_id', $id)->update(['unit_price' => '400.00']);
        $barcode = 'PACKPRICE' . $id;
        $data    = ['base_code' => 'piece', 'revision' => 0, 'units' => [
            ['key' => 'u1', 'label' => 'Pack', 'factor' => '10', 'sale_price' => '3800', 'barcode' => $barcode],
        ]];
        $db->transBegin();
        $item->lockInventoryItem($id, true);
        $profiles->saveProfile($id, ItemUnitProfile::parse(json_encode($data)), $item->getInfo($id));
        $this->assertTrue($db->transCommit());
        $before = $profiles->forItem($id);
        $this->assertSame('400.00', $before['units']['u1']['sale_price_base']);
        $db->table('items')->where('item_id', $id)->update(['unit_price' => '450.00']);
        $snapshot = $profiles->resolveSelection($barcode)['snapshot'];
        $this->assertSame('4275.00', ItemUnitMath::sellingPrice('450.00', $snapshot));
        $this->assertSame('4275.00', ItemUnitProfile::effectiveForBase($before, '450.00')['units']['u1']['sale_price']);
        $data['revision']               = $before['revision'];
        $data['units'][0]['sale_price'] = '4275';
        $db->transBegin();
        $item->lockInventoryItem($id, true);
        $profiles->saveProfile($id, ItemUnitProfile::parse(json_encode($data)), $item->getInfo($id), '450.00');
        $this->assertTrue($db->transCommit());
        $this->assertSame($before, $profiles->forItem($id));
        // A temporary zero base must not turn an existing ratio into a free
        // package or re-anchor it after the base becomes positive again.
        $db->table('items')->where('item_id', $id)->update(['unit_price' => '0.00']);
        $data['units'][0]['sale_price'] = '0';
        $data['units'][0]['price_unchanged'] = true;
        $db->transBegin();
        $item->lockInventoryItem($id, true);
        $profiles->saveProfile($id, ItemUnitProfile::parse(json_encode($data)), $item->getInfo($id), '0.00');
        self::assertTrue($db->transCommit());
        self::assertSame($before, $profiles->forItem($id));
        $db->table('items')->where('item_id', $id)->update(['unit_price' => '450.00']);
        self::assertSame('4275.00', ItemUnitMath::sellingPrice('450.00', $profiles->resolveSelection($barcode)['snapshot']));
        $data['units'][0]['price_unchanged'] = false;
        // A deliberately changed explicit package price establishes a new ratio.
        $data['units'][0]['sale_price'] = '4000';
        $db->transBegin();
        $item->lockInventoryItem($id, true);
        $profiles->saveProfile($id, ItemUnitProfile::parse(json_encode($data)), $item->getInfo($id), '450.00');
        $this->assertTrue($db->transCommit());
        $newSnapshot = $profiles->resolveSelection($barcode)['snapshot'];
        $this->assertSame('450.00', $newSnapshot['price_base']);
        $this->assertSame('4800.00', ItemUnitMath::sellingPrice('540.00', $newSnapshot));
        // The old sale snapshot remains immutable.
        $this->assertSame('4275.00', ItemUnitMath::sellingPrice('450.00', $snapshot));
    }

    public function testSuggestionsSelectsExactUnitAndUsesAutomaticPrice(): void
    {
        $id          = $this->createTestItem();
        $item        = model(Item::class);
        $profiles    = model(ItemUnitProfile::class);
        $db          = db_connect();
        $barcode     = '00045' . $id . '4321';
        $baseBarcode = '00045' . $id . '1234';
        $packBarcode = '00045' . $id . '5432';
        $db->table('items')->where('item_id', $id)->update(['item_number' => $baseBarcode]);
        $profile = ItemUnitProfile::parse(json_encode([
            'base_code' => 'piece', 'revision' => 0, 'purchase_key' => 'base',
            'units'     => [
                ['key' => 'u1', 'label' => 'Carton', 'factor' => '100', 'barcode' => $barcode],
                ['key' => 'u2', 'label' => 'Pack', 'factor' => '10', 'barcode' => $packBarcode],
            ],
        ]));
        $db->transBegin();
        $item->lockInventoryItem($id, true);
        $profiles->saveProfile($id, $profile, $item->getInfo($id));
        $this->assertTrue($db->transCommit());
        $suggestion = ['value' => $id, 'label' => 'Test Item'];
        // Exact unit must be the result even when the name matches as well.
        $this->assertSame(['UNIT:' . $id . ':u1'], array_column($profiles->suggestions([$suggestion], $barcode), 'value'));
        $this->assertSame(['UNIT:' . $id . ':base'], array_column($profiles->suggestions([$suggestion], $baseBarcode), 'value'));
        $this->assertSame(['UNIT:' . $id . ':base', 'UNIT:' . $id . ':u1', 'UNIT:' . $id . ':u2'], array_column($profiles->suggestions([$suggestion], 'Test Item'), 'value'));
        $snapshot = $profiles->resolveSelection($barcode)['snapshot'];
        $this->assertNull($snapshot['fixed_price']);
        $this->assertSame('10000.00', ItemUnitMath::sellingPrice('100', $snapshot));
        $this->assertSame('100.000', ItemUnitMath::selectedQuantity('1', $snapshot));
        $pack = $profiles->resolveSelection($packBarcode)['snapshot'];
        $this->assertSame(['UNIT:' . $id . ':u2'], array_column($profiles->suggestions([$suggestion], $packBarcode), 'value'));
        $this->assertSame('1000.00', ItemUnitMath::sellingPrice('100', $pack));
        $this->assertSame('10.000', ItemUnitMath::selectedQuantity('1', $pack));
    }
}
