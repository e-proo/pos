<?php

namespace Tests\Libraries;

use App\Libraries\RegisterCheckout;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegisterCheckoutTest extends TestCase
{
    public static function tenders(): iterable
    {
        yield ['', 0, null];
        yield ['0', 0, '0'];
        yield ['١٢٫٣٥', 2, '12.35'];
        yield ['۱۲,۳۰', 2, '12.30'];
        yield ['250', 0, '250'];
    }

    #[DataProvider('tenders')]
    public function testCanonicalNumbers(string $input, int $scale, ?string $expected): void
    {
        self::assertSame($expected, RegisterCheckout::tender($input, $scale));
    }

    public static function invalidTenders(): iterable
    {
        yield ['-1'];
        yield ['1e5'];
        yield ['12,345'];
        yield ['12.345'];
        yield ['١٢٬٣٤٥'];
        yield ['12 34'];
        yield ['1234567890123'];
    }

    #[DataProvider('invalidTenders')]
    public function testInvalidAmountsAreRejected(string $input): void
    {
        $this->expectExceptionMessage('SalesCheckout.invalid_amount');
        RegisterCheckout::tender($input, 2);
    }

    public static function settlements(): iterable
    {
        yield [null, '200', '200', '0', false, ['tender' => '200.00', 'paid' => '200.00', 'due' => '0.00']];
        yield ['250', '200', '200', '0', false, ['tender' => '250', 'paid' => '250.00', 'due' => '-50.00']];
        yield ['50', '200', '200', '0', true, ['tender' => '50', 'paid' => '50.00', 'due' => '150.00']];
        yield [null, '200', '200', '0', true, ['tender' => '0', 'paid' => '0.00', 'due' => '200.00']];
        yield [null, '200', '200', '50', false, ['tender' => '150.00', 'paid' => '200.00', 'due' => '0.00']];
        yield [null, '10.03', '10.05', '0', false, ['tender' => '10.05', 'paid' => '10.05', 'due' => '0.00']];
        yield ['5', '10.03', '10.05', '0', true, ['tender' => '5', 'paid' => '5.00', 'due' => '5.03']];
    }

    #[DataProvider('settlements')]
    public function testSettlement(?string $cash, string $total, string $cashTotal, string $paid, bool $credit, array $expected): void
    {
        self::assertSame($expected, RegisterCheckout::settle($cash, $total, $cashTotal, $paid, $credit, 2));
    }

    public function testUnderpaymentDoesNotCreateCredit(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SalesCheckout.short_payment');
        RegisterCheckout::settle('50', '200', '200', '0', false, 0);
    }

    public function testPaidSaleCannotBecomeCredit(): void
    {
        $this->expectExceptionMessage('SalesCheckout.credit_not_needed');
        RegisterCheckout::settle('200', '200', '200', '0', true, 0);
    }
}
