<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\ItemImportProfile;
use CodeIgniter\Test\CIUnitTestCase;
use DomainException;

/**
 * @internal
 */
final class ItemImportProfileTest extends CIUnitTestCase
{
    public function testMultipleUnitsAndArabicDigits(): void
    {
        $p = ItemImportProfile::units(['Base Unit' => 'حبة', 'Purchase Unit' => '٢',
            'Unit 1 Name'                          => 'باكيت', 'Unit 1 Factor' => '١٠', 'Unit 1 Barcode' => '0001',
            'Unit 2 Name'                          => 'كرتون', 'Unit 2 Factor' => '١٠٠', 'Unit 2 Price' => '۹۵۰۰'], null);
        $this->assertSame('piece', $p['base_code']);
        $this->assertSame('u2', $p['purchase_key']);
        $this->assertSame('10.000', $p['units']['u1']['factor']);
        $this->assertNull($p['units']['u1']['sale_price']);
        $this->assertSame('0001', $p['units']['u1']['barcode']);
        $this->assertSame('9500.00', $p['units']['u2']['sale_price']);
    }

    public function testUpdatePreservesExistingUnitsAndAllowsExplicitAutomaticPrice(): void
    {
        $old = ItemImportProfile::units(['Base Unit' => 'حبة', 'Unit 1 Name' => 'باكيت', 'Unit 1 Factor' => '10', 'Unit 1 Price' => '900',
            'Unit 1 Barcode'                         => '0001', 'Unit 2 Name' => 'كرتون', 'Unit 2 Factor' => '100'], null);
        $old['revision'] = 3;
        $this->assertNull(ItemImportProfile::units(['Item Name' => 'new'], $old));
        $update = ItemImportProfile::units(['Unit 1 Name' => 'باكيت', 'Unit 1 Price' => 'تلقائي'], $old);
        $this->assertSame(3, $update['revision']);
        $this->assertNull($update['units']['u1']['sale_price']);
        $this->assertSame('0001', $update['units']['u1']['barcode']);
        $this->assertSame(array_replace($old['units']['u2'], ['price_unchanged' => true]), $update['units']['u2']);
        $this->assertFalse($update['units']['u1']['price_unchanged']);
    }

    public function testDifferentBaseCannotRewriteStockProfile(): void
    {
        $old = ItemImportProfile::units(['Base Unit' => 'حبة'], null);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('base_locked');
        ItemImportProfile::units(['Base Unit' => 'كيلو'], $old);
    }

    public function testMissingUnitNameRejectsFactor(): void
    {
        $this->expectException(DomainException::class);
        ItemImportProfile::units(['Unit 1 Factor' => '30'], null);
    }

    public function testForeignCurrenciesCannotBeMixed(): void
    {
        $this->expectException(DomainException::class);
        ItemImportProfile::foreign(['Cost SAR' => '2', 'Cost USD' => '1']);
    }
}
