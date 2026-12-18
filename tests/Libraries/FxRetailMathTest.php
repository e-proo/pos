<?php

declare(strict_types=1);

use App\Libraries\FxRetailMath;
use PHPUnit\Framework\TestCase;

final class FxRetailMathTest extends TestCase
{
    public function testNearestAndTargetPreservingOnForeignReplacementCost(): void
    {
        $ten = FxRetailMath::calculate('SAR', '0.36319612', '450', 'fixed', '50', 10);
        self::assertSame('213.438254', FxRetailMath::visible($ten['raw']));
        self::assertSame('210', $ten['nearest']);
        self::assertSame('220', $ten['safe']);
        self::assertFalse($ten['nearest_eligible']);

        $hundred = FxRetailMath::calculate('SAR', '0.36319612', '450', 'fixed', '50', 100);
        self::assertSame('200', $hundred['nearest']);
        self::assertSame('300', $hundred['safe']);
        self::assertFalse($hundred['nearest_eligible']);
    }

    public function testExactTieAndPercentageAtHighestInputPrecision(): void
    {
        $exact = FxRetailMath::calculate('USD', '2.00000000', '100', 'percentage', '25', 100);
        self::assertSame('250', FxRetailMath::visible($exact['raw']));
        self::assertSame('300', $exact['nearest']);
        self::assertTrue($exact['nearest_eligible']);
        self::assertSame('50', FxRetailMath::visible($exact['target']));

        $tiny = FxRetailMath::calculate('USD', '0.00000001', '0.00000001', 'percentage', '0.00000001', 10);
        self::assertSame('0.00000000000000010000000001', FxRetailMath::visible($tiny['raw']));
        self::assertSame('0', $tiny['nearest']);
        self::assertSame('10', $tiny['safe']);
        self::assertFalse($tiny['nearest_eligible']);
    }

    public function testArabicDigitsAndOverflow(): void
    {
        self::assertSame('12.50000000', FxRetailMath::decimal(' ١٢٫٥ '));
        $this->expectException(InvalidArgumentException::class);
        FxRetailMath::calculate('SAR', '999999999999', '999999999999', 'fixed', '0', 100);
    }
}
