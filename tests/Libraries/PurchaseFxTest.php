<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\PurchaseFx;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class PurchaseFxTest extends CIUnitTestCase
{
    #[DataProvider('validAmounts')]
    public function testToYer_ConvertsExactlyAtStoragePrecision(string $amount, string $currency, string $rate, string $expected): void
    {
        $this->assertSame($expected, PurchaseFx::toYer($amount, $currency, $rate));
    }

    public static function validAmounts(): array
    {
        return [
            ['100', 'SAR', '413', '41300.0000'],
            ['100.25', 'USD', '750.125', '75200.0313'],
            ['0.00005', 'YER', '1', '0.0001'],
            ['0.00004999', 'YER', '1.0', '0.0000'],
            ['999999999999999.9999', 'YER', '1', '999999999999999.9999'],
            ['0', 'SAR', '413.75', '0.0000'],
        ];
    }

    #[DataProvider('invalidAmounts')]
    public function testToYer_RejectsInvalidOrOverflowingValues(string $amount, string $currency, string $rate): void
    {
        $this->expectException(InvalidArgumentException::class);
        PurchaseFx::toYer($amount, $currency, $rate);
    }

    public static function invalidAmounts(): array
    {
        return [
            ['100', 'EUR', '1'],
            ['100', 'YER', '2'],
            ['100', 'USD', '0'],
            ['100', 'USD', '-20'],
            ['100', 'USD', '1e1'],
            ['100', 'USD', '1.000000001'],
            ['100', 'USD', '1,200'],
            ['1e2', 'USD', '1'],
            ['100.0.0', 'USD', '1'],
            ['999999999999999.99995', 'YER', '1'],
        ];
    }

    public function testRate_NormalizesWithoutFloatAndDoesNotUseGlobalScale(): void
    {
        $initialScale = bcscale(2);
        try {
            $this->assertSame('413.00000001', PurchaseFx::rate('SAR', '0413.00000001'));
            $this->assertSame('1.00000000', PurchaseFx::rate('YER', '1.0'));
            $this->assertSame('0.00000001', PurchaseFx::rate('USD', '0.00000001'));
        } finally {
            bcscale($initialScale);
        }
    }
}
