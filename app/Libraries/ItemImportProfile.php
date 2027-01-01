<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\ItemUnitProfile;
use DomainException;

/**
 * Convert the optional spreadsheet columns into the same unit contract as the item form.
 */
final class ItemImportProfile
{
    public const MAX_UNITS = 12;

    public static function number(string $value, int $whole = 13, int $scale = 2): string
    {
        $value = strtr(trim($value), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰'                           => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٫' => '.']);
        if (!preg_match('/\A\d{1,' . $whole . '}(?:\.\d{1,' . $scale . '})?\z/D', $value)) {
            throw new DomainException('number');
        }

        return $value;
    }

    private static function value(array $row, string $key): string
    {
        return trim((string) ($row[$key] ?? ''));
    }

    public static function hasUnits(array $row): bool
    {
        foreach ($row as $key => $value) {
            if (($key === 'Base Unit' || $key === 'Purchase Unit' || preg_match('/\AUnit (?:[1-9]|1[0-2]) (?:Name|Factor|Price|Barcode)\z/D', $key))
                && trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function base(string $name): string
    {
        $aliases = [
            'piece' => 'piece', 'حبة' => 'piece', 'حبه' => 'piece', 'قطعة' => 'piece',
            'kg'    => 'kg', 'كيلو' => 'kg', 'كجم' => 'kg', 'كيلوغرام' => 'kg',
            'litre' => 'litre', 'liter' => 'litre', 'لتر' => 'litre',
            'metre' => 'metre', 'meter' => 'metre', 'متر' => 'metre',
        ];
        $code = $aliases[mb_strtolower($name)] ?? null;
        if ($code === null) {
            throw new DomainException('invalid_profile');
        }

        return $code;
    }

    /**
     * Blank update fields retain prior values, and new blank prices use automatic conversion.
     */
    public static function units(array $row, ?array $existing): ?array
    {
        if (!self::hasUnits($row)) {
            return null;
        }
        $baseName = self::value($row, 'Base Unit');
        $base     = $baseName === '' ? ($existing['base_code'] ?? 'piece') : self::base($baseName);
        if ($existing && $base !== $existing['base_code']) {
            throw new DomainException('base_locked');
        }
        $units  = [];
        $byName = [];

        foreach ($existing['units'] ?? [] as $key => $u) {
            $units[$key] = ['key' => $key, 'label' => $u['label'], 'factor' => (string) $u['factor'],
                'sale_price'      => $u['sale_price'] === null ? null : (string) $u['sale_price'], 'barcode' => $u['barcode'], 'price_unchanged' => true];
            $byName[mb_strtolower($u['label'])] = $key;
        }

        $slots = [];
        $seen  = [];

        for ($slot = 1; $slot <= self::MAX_UNITS; $slot++) {
            $name    = self::value($row, "Unit {$slot} Name");
            $factor  = self::value($row, "Unit {$slot} Factor");
            $price   = self::value($row, "Unit {$slot} Price");
            $barcode = self::value($row, "Unit {$slot} Barcode");
            if ($name === '') {
                if ($factor !== '' || $price !== '' || $barcode !== '') {
                    throw new DomainException('invalid_profile');
                }

                continue;
            }
            $folded = mb_strtolower($name);
            if (isset($seen[$folded])) {
                throw new DomainException('duplicate_unit');
            }
            $seen[$folded] = true;
            $key           = $byName[$folded] ?? null;
            if ($key === null) {
                for ($i = 1; $i <= 99; $i++) {
                    if (!isset($units['u' . $i])) {
                        $key = 'u' . $i;
                        break;
                    }
                }
                if ($factor === '' || $key === null || count($units) >= self::MAX_UNITS) {
                    throw new DomainException('invalid_profile');
                }
                $units[$key] = ['key' => $key, 'label' => $name, 'factor' => '', 'sale_price' => null, 'barcode' => null];
            }
            if ($factor !== '') {
                $units[$key]['factor'] = ItemUnitMath::factor(self::number($factor, 12, 3), $base);
            }
            if ($price !== '') {
                $units[$key]['price_unchanged'] = false;
                $units[$key]['sale_price']      = in_array(mb_strtolower($price), ['auto', 'تلقائي'], true) ? null : self::number($price);
            }
            if ($barcode !== '') {
                $units[$key]['barcode'] = $barcode;
            }
            $slots[$slot] = $key;
        }
        $purchase    = $existing['purchase_key'] ?? 'base';
        $rawPurchase = self::value($row, 'Purchase Unit');
        if ($rawPurchase !== '') {
            $raw = self::number($rawPurchase, 2, 1);
            if (str_contains($raw, '.') || (int) $raw > self::MAX_UNITS) {
                throw new DomainException('invalid_profile');
            }
            $purchase = (int) $raw === 0 ? 'base' : ($slots[(int) $raw] ?? throw new DomainException('invalid_profile'));
        }

        return ItemUnitProfile::parse(json_encode(['base_code' => $base, 'purchase_key' => $purchase,
            'revision'                                         => (int) ($existing['revision'] ?? 0), 'units' => array_values($units)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function foreign(array $row): ?array
    {
        $result = null;

        foreach (['SAR', 'USD'] as $currency) {
            $amount = self::value($row, 'Cost ' . $currency);
            if ($amount === '') {
                continue;
            }
            $amount = self::number($amount, 13, 8);
            if ($result !== null || bccomp($amount, '0', 8) <= 0) {
                throw new DomainException('foreign_cost');
            }
            $result = [$currency, FxRetailMath::decimal($amount)];
        }

        return $result;
    }
}
