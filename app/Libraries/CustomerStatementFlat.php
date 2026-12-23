<?php

namespace App\Libraries;

/** Read-only projection of historical sale lines and actual receipt records. */
final class CustomerStatementFlat
{
    public const DEFAULT_COLUMNS = ['product', 'quantity', 'price', 'total', 'date', 'payment', 'paid', 'due', 'invoice'];
    public const FIELDS = ['product', 'quantity', 'price', 'discount', 'tax', 'total', 'date', 'payment', 'paid', 'due', 'invoice'];
    public const NUMERIC = ['quantity', 'price', 'tax', 'total', 'paid', 'due'];
    public const PAGE_SIZE = 25;

    public static function label(string $key): string
    {
        $tag = 'CustomerStatementFlat.' . $key;
        $label = lang($tag);
        return $label === $tag ? lang($tag, [], 'en') : $label;
    }

    public static function columns(string $selection = '', bool $print = false): array
    {
        $keys = $selection === '' ? self::DEFAULT_COLUMNS : array_intersect(self::FIELDS, explode(',', $selection));
        // An itemized report must identify its item; invoice IDs are screen/export-only.
        $keys = array_intersect(self::FIELDS, array_unique(['product', ...$keys]));
        if ($print) {
            $keys = array_diff($keys, ['invoice']);
        }
        return array_combine($keys, array_map(self::label(...), $keys));
    }

