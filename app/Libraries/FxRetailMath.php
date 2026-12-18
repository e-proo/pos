<?php

declare(strict_types=1);

namespace App\Libraries;

use InvalidArgumentException;

final class FxRetailMath
{
    public static function decimal(string $value): string
    {
        $value = strtr(trim($value), ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.']);
        if (!preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,8})?\z/D', $value)) {
            throw new InvalidArgumentException('invalid');
        }

        return bcadd($value, '0', 8);
    }

    public static function calculate(string $currency, string $source, string $rate, string $kind, string $margin, int $step): array
    {
        $source = self::decimal($source);
        $rate = PurchaseFx::rate($currency, $rate);
        $margin = self::decimal($margin);
        if (!in_array($step, [10, 100], true) || !in_array($kind, ['fixed', 'percentage'], true) || bccomp($source, '0', 8) <= 0) {
            throw new InvalidArgumentException('invalid');
        }

        // Two 8-place factors followed by a percentage (denominator 100): 26 places are exact.
        $scale = 26;
        $replacement = bcmul($source, $rate, $scale);
        $target = $kind === 'fixed' ? $margin : bcdiv(bcmul($replacement, $margin, $scale), '100', $scale);
        $raw = bcadd($replacement, $target, $scale);
        $floor = bcmul(bcdiv($raw, (string) $step, 0), (string) $step, 0);
        $delta = bcsub($raw, $floor, $scale);
        $ceil = bccomp($delta, '0', $scale) > 0 ? bcadd($floor, (string) $step, 0) : $floor;
        $nearest = bccomp(bcmul($delta, '2', $scale), (string) $step, $scale) >= 0 ? $ceil : $floor;
        if (bccomp($ceil, '10000000000000', 0) >= 0) {
            throw new InvalidArgumentException('invalid');
        }

        return [
            'replacement' => $replacement, 'target' => $target, 'raw' => $raw,
            'nearest' => $nearest, 'safe' => $ceil,
            'nearest_margin' => bcsub($nearest, $replacement, $scale),
            'safe_margin' => bcsub($ceil, $replacement, $scale),
            'nearest_eligible' => bccomp($nearest, '0', 0) > 0 && bccomp($nearest, $raw, $scale) >= 0,
        ];
    }

    public static function visible(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
