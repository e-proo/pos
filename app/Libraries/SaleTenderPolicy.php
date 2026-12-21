<?php

declare(strict_types=1);

namespace App\Libraries;

final class SaleTenderPolicy
{
    public const BANK_KEY = 'sale_tender_bank_enabled';
    public const CHECK_KEY = 'sale_tender_check_enabled';

    public static function enabled(array $config, string $method): bool
    {
        return match ($method) {
            'cash', 'credit' => true,
            'bank' => ($config[self::BANK_KEY] ?? '1') === '1',
            'check' => ($config[self::CHECK_KEY] ?? '1') === '1',
            default => false,
        };
    }

    public static function bankTypes(): array
    {
        return array_unique([
            lang('Sales.bank_transfer'),
            lang('Sales.wallet'),
            lang('Sales.bank_transfer', [], 'en'),
            lang('Sales.wallet', [], 'en'),
        ]);
    }

    public static function allowsPaymentType(array $config, string $type): bool
    {
        if (in_array($type, self::bankTypes(), true)) {
            return self::enabled($config, 'bank');
        }
        if (in_array($type, [lang('Sales.check'), lang('Sales.check', [], 'en')], true)) {
            return self::enabled($config, 'check');
        }

        return true;
    }

    public static function registerOptions(array $config, array $options): array
    {
        $options = array_filter(
            $options,
            static fn ($type): bool => self::allowsPaymentType($config, (string)$type),
            ARRAY_FILTER_USE_KEY
        );
        if (isset($options[lang('Sales.bank_transfer')])) {
            $options[lang('Sales.bank_transfer')] = lang('SalesCheckout.bank_transfer');
            unset($options[lang('Sales.wallet')]);
        }

        return $options;
    }
}