    private static function rounded(string $value, int $scale): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';
        return bccomp($value, '0', 10) < 0 ? bcsub($value, $half, $scale) : bcadd($value, $half, $scale);
    }

    /** Cumulative rounding assigns residual minor units deterministically, never duplicates money. */
    public static function allocate(string $amount, array $weights, int $scale): array
    {
        if (!$weights) return [];
        $amount = self::rounded($amount, $scale);
        $sum = '0';
        foreach ($weights as $weight) $sum = bcadd($sum, $weight, 10);
        if (bccomp($sum, '0', 10) === 0) {
            $weights = array_fill(0, count($weights), '1');
            $sum = (string) count($weights);
        }
        $result = [];
        $prefix = $prior = '0';
        foreach ($weights as $i => $weight) {
            $prefix = bcadd($prefix, $weight, 10);
            $target = $i === count($weights) - 1 ? $amount
                : self::rounded(bcdiv(bcmul($amount, $prefix, 16), $sum, 12), $scale);
            $result[] = bcsub($target, $prior, $scale);
            $prior = $target;
        }
        return $result;
    }

    private static function payment(array $doc): string
    {
        if ($doc['kind'] === 'returns') {
            $parts = [self::label('return')];
            if (isset($doc['debt_credit']) && bccomp($doc['debt_credit'], '0', 2) > 0) $parts[] = lang('CustomerActivity.debt_credit');
            if (isset($doc['cash_refunded']) && bccomp($doc['cash_refunded'], '0', 2) > 0
                && in_array($doc['refund_channel'] ?? '', ['cash', 'bank'], true)) {
                $parts[] = self::label($doc['refund_channel']);
            }
            return implode(' · ', $parts);
        }
        if ($doc['payment_class'] !== 'paid') return self::label($doc['payment_class']);
        $map = [];
        foreach (['en', 'ar-EG', 'ar-LB', current_language_code()] as $locale) {
            foreach (['cash'=>'cash', 'check'=>'check', 'bank_transfer'=>'bank', 'wallet'=>'bank', 'credit'=>'bank', 'debit'=>'bank', 'due'=>'due'] as $type => $channel) {
                $map[lang('Sales.' . $type, [], $locale)] = $channel;
            }
        }
        foreach (SaleTenderPolicy::bankTypes() as $type) $map[$type] = 'bank';
        $channels = [];
        foreach ($doc['tenders'] ?? [] as $tender) {
            $channel = $map[explode(':', $tender, 2)[0]] ?? 'paid_full';
            if ($channel !== 'due') $channels[$channel] = self::label($channel);
        }
        return $channels ? implode(' / ', $channels) : self::label('paid_full');
    }

    public static function matrix(array $documents, array $receipts, array $period, array $columns, string $search = '', string $sort = 'date', string $direction = 'asc'): array
    {
        $scale = max(2, (int) totals_decimals());
        $rows = [];
        $purchases = $paid = $refund = '0';
        $unknownReturns = false;
        foreach ($documents as $doc) {
            $return = $doc['kind'] === 'returns';
            $weights = [];
            $raw = [];
            foreach ($doc['lines'] as $line) {
                $gross = bcadd($line['subtotal'], $line['added_tax'] ?? '0', 10);
                $raw[] = $gross;
                $weights[] = $return && bccomp($gross, '0', 10) < 0 ? bcsub('0', $gross, 10) : $gross;
            }
            // Linked returns have a recorded settlement total. Legacy returns retain
            // actual signed line values but no invented cash/debt settlement.
            $total = $return ? ($doc['return_total'] === null ? null : bcsub('0', $doc['return_total'], $scale)) : $doc['invoice_total'];
            $originalPaid = $return ? ($doc['cash_refunded'] === null ? null : bcsub('0', $doc['cash_refunded'], $scale)) : $doc['paid_at_sale'];
            $originalDue = $return ? ($doc['debt_credit'] === null ? null : bcsub('0', $doc['debt_credit'], $scale)) : $doc['original_due'];
            $totals = $total !== null ? self::allocate($total, $weights, $scale) : array_map(static fn ($v) => self::rounded(bccomp($v, '0', 10) > 0 ? bcsub('0', $v, 10) : $v, $scale), $raw);
            $allocatedPaid = $originalPaid === null ? [] : self::allocate($originalPaid, $weights, $scale);
            $allocatedDue = $originalDue === null ? [] : self::allocate($originalDue, $weights, $scale);
            // For a reconciled document, row paid + row debt must equal row total.
            if ($total !== null && $originalPaid !== null && $originalDue !== null
                && bccomp(self::rounded($total, $scale), bcadd(self::rounded($originalPaid, $scale), self::rounded($originalDue, $scale), $scale), $scale) === 0) {
                $lineWeights = $return ? array_map(static fn ($v) => ltrim($v, '-'), $totals) : $totals;
                $allocatedPaid = self::allocate($originalPaid, $lineWeights, $scale);
                $allocatedDue = array_map(static fn ($t, $p) => bcsub($t, $p, $scale), $totals, $allocatedPaid);
            }
            if (!$return) {
                $purchases = bcadd($purchases, self::rounded($total ?? '0', $scale), $scale);
                $paid = bcadd($paid, self::rounded($originalPaid ?? '0', $scale), $scale);
            } elseif ($originalPaid === null) {
                $unknownReturns = true;
            } else {
                $refund = bcsub($refund, $originalPaid, $scale);
            }
            $payment = self::payment($doc);
            foreach ($doc['lines'] as $i => $line) {
                $row = [
                    'product' => $line['product'], 'quantity' => $line['quantity'], 'price' => $line['price'],
                    'discount' => $line['discount'], 'tax' => $line['tax'] ?? '0', 'total' => $totals[$i],
                    'date' => $doc['occurred_at'], 'payment' => $payment,
                    'paid' => $allocatedPaid[$i] ?? null, 'due' => $allocatedDue[$i] ?? null,
                    'invoice' => $doc['reference'] ?: 'POS ' . $doc['id'], '_sale_id' => (int) $doc['id'],
                ];
                if ($search === '' || mb_stripos(implode(' ', $row), $search) !== false) $rows[] = $row;
            }
        }
        if (!in_array($sort, self::FIELDS, true)) $sort = 'date';
        usort($rows, static function ($a, $b) use ($sort, $direction) {
            $cmp = in_array($sort, self::NUMERIC, true) && $a[$sort] !== null && $b[$sort] !== null
                ? bccomp($a[$sort], $b[$sort], 8) : strnatcasecmp((string) $a[$sort], (string) $b[$sort]);
            return $direction === 'desc' ? -$cmp : $cmp;
        });
        $collections = [];
        foreach ($receipts as $receipt) {
            $collections[] = [$receipt['occurred_at'], '#' . $receipt['id'] . (!empty($receipt['correction_scope']) ? ' · ' . lang('CollectionCorrections.' . (bccomp($receipt['amount'],'0',2)<0 ? ($receipt['correction_scope']==='refund'?'returned':'reversal') : 'replacement')) : ''), match ($receipt['channel']) { 'cash' => self::label('cash'), 'bank' => self::label('bank'), default => lang('CustomerActivity.unknown') }, $receipt['amount']];
        }
        usort($collections, static fn ($a, $b) => $a[0] <=> $b[0] ?: strnatcmp($a[1], $b[1]));
        $summary = [
            [lang('AccountPayment.period_start'), $period['opening']],
            [self::label('purchase_total'), $purchases],
            [self::label('paid'), $paid],
            [lang('AccountPayment.debts'), $period['totals']['invoice']],
        ];
        if (bccomp($period['totals']['opening_entry'], '0', 2) !== 0) $summary[] = [lang('AccountPayment.opening_entries'), $period['totals']['opening_entry']];
        $summary[] = [lang('Receivables.collected'), $period['totals']['collection']];
        $summary[] = [lang('Receivables.credited'), $period['totals']['return']];
        $summary[] = [self::label('refund'), $unknownReturns ? null : $refund];
        $summary[] = [CustomerStatementExport::label('closing'), $period['closing']];
        return ['columns' => $columns, 'rows' => $rows, 'collections' => $collections,
            'collectionColumns' => [self::label('date'), self::label('receipt'), self::label('channel'), self::label('collected_amount')],
            'summary' => $summary];
    }
}
