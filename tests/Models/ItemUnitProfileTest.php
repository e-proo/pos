<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Libraries\ItemUnitMath;
use App\Models\Inventory_control;
use App\Models\Item;
use App\Models\ItemUnitProfile;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;
use DomainException;

final class ItemUnitProfileTest extends CIUnitTestCase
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

    public function testUnitSetupAndCountPreserveSingleStockBalance(): void
    {
        $id=$this->createTestItem();
        $db=db_connect();
        $db->table('item_quantities')->insert(['item_id'=>$id,'location_id'=>1,'quantity'=>'595.000']);
        $profile=ItemUnitProfile::parse(json_encode(['base_code'=>'piece','revision'=>0,'purchase_key'=>'u1','units'=>[
            ['key'=>'u1','label'=>'Carton','factor'=>'30','sale_price'=>'2700','barcode'=>'UNIT-TEST-'.$id],
            ['key'=>'u2','label'=>'Bundle','factor'=>'6','sale_price'=>'550'],
        ]]));
        $db->transBegin();
        model(Item::class)->lockInventoryItem($id,true);
        model(ItemUnitProfile::class)->saveProfile($id,$profile,model(Item::class)->getInfo($id));
        self::assertTrue($db->transCommit());
        self::assertSame(595.0,$this->getItemQuantity($id,1));
        $saved=model(ItemUnitProfile::class)->forItem($id);
        self::assertSame(1,$saved['revision']);
        self::assertSame('30.000',$saved['units']['u1']['factor']);
        $selected=model(ItemUnitProfile::class)->resolveSelection('UNIT-TEST-'.$id);
        self::assertSame($id,$selected['item_id']);
        self::assertSame('2700.00',$selected['snapshot']['fixed_price']);
        $control=model(Inventory_control::class);
        $components=['key'=>'u1','factor'=>'30.000','revision'=>1,'packs'=>'18','loose'=>'25'];
        $request=bin2hex(random_bytes(16));
        $control->countStock($id,1,1,'565','595','Count test',$request,$components);
        self::assertSame(565.0,$this->getItemQuantity($id,1));
        $control->countStock($id,1,1,'565','595','Count test',$request,$components);
        self::assertSame(565.0,$this->getItemQuantity($id,1));
        self::assertSame(1,$db->table('inventory_control_events')->where('request_key',$request)->countAllResults());
        try {
            $control->countStock($id,1,1,'566','565','Mismatch',bin2hex(random_bytes(16)),$components);
            self::fail('Wrong converted total accepted');
        } catch (DomainException) { self::assertSame(565.0,$this->getItemQuantity($id,1)); }
    }

    public function testSuggestions_SelectsExactUnitAndUsesAutomaticPrice(): void
    {
        $id = $this->createTestItem();
        $item = model(Item::class);
        $profiles = model(ItemUnitProfile::class);
        $db = db_connect();
        $barcode = '00045' . $id . '4321';
        $baseBarcode = '00045' . $id . '1234';
        $packBarcode = '00045' . $id . '5432';
        $db->table('items')->where('item_id', $id)->update(['item_number' => $baseBarcode]);
        $profile = ItemUnitProfile::parse(json_encode([
            'base_code' => 'piece', 'revision' => 0, 'purchase_key' => 'base',
            'units' => [
                ['key' => 'u1', 'label' => 'Carton', 'factor' => '100', 'barcode' => $barcode],
                ['key' => 'u2', 'label' => 'Pack', 'factor' => '10', 'barcode' => $packBarcode],
            ],
        ]));
        $db->transBegin();
        $item->lockInventoryItem($id, true);
        $profiles->saveProfile($id, $profile, $item->getInfo($id));
        self::assertTrue($db->transCommit());
        $suggestion = ['value' => $id, 'label' => 'Test Item'];
        // Exact unit must be the result even when the name matches as well.
        self::assertSame(['UNIT:' . $id . ':u1'], array_column($profiles->suggestions([$suggestion], $barcode), 'value'));
        self::assertSame(['UNIT:' . $id . ':base'], array_column($profiles->suggestions([$suggestion], $baseBarcode), 'value'));
        self::assertSame(['UNIT:' . $id . ':base', 'UNIT:' . $id . ':u1', 'UNIT:' . $id . ':u2'], array_column($profiles->suggestions([$suggestion], 'Test Item'), 'value'));
        $snapshot = $profiles->resolveSelection($barcode)['snapshot'];
        self::assertNull($snapshot['fixed_price']);
        self::assertSame('10000.00', ItemUnitMath::sellingPrice('100', $snapshot));
        self::assertSame('100.000', ItemUnitMath::selectedQuantity('1', $snapshot));
        $pack = $profiles->resolveSelection($packBarcode)['snapshot'];
        self::assertSame(['UNIT:' . $id . ':u2'], array_column($profiles->suggestions([$suggestion], $packBarcode), 'value'));
        self::assertSame('1000.00', ItemUnitMath::sellingPrice('100', $pack));
        self::assertSame('10.000', ItemUnitMath::selectedQuantity('1', $pack));
    }
}
