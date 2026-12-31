<?php

declare(strict_types=1);

namespace App\Libraries;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class PurchaseInvoiceInput
{
    private const MONEY_SCALE = 4;
    // 3 quantity + 8 unit price + 4 percent decimals + 2 for percent division.
    private const CALC_SCALE = 17;

    public static function date(string $value, DateTimeZone $zone, DateTimeImmutable $now): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
        if ($date === false || $date->format('Y-m-d') !== $value || $date > $now || $value < '2000-01-01') {
            throw new DomainException('invalid_date');
        }

        return $date;
    }

    /** Latest quote on that shop date, without using quotes beyond the current instant. */
    public static function quoteTime(DateTimeImmutable $invoiceDate, DateTimeImmutable $now): DateTimeImmutable
    {
        $close = $invoiceDate->setTime(23, 59, 59);

        return $close < $now ? $close : $now;
    }

    public static function reference(string $value): string
    {
        $value = trim($value);
        if (preg_match('/\A[^\p{C}]{1,80}\z/u', $value) !== 1) {
            throw new DomainException('invalid');
        }

        return $value;
    }

    public static function amount(mixed $value, int $scale = self::MONEY_SCALE, int $whole = 15): string
    {
        if (!is_string($value)) {
            throw new DomainException('invalid');
        }
        $value = strtr(trim($value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٫' => '.',
        ]);
        if (preg_match('/\A[0-9]{1,' . $whole . '}(?:\.[0-9]{1,' . $scale . '})?\z/', $value) !== 1) {
            throw new DomainException('invalid');
        }

        return bcadd($value, '0', $scale);
    }

    public static function cartFields(mixed $prices, mixed $discounts, mixed $types, mixed $charges): array
    {
        if (!is_array($prices) || !is_array($discounts) || !is_array($types) || !is_array($charges) || $prices === [] || count($prices) > 250
            || array_keys($prices) !== array_keys($discounts) || array_keys($prices) !== array_keys($types)
            || array_keys($prices) !== array_keys($charges)) {
            throw new DomainException('invalid');
        }
        $normalized = [];
        foreach ($prices as $line => $price) {
            if (!is_int($line) || $line < 0 || !in_array($types[$line], ['fixed', 'rate'], true)) {
                throw new DomainException('invalid');
            }
            $normalized[$line] = [
                'price' => self::amount($price, 8),
                'discount' => self::amount($discounts[$line]),
                'type' => $types[$line],
                'charges' => self::amount($charges[$line]),
            ];
        }
        ksort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    /**
     * The posted cart remains the authority for stock quantities. Invoice entries are canonical original-currency strings.
     */
    public static function buildLine(string $baseQuantity, mixed $unitPrice, mixed $discount, mixed $discountType, mixed $charges, array $quote, ?string $enteredQuantity = null, ?string $factor = null): array
    {
        $quantity = self::amount($baseQuantity, 3, 12);
        $price    = self::amount($unitPrice, 8);
        $off      = self::amount($discount);
        $expenses = self::amount($charges);
        if (bccomp($quantity, '0', 3) <= 0 || !in_array($discountType, ['fixed', 'rate'], true)
                                           || ($discountType === 'rate' && bccomp($off, '100', 4) > 0)) {
            throw new DomainException('invalid');
        }
        $measure = [];
        if ($enteredQuantity !== null && $factor !== null) {
            $enteredQuantity = self::amount($enteredQuantity, 3, 12);
            $factor          = self::amount($factor, 3, 12);
            if (bccomp($factor, '0', 3) <= 0 || bccomp(bcmul($enteredQuantity, $factor, 6), $quantity, 6) !== 0) {
                throw new DomainException('invalid');
            }
            $measure = ['original_measure_price' => $price, 'original_measure_quantity' => $enteredQuantity, 'original_measure_factor' => $factor];
            $gross   = bcmul($enteredQuantity, $price, self::CALC_SCALE);
            $price   = bcdiv($price, $factor, 8);
        } else {
            $gross = bcmul($quantity, $price, self::CALC_SCALE);
        }
        $deduction = $discountType === 'rate'
            ? bcdiv(bcmul($gross, $off, self::CALC_SCALE + 2), '100', self::CALC_SCALE)
            : $off;
        if (bccomp($deduction, $gross, self::CALC_SCALE) > 0) {
            throw new DomainException('invalid');
        }

        $rawTotal = bcadd(bcsub($gross, $deduction, self::CALC_SCALE), $expenses, self::CALC_SCALE);
        $originalTotal = self::amount(bcadd($rawTotal, '0.00005', self::MONEY_SCALE));
        $currency = $quote['currency_code'];
        $fx = $quote['yer_per_unit'];
        $yerTotal = PurchaseFx::toYer($originalTotal, $currency, $fx);
        $yerUnit = bcdiv(bcmul($originalTotal, $fx, 12), $quantity, 8);

        return [
            'base_quantity' => $quantity,
            'original_unit_price' => $price,
            'discount_type' => $discountType,
            'discount_value' => $off,
            'allocated_charges' => $expenses,
            'original_line_total' => $originalTotal,
            'historical_yer_total' => $yerTotal,
            'historical_yer_unit_cost' => PurchaseFx::toYer($yerUnit, 'YER', '1'),
        ] + $measure;
    }
}
