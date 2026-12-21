<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\SaleTenderPolicy;
use CodeIgniter\Test\CIUnitTestCase;

final class SaleTenderPolicyTest extends CIUnitTestCase
{
    public function testEnabled_PreservesExistingStoreDefaults(): void
    {
        self::assertTrue(SaleTenderPolicy::enabled([], 'bank'));
        self::assertTrue(SaleTenderPolicy::enabled([], 'check'));
        self::assertFalse(SaleTenderPolicy::enabled([], 'unknown'));
    }

    public function testEnabled_ChangesOptionalMethodsIndependently(): void
    {
        $cashAndBank = [SaleTenderPolicy::BANK_KEY => '1', SaleTenderPolicy::CHECK_KEY => '0'];
        $cashAndCheck = [SaleTenderPolicy::BANK_KEY => '0', SaleTenderPolicy::CHECK_KEY => '1'];

        self::assertTrue(SaleTenderPolicy::enabled($cashAndBank, 'bank'));
        self::assertFalse(SaleTenderPolicy::enabled($cashAndBank, 'check'));
        self::assertFalse(SaleTenderPolicy::enabled($cashAndCheck, 'bank'));
        self::assertTrue(SaleTenderPolicy::enabled($cashAndCheck, 'check'));

        $disabled = [SaleTenderPolicy::BANK_KEY => '0', SaleTenderPolicy::CHECK_KEY => '0', 'invoice_enable' => '0'];
        self::assertTrue(SaleTenderPolicy::enabled($disabled, 'cash'));
        self::assertTrue(SaleTenderPolicy::enabled($disabled, 'credit'));
    }

    public function testRegisterOptions_KeepsCanonicalBankIdentityAndFiltersBothBankAliases(): void
    {
        $bank = lang('Sales.bank_transfer');
        $wallet = lang('Sales.wallet');
        $check = lang('Sales.check');
        $cash = lang('Sales.cash');
        $options = [$cash => $cash, $bank => $bank, $wallet => $wallet, $check => $check];

        self::assertSame([$cash => $cash, $bank => lang('SalesCheckout.bank_transfer'), $check => $check],
            SaleTenderPolicy::registerOptions([], $options));

        self::assertSame([$cash => $cash, $check => $check],
            SaleTenderPolicy::registerOptions([SaleTenderPolicy::BANK_KEY => '0'], $options));
        self::assertFalse(SaleTenderPolicy::allowsPaymentType([SaleTenderPolicy::BANK_KEY => '0'], $wallet));
        self::assertFalse(SaleTenderPolicy::allowsPaymentType([SaleTenderPolicy::CHECK_KEY => '0'], $check));
    }
}
