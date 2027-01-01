<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\FxRetail;
use App\Models\Item;
use App\Models\ItemUnitProfile;
use App\Libraries\ItemUnitMath;
use App\Models\PurchaseFxRate;
use DateTimeImmutable;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;

/**
 * @internal
 */
final class FxRetailTest extends CIUnitTestCase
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

    public function testSaleDisplayDataUsesRecordedSourceAcrossCurrenciesWithoutFxLookup(): void
    {
        $fx  = model(FxRetail::class);
        $ids = [];

        foreach (['SAR', 'USD', 'YER'] as $currency) {
            $id             = $this->createTestItem();
            $ids[$currency] = $id;
            $fx->source($id, $currency, '2.50000000', 'Verified fixture ' . $currency, 'fixed', '1', 1);
        }
        $fallback = $this->createTestItem();
        $rows     = $fx->saleDisplayData([...array_values($ids), $fallback]);

        foreach ($ids as $currency => $id) {
            $this->assertSame($currency, $rows[$id]['original_currency']);
            $this->assertSame('2.50000000', $rows[$id]['original_cost']);
            $this->assertSame('1.000', $rows[$id]['original_unit_qty']);
            $this->assertSame(0, bccomp('1', $rows[$id]['cost_price'], 8));
        }
        $this->assertArrayNotHasKey('original_currency', $rows[$fallback]);
        $this->assertSame(0, bccomp('1', $rows[$fallback]['cost_price'], 8));
        // A changed source pack must not be reinterpreted by the display path.
        $this->db->table('fx_retail_sources')->where('item_id', $ids['SAR'])->update(['source_unit_qty' => '3.000']);
        $this->assertArrayNotHasKey('original_currency', $fx->saleDisplayData([$ids['SAR']])[$ids['SAR']]);
        $this->assertSame('USD', $fx->saleDisplayData([$ids['USD']])[$ids['USD']]['original_currency']);
    }

    public function testSourceRecognizesAliasesAndPackagesButNotDifferentBaseMeasure(): void
    {
        $fx       = model(FxRetail::class);
        $profiles = model(ItemUnitProfile::class);
        $item     = model(Item::class);

        foreach (['piece', 'kg'] as $base) {
            $id = $this->createTestItem();
            $this->db->table('items')->where('item_id', $id)->update(['pack_name' => 'Each']);
            $fx->source($id, 'SAR', '2.5', 'Verified fixture', 'fixed', '1', 1);
            $this->db->table('items')->where('item_id', $id)->update(['pack_name' => 'حبة']);
            $profile = ItemUnitProfile::parse(json_encode(['base_code' => $base, 'revision' => 0, 'units' => [
                ['key' => 'u1', 'label' => 'Carton', 'factor' => '10'],
            ]]));
            $this->db->transBegin();
            $item->lockInventoryItem($id, true);
            $profiles->saveProfile($id, $profile, $item->getInfo($id));
            $this->assertTrue($this->db->transCommit());
            $display = $fx->saleDisplayData([$id])[$id];
            if ($base === 'piece') {
                $this->assertSame('SAR', $display['original_currency']);
            } else {
                $this->assertArrayNotHasKey('original_currency', $display);
            }
        }
    }
    public function testApprovedBasePriceAndReversalUpdatePackageAndDraftWithoutChangingAnchor(): void
    {
        $fx       = model(FxRetail::class);
        $profiles = model(ItemUnitProfile::class);
        $item     = model(Item::class);
        $id       = $this->createTestItem();
        $this->db->table('items')->where('item_id', $id)->update(['pack_name' => 'Each', 'unit_price' => '400.00']);
        $fx->configure(10, true);
        $fx->source($id, 'SAR', '1', 'Rated fixture', 'fixed', '0', 1);
        $now = new DateTimeImmutable();
        model(PurchaseFxRate::class)->recordManual('SAR', '450', $now, 'Rate fixture', 1, bin2hex(random_bytes(16)), $now);
        $profile = ItemUnitProfile::parse(json_encode(['base_code' => 'piece', 'revision' => 0, 'units' => [
            ['key' => 'u1', 'label' => 'Pack', 'factor' => '10', 'sale_price' => '3800'],
            ['key' => 'u2', 'label' => 'Box', 'factor' => '10'],
        ]]));
        $this->db->transBegin();
        $item->lockInventoryItem($id, true);
        $profiles->saveProfile($id, $profile, $item->getInfo($id));
        self::assertTrue($this->db->transCommit());
        $saved = $profiles->forItem($id);
        $snapshot = ItemUnitProfile::snapshot($saved, 'u1');
        $cart = [['item_id' => $id, 'unit_snapshot' => $snapshot, 'price' => '3800.00', 'fx_catalog_price' => '400.00']];
        $preview = $fx->preview([$id]);
        self::assertSame('ready', $preview['lines'][0]['status']);
        self::assertSame('400.00', $item->getInfo($id)->unit_price);
        $approved = $fx->approve([$id], [$id => 'custom:450'], $preview['hash'], bin2hex(random_bytes(24)), 1);
        self::assertSame('450.00', $item->getInfo($id)->unit_price);
        self::assertSame('4275.00', FxRetail::changedCatalogLines($this->db, $cart)[0]['unit_price']);
        self::assertSame('4500.00', ItemUnitMath::sellingPrice('450.00', ItemUnitProfile::snapshot($saved, 'u2')));
        self::assertSame($saved, $profiles->forItem($id));
        $fx->reverse($approved, 'Fixture reversal', bin2hex(random_bytes(24)), 1);
        self::assertSame('400.00', $item->getInfo($id)->unit_price);
        self::assertSame('3800.00', ItemUnitMath::sellingPrice('400.00', $snapshot));
        self::assertSame($saved, $profiles->forItem($id));
    }
}
