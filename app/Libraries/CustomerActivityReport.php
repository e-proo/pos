<?php

namespace App\Libraries;

use App\Models\Customer_receivable;

final class CustomerActivityReport
{
    public const AGING_FIELDS = ['balance', 'overdue', ...Customer_receivable::BUCKETS];

    private const COLUMNS = [
        'sales' => ['id', 'occurred_at', 'reference', 'payment_class', 'invoice_total', 'paid_at_sale', 'original_due', 'collected', 'remaining'],
        'collections' => ['id', 'occurred_at', 'reference', 'channel', 'reference_code', 'amount'],
        'returns' => ['id', 'occurred_at', 'reference', 'original_sale_id', 'original_reference', 'return_total', 'cash_refunded', 'debt_credit', 'refund_channel', 'refund_reference'],
    ];

    private const NUMERIC = ['invoice_total', 'paid_at_sale', 'original_due', 'collected', 'remaining', 'amount', 'return_total', 'cash_refunded', 'debt_credit'];

    public static function label(string $key): string
    {
        return lang('CustomerActivity.' . $key);
    }

    public static function aging(array $entry): array
    {
        $values = [];
        foreach (self::AGING_FIELDS as $field) {
            $values[$field] = $entry[$field === 'balance' ? 'outstanding' : $field] ?? '0.00';
        }
        return $values;
    }

    /** Shared field order for the screen, the export and the native PDF. */
    public static function columns(string $kind): array
    {
        return self::COLUMNS[$kind];
    }

    public static function isNumeric(string $field): bool
    {
        return in_array($field, self::NUMERIC, true);
    }

    public static function cell(string $field, array $entry): string
    {
        $value = $entry[$field] ?? '';
        if ($value !== '' && self::isNumeric($field)) return self::decimal((string) $value);
        if ($field === 'refund_channel') return $value === '' ? '—' : self::label($value);
        if ($field === 'channel' || $field === 'payment_class') return self::label($value === '' ? 'unknown' : $value);
        return (string) $value;
    }

    public static function rows(string $kind, string $customer, int $customerId, string $currency, array $filters, array $history): iterable
    {
        yield [[self::label('report'), self::label($kind), $customer, '#' . $customerId, $currency], []];
        if ($kind === 'aging') {
            yield [[self::label('as_of'), $filters['today']], []];
            foreach (self::aging($history['rows'][0] ?? []) as $key => $value) {
                yield [[lang('ReceivableAging.' . $key), self::decimal($value)], [1]];
            }
            return;
        }
        yield [[self::label('from'), $filters['from'], self::label('to'), $filters['to']], []];
        yield [[self::label('reference'), $filters['search'], self::label('report_filter'),
            self::label($kind === 'collections' ? $filters['channel'] : $filters['type'])], []];
        foreach ($history['summary'] as $key => $value) {
            $isMoney = $value !== null && !in_array($key, ['count', 'unknown_returns'], true);
            yield [[self::label($key), $isMoney ? self::decimal($value) : ($value ?? '')], $isMoney ? [1] : []];
        }
        yield [[self::label('basis'), self::label($kind . '_basis')], []];
        $columns = self::COLUMNS[$kind];
        yield [array_map(self::label(...), $columns), []];
        foreach ($history['rows'] as $entry) {
            $row = $numbers = [];
            foreach ($columns as $index => $field) {
                $value = $entry[$field] ?? '';
                if ($value !== '' && in_array($field, self::NUMERIC, true)) {
                    $numbers[] = $index;
                    $value = self::decimal($value);
                } elseif ($field === 'refund_channel') {
                    $value = $value === '' ? '—' : self::label($value);
                } elseif ($field === 'channel' || $field === 'payment_class') {
                    $value = self::label($value === '' ? 'unknown' : $value);
                }
                $row[] = $value;
            }
            yield [$row, $numbers];
        }
    }

    private static function decimal(string $value): string
    {
        // The workbook only uses numeric cells at cent precision. Keep any
        // actual sub-cent legacy figure exact as text instead of rounding it.
        return preg_match('/\A-?\d+(?:\.\d{0,2}0*)?\z/', $value) ? bcadd($value, '0', 2) : $value;
    }
}
