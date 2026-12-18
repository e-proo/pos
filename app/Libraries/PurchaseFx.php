<?php

declare(strict_types=1);

namespace App\Libraries;

use InvalidArgumentException;

/** Exact monetary calculations for supplier documents; independent of retail price rounding. */
final class PurchaseFx
{
    public const BASE_CURRENCY = 'YER';
    public const CURRENCIES = ['YER', 'SAR', 'USD'];
    public const RATE_SCALE = 8;
    public const MONEY_SCALE = 4;
    public const UNIT_AMOUNT_SCALE = 8;

    public static function currency(string $value): string
    {
        if (!in_array($value, self::CURRENCIES, true)) {
            throw new InvalidArgumentException('unsupported_purchase_currency');
        }

        return $value;
    }

    /** YER per one unit of the document currency. Never accepts floating-point input. */
    public static function rate(string $currency, string $value): string
    {
        self::currency($currency);
        if (preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,8})?\z/', $value) !== 1) {
            throw new InvalidArgumentException('invalid_purchase_rate');
        }

        $normalized = bcadd($value, '0', self::RATE_SCALE);
        if (bccomp($normalized, '0', self::RATE_SCALE) <= 0
            || ($currency === self::BASE_CURRENCY && bccomp($normalized, '1', self::RATE_SCALE) !== 0)) {
            throw new InvalidArgumentException('invalid_purchase_rate');
        }

        return $normalized;
    }

    /** Convert an exact non-negative amount using a pinned rate and round once to YER DECIMAL(19,4). */
    public static function toYer(string $amount, string $currency, string $rate): string
    {
        if (preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,8})?\z/', $amount) !== 1) {
            throw new InvalidArgumentException('invalid_purchase_amount');
        }

        $value = bcmul($amount, self::rate($currency, $rate), self::UNIT_AMOUNT_SCALE + self::RATE_SCALE);
        // The shared Rounding_mode accepts a float; keep the half-up storage rounding exact here.
        $rounded = bcadd($value, '0.00005', self::MONEY_SCALE);
        if (bccomp($rounded, '1000000000000000', self::MONEY_SCALE) >= 0) {
            throw new InvalidArgumentException('purchase_yer_amount_overflow');
        }

        return $rounded;
    }
}
