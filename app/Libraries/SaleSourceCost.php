<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\FxRetail;
use App\Models\ItemUnitProfile;

final class SaleSourceCost
{
    public static function enabled(array $config): bool
    {
        foreach (['first', 'second', 'third'] as $position) {
            if (($config['suggestions_' . $position . '_column'] ?? '') === 'cost_price') {
                return true;
            }
        }

        return false;
    }

    public static function cartEnabled(array $config): bool
    {
        if (array_key_exists('sales_show_purchase_cost', $config)) {
            return in_array($config['sales_show_purchase_cost'], ['1', 1, true], true);
        }

        return self::enabled($config);
    }

    public function suggestions(array $suggestions): array
    {
        $selections = [];

        foreach ($suggestions as $index => $entry) {
            $value = (string) ($entry['value'] ?? '');
            if (preg_match('/\AUNIT:([1-9][0-9]{0,9}):(base|u[1-9][0-9]?)\z/D', $value, $match)) {
                $selections[$index] = ['id' => (int) $match[1], 'key' => $match[2]];
            } elseif (ctype_digit($value) && $value !== '0') {
                $selections[$index] = ['id' => (int) $value, 'key' => null];
            }
        }
        if ($selections === []) {
            return $suggestions;
        }

        $ids      = array_values(array_unique(array_column($selections, 'id')));
        $costs    = model(FxRetail::class)->saleDisplayData($ids);
        $profiles = model(ItemUnitProfile::class)->forItems($ids);

        foreach ($selections as $index => $selection) {
            if (!isset($costs[$selection['id']])) {
                continue;
            }
            $factor = '1';
            if ($selection['key'] !== null && $selection['key'] !== 'base') {
                $factor = $profiles[$selection['id']]['units'][$selection['key']]['factor'] ?? null;
                if ($factor === null) {
                    continue;
                }
            }
            $quote = self::quote($costs[$selection['id']], $factor);
            if ($quote !== null) {
                $suggestions[$index]['label'] .= ' · ' . lang($quote['label']) . ': ' . $quote['amount'] . ' ' . $quote['currency'];
            }
        }

        return $suggestions;
    }

    public function cart(array $cart): array
    {
        $items = array_filter($cart, static fn (array $line): bool => (int) $line['item_type'] === ITEM && empty($line['fx_skip_catalog']));
        if ($items === []) {
            return [];
        }
        $rows   = model(FxRetail::class)->saleDisplayData(array_column($items, 'item_id'));
        $result = [];

        foreach ($items as $index => $line) {
            $row    = $rows[(int) $line['item_id']] ?? [];
            $factor = (string) ($line['unit_snapshot']['factor'] ?? '1');
            $quote  = self::quote($row, $factor, isset($line['cost_price']) ? (string) $line['cost_price'] : null);
            if ($quote !== null) {
                $result[$index] = $quote;
            }
        }

        return $result;
    }

    public static function quote(array $row, string $factor, ?string $lineCost = null): ?array
    {
        if (!self::decimal($factor) || bccomp($factor, '0', 8) <= 0) {
            return null;
        }

        $sourceCost = $row['original_cost'] ?? null;
        $sourceUnit = $row['original_unit_qty'] ?? null;
        $currency   = $row['original_currency'] ?? null;
        if (self::decimal($sourceCost) && self::decimal($sourceUnit) && bccomp($sourceCost, '0', 8) > 0
            && bccomp($sourceUnit, '0', 8) > 0 && in_array($currency, ['YER', 'SAR', 'USD'], true)) {
            $amount = bcdiv(bcmul($sourceCost, $factor, 12), $sourceUnit, 12);

            return ['amount' => self::displayAmount($amount), 'currency' => $currency, 'label' => 'SalesSourceCost.source'];
        }

        $baseCost = $row['cost_price'] ?? null;
        $amount   = self::decimal($lineCost) ? $lineCost : (self::decimal($baseCost) ? bcmul($baseCost, $factor, 12) : null);
        if ($amount === null) {
            return null;
        }

        return ['amount' => self::displayAmount($amount), 'currency' => 'YER', 'label' => 'SalesSourceCost.accounting'];
    }

    private static function decimal(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A-?\d{1,24}(?:\.\d{1,12})?\z/D', $value) === 1;
    }

    public static function displayAmount(string $amount): string
    {
        $negative = str_starts_with($amount, '-');
        $absolute = ltrim($amount, '-');
        $scale    = bccomp($absolute, '0.0001', 12) < 0 ? 8 : 4;
        $rounded  = bcadd($absolute, $scale === 8 ? '0.000000005' : '0.00005', $scale);
        if (bccomp($absolute, '0', 12) > 0 && bccomp($rounded, '0', 8) === 0) {
            return ($negative ? '>−' : '<') . '0.00000001';
        }

        return ($negative && bccomp($rounded, '0', 8) !== 0 ? '−' : '') . ItemUnitMath::compact($rounded);
    }
}
