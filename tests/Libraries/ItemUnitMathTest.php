<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\ItemUnitMath;
use App\Models\ItemUnitProfile;
use DomainException;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class ItemUnitMathTest extends TestCase
{
    public function testCartonsAndLooseUnits(): void
    {
        $this->assertSame('600.000', ItemUnitMath::convert('20', '30', 'piece'));
        $this->assertSame(['negative' => false, 'packs' => '19', 'loose' => '25.000'], ItemUnitMath::split('595', '30'));
        $this->assertSame('565.000', ItemUnitMath::combine('18', '25', '30', 'piece'));
        $this->assertSame(['negative' => true, 'packs' => '1', 'loose' => '5.000'], ItemUnitMath::split('-35', '30'));
    }

    public function testWeightAndExactLimits(): void
    {
        $this->assertSame('0.250', ItemUnitMath::convert('250', '0.001', 'kg'));
        $this->assertSame('50.250', ItemUnitMath::combine('2', '0.25', '25', 'kg'));
        $this->assertSame('999999999999.999', ItemUnitMath::convert('999999999999.999', '1', 'kg'));

        foreach ([['0.001', '0.001', 'kg'], ['0.5', '1', 'piece'], ['999999999999', '2', 'piece'], ['1', '0', 'piece']] as $input) {
            try {
                ItemUnitMath::convert(...$input);
                $this->fail('Expected conversion to be rejected');
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }
    }

    public function testProfileDistinctUnitsAndPurchaseDefault(): void
    {
        $profile = ItemUnitProfile::parse(json_encode(['base_code' => 'piece', 'revision' => 0, 'purchase_key' => 'u1', 'units' => [
            ['key' => 'u1', 'label' => 'Carton', 'factor' => '30', 'sale_price' => '2700', 'barcode' => '8900000000001'],
            ['key' => 'u2', 'label' => 'Bundle', 'factor' => '6', 'sale_price' => '550', 'barcode' => null],
        ]]));
        $this->assertSame('30.000', ItemUnitProfile::purchaseFactor($profile));
        $this->assertSame('550.00', $profile['units']['u2']['sale_price']);
        $this->assertSame('u1', ItemUnitProfile::primaryPack($profile)['unit_key']);
    }

    public function testRelativePackagePriceKeepsExactRatio(): void
    {
        $ratio = ['factor' => '10.000', 'fixed_price' => '3800.00', 'price_base' => '400.00'];
        $this->assertSame('3800.00', ItemUnitMath::sellingPrice('400.00', $ratio));
        $this->assertSame('4275.00', ItemUnitMath::sellingPrice('450.00', $ratio));
        $this->assertSame('3800.00', ItemUnitMath::sellingPrice('400.00', $ratio));
        $this->assertSame('4500.00', ItemUnitMath::sellingPrice('450.00', ['factor' => '10.000']));
        $this->assertSame('0.00', ItemUnitMath::sellingPrice('450.00', array_replace($ratio, ['fixed_price' => '0.00'])));
        $this->assertSame('4725.00', ItemUnitMath::sellingPrice('450.00', array_replace($ratio, ['fixed_price' => '4200.00'])));
        $this->assertSame('0.67', ItemUnitMath::sellingPrice('1.00', ['factor' => '1.000', 'fixed_price' => '2.00', 'price_base' => '3.00']));
        $this->assertSame('0.00', ItemUnitMath::sellingPrice('0.00', $ratio));
        $this->assertSame('3800.00', ItemUnitMath::sellingPrice('500.00', array_replace($ratio, ['price_base' => null])));
    }

    public function testDuplicateAliasesRejected(): void
    {
        $this->expectException(DomainException::class);
        ItemUnitProfile::parse(json_encode(['base_code' => 'piece', 'revision' => 0, 'units' => [
            ['key' => 'u1', 'label' => 'A', 'factor' => '30', 'barcode' => '123'],
            ['key' => 'u2', 'label' => 'B', 'factor' => '6', 'barcode' => '123'],
        ]]));
    }
}
