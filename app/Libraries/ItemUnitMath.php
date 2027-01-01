<?php

declare(strict_types=1);

namespace App\Libraries;

use DomainException;

/**
 * Canonical units are the existing inventory DECIMAL(15,3). Never use binary floats here.
 */
final class ItemUnitMath
{
    public const BASE_CODES = ['piece', 'kg', 'litre', 'metre'];
    public const MAX        = '999999999999.999';

    public static function quantity(mixed $value, bool $signed = false, bool $whole = false): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new DomainException('invalid_quantity');
        }
        $value   = (string) $value;
        $pattern = $signed ? '/\A-?\d{1,12}(?:\.\d{1,3})?\z/D' : '/\A\d{1,12}(?:\.\d{1,3})?\z/D';
        if (!preg_match($pattern, $value) || ($whole && bccomp($value, bcadd($value, '0', 0), 3) !== 0)) {
            throw new DomainException('invalid_quantity');
        }

        return bcadd($value, '0', 3);
    }

    public static function factor(mixed $value, string $baseCode): string
    {
        $factor = self::quantity($value, false, $baseCode === 'piece');
        if (!in_array($baseCode, self::BASE_CODES, true) || bccomp($factor, '0', 3) <= 0) {
            throw new DomainException('invalid_factor');
        }

        return $factor;
    }

    public static function convert(mixed $quantity, mixed $factor, string $baseCode, bool $signed = false): string
    {
        $factor   = self::factor($factor, $baseCode);
        $quantity = self::quantity($quantity, $signed);
        $exact    = bcmul($quantity, $factor, 6);
        $base     = bcadd($exact, '0', 3);
        if (bccomp($base, $exact, 6) !== 0 || bccomp(ltrim($base, '-'), self::MAX, 3) > 0
                                           || ($baseCode === 'piece' && bccomp($base, bcadd($base, '0', 0), 3) !== 0)) {
            throw new DomainException('precision_or_capacity');
        }

        return $base;
    }

    public static function combine(mixed $packages, mixed $loose, string $factor, string $baseCode): string
    {
        $packs = self::quantity($packages, false, true);
        $loose = self::quantity($loose, false, $baseCode === 'piece');

        return self::quantity(bcadd(self::convert($packs, $factor, $baseCode), $loose, 3));
    }

    /**
     * Equivalent count only; never claims physical packages are sealed.
     */
    public static function split(string $base, string $factor): array
    {
        $base   = self::quantity($base, true);
        $factor = self::quantity($factor);
        if (bccomp($factor, '1', 3) <= 0) {
            return ['negative' => bccomp($base, '0', 3) < 0, 'packs' => '0', 'loose' => ltrim($base, '-')];
        }
        $abs   = ltrim($base, '-');
        $packs = bcdiv($abs, $factor, 0);

        return ['negative' => bccomp($base, '0', 3) < 0, 'packs' => $packs,
            'loose'        => bcsub($abs, bcmul($packs, $factor, 3), 3)];
    }

    public static function selectedQuantity(mixed $value, array $snapshot, bool $signed = false): string
    {
        $whole = ($snapshot['key'] === 'base' && $snapshot['base_code'] === 'piece') || $snapshot['key'] !== 'base';

        return self::convert(self::quantity($value, $signed, $whole), $snapshot['factor'], $snapshot['base_code'], $signed);
    }

    public static function soldBase(array $line): string
    {
        return isset($line['unit_snapshot']) ? self::selectedQuantity((string) $line['quantity'], $line['unit_snapshot'], true)
            : number_format((float) $line['quantity'], 3, '.', '');
    }

    public static function sellingPrice(string $basePrice, array $snapshot): string
    {
        $factor = self::factor($snapshot['factor'] ?? null, $snapshot['base_code'] ?? 'kg');
        if (!preg_match('/\A\d{1,13}(?:\.\d{1,2})?\z/D', $basePrice)) {
            throw new DomainException('invalid_price');
        }
        $price  = $snapshot['fixed_price'] ?? null;
        $anchor = $snapshot['price_base'] ?? null;
        if ($price === null) {
            $price = bcadd(bcmul($basePrice, $factor, 5), '0.005', 2);
        } elseif ($anchor !== null && bccomp($anchor, '0', 2) > 0) {
            // Exact ratio of original package price to original base sale price.
            $price = bcadd(bcdiv(bcmul($basePrice, $price, 4), $anchor, 3), '0.005', 2);
        }
        if (!preg_match('/\A\d{1,13}(?:\.\d{1,2})?\z/D', $price)) {
            throw new DomainException('invalid_price');
        }

        return $price;
    }

    public static function compact(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
