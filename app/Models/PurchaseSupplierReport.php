<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;
use DateTimeImmutable;
use DomainException;
use OverflowException;

final class PurchaseSupplierReport extends Model
{
    public const PERMISSION = 'purchase_supplier_reports';
    private const SCALE = 4;
    private const ROW_LIMIT = 20000;

    /**
     * A read-only projection of official supplier documents. A reversal is an
     * event on its own date; it must not erase a payment from a prior period.
     */
    public function statement(string $from, string $through, ?int $supplierId, string $currency, bool $includeCash): array
    {
        $cutoff = new DateTimeImmutable($through);
        $afterCutoff = $cutoff->modify('+1 day')->format('Y-m-d');
        $conditions = ['i.status IN (\'posted\',\'void\')', 'i.invoice_date <= ?', 't.recorded_at < ?'];
        $params = [$through, $afterCutoff];
        if ($supplierId !== null) {
            $conditions[] = 'i.supplier_id = ?';
            $params[] = $supplierId;
        }
        if ($currency !== '') {
            $conditions[] = 'i.currency_code = ?';
            $params[] = $currency;
        }
        // Only trusted application identifiers are interpolated; all filters are bound.
        $invoices = $this->db->prefixTable('purchase_currency_invoices');
        $payments = $this->db->prefixTable('purchase_supplier_payments');
        $suppliers = $this->db->prefixTable('suppliers');
        $terms = $this->db->prefixTable('purchase_supplier_terms');
        $where = implode(' AND ', $conditions);
        $shiftSelect = 'NULL AS shift_id';
        $shiftJoin = '';
        if ($includeCash && $this->db->tableExists('pos_cash_movements')) {
            $movements = $this->db->prefixTable('pos_cash_movements');
            $shiftSelect = 'm.shift_id';
            $shiftJoin = "LEFT JOIN $movements m ON m.source_id=p.payment_id AND m.channel='cash'
                          AND m.kind=CASE WHEN p.reversal_of_id IS NULL THEN 'supplier' ELSE 'supplier_reversal' END";
        }
        $rows = $this->db->query(
            "SELECT i.invoice_id, i.supplier_id, i.currency_code, i.invoice_date, i.invoice_total,
                    i.historical_yer_total, i.invoice_reference, i.yer_per_unit,
                    i.status, i.voided_at, t.due_date, t.recorded_at AS terms_recorded_at, s.company_name,
                    p.payment_id, p.payment_date, p.invoice_amount, p.historical_yer_amount,
                    p.actual_yer_amount, p.payment_currency, p.payment_amount, p.payment_method,
                    p.cash_up_id, p.reference, p.reversal_of_id, $shiftSelect
             FROM $invoices i
             INNER JOIN $terms t ON t.invoice_id=i.invoice_id
             LEFT JOIN $suppliers s ON s.person_id=i.supplier_id
             LEFT JOIN $payments p ON p.invoice_id=i.invoice_id AND p.payment_date < ?
             $shiftJoin
             WHERE $where
             ORDER BY i.supplier_id, i.invoice_id, p.payment_date, p.payment_id
             LIMIT " . (self::ROW_LIMIT + 1),
            array_merge([$afterCutoff], $params)
        )->getResultArray();
        if (count($rows) > self::ROW_LIMIT) {
            throw new OverflowException('supplier_report_limit');
        }

        $documents = $activity = $totals = $aging = $cash = $eligibility = [];
        foreach ($rows as $row) {
            $id = (int) $row['invoice_id'];
            $code = $row['currency_code'];
            $key = $row['supplier_id'] . ':' . $code;
            if (!isset($totals[$key])) {
                $totals[$key] = [
                    'supplier_id' => (int) $row['supplier_id'], 'supplier' => $row['company_name'] ?? '#' . $row['supplier_id'],
                    'currency' => $code, 'opening' => '0.0000', 'opening_yer' => '0.0000',
                    'closing' => '0.0000', 'closing_yer' => '0.0000',
                    'movement' => '0.0000', 'movement_yer' => '0.0000',
                    'realized' => '0.0000', 'payments_yer' => '0.0000',
                ];
            }
            if (!isset($documents[$id])) {
                $documents[$id] = [
                    'key' => $key, 'invoice_date' => $row['invoice_date'], 'due_date' => $row['due_date'],
                    'recognized_date' => max($row['invoice_date'], substr($row['terms_recorded_at'], 0, 10)),
                    'supplier' => $totals[$key]['supplier'], 'currency' => $code, 'invoice_id' => $id,
                    'reference' => $row['invoice_reference'], 'rate' => $row['yer_per_unit'],
                    'open' => '0.0000', 'open_yer' => '0.0000',
                ];
                $event = self::event($documents[$id], 'invoice', $documents[$id]['recognized_date'], $row['invoice_total'], $row['historical_yer_total']);
                self::apply($totals[$key], $documents[$id], $activity, $event, $from);
                if ($row['status'] === 'void' && $row['voided_at'] !== null) {
                    $voidDay = substr($row['voided_at'], 0, 10);
                    if ($voidDay <= $through) {
                        $voidDay = max($voidDay, $documents[$id]['recognized_date']);
                        $event = self::event($documents[$id], 'void', $voidDay, self::neg($row['invoice_total']), self::neg($row['historical_yer_total']));
                        self::apply($totals[$key], $documents[$id], $activity, $event, $from);
                    }
                }
            }
            if ($row['payment_id'] === null) {
                continue;
            }
            $reverse = $row['reversal_of_id'] !== null;
            $event = self::event(
                $documents[$id], $reverse ? 'refund' : 'payment', $row['payment_date'],
                $reverse ? $row['invoice_amount'] : self::neg($row['invoice_amount']),
                $reverse ? $row['historical_yer_amount'] : self::neg($row['historical_yer_amount'])
            );
            $event['payment_id'] = (int) $row['payment_id'];
            $event['reversal_of_id'] = $reverse ? (int) $row['reversal_of_id'] : null;
            $event['payment_reference'] = $row['reference'];
            $event['payment_currency'] = $row['payment_currency'];
            $event['payment_amount'] = $reverse ? self::neg($row['payment_amount']) : $row['payment_amount'];
            $event['actual_yer'] = $reverse ? self::neg($row['actual_yer_amount']) : $row['actual_yer_amount'];
            // Positive realized amount means a loss: actual paid exceeded historical liability removed.
            $event['realized'] = self::add($event['actual_yer'], $event['historical_yer']);
            self::apply($totals[$key], $documents[$id], $activity, $event, $from);
            if ($includeCash && $event['date'] >= $from && $row['payment_method'] === 'cash') {
                if ($row['payment_currency'] === 'YER' && ($row['cash_up_id'] !== null || $row['shift_id'] !== null)) {
                    $drawer = $row['shift_id'] !== null ? 'SHIFT-' . $row['shift_id'] : (int) $row['cash_up_id'];
                    $cash[$drawer] ??= ['cashup_id' => $drawer, 'out' => '0.0000', 'returned' => '0.0000', 'net' => '0.0000', 'count' => 0];
                    $cash[$drawer]['net'] = self::add($cash[$drawer]['net'], $event['actual_yer']);
                    $field = $reverse ? 'returned' : 'out';
                    $cash[$drawer][$field] = self::add($cash[$drawer][$field], $row['actual_yer_amount']);
                    $cash[$drawer]['count']++;
                } else {
                    // Foreign-currency cash (or an unlinked legacy anomaly) is not a YER drawer movement.
                    $cashKey = $row['payment_currency'];
                    $eligibility[$cashKey] = self::add($eligibility[$cashKey] ?? '0.0000', $event['payment_amount']);
                }
            }
        }
        usort($activity, static fn (array $a, array $b): int => [$a['date'], $a['invoice_id'], ($a['kind'] === 'void' ? PHP_INT_MAX : ($a['payment_id'] ?? 0))]
            <=> [$b['date'], $b['invoice_id'], ($b['kind'] === 'void' ? PHP_INT_MAX : ($b['payment_id'] ?? 0))]);

        $quotes = $buckets = [];
        $now = new DateTimeImmutable();
        $asOf = new DateTimeImmutable($through . ' 23:59:59');
        foreach ($documents as $document) {
            if (bccomp($document['open'], '0', self::SCALE) === 0) {
                continue;
            }
            $code = $document['currency'];
            $days = $document['due_date'] === null ? null : (int) (new DateTimeImmutable($document['due_date']))->diff($cutoff)->format('%r%a');
            $bucket = match (true) {
                $days === null => 'undated',
                $days <= 0 => 'current',
                $days <= 30 => 'day_1_30',
                $days <= 60 => 'day_31_60',
                $days <= 90 => 'day_61_90',
                default => 'day_91',
            };
            if (!array_key_exists($code, $quotes)) {
                try {
                    $quotes[$code] = model(PurchaseFxRate::class, false, $this->db)->snapshot($code, min($asOf, $now), $now);
                } catch (DomainException) {
                    $quotes[$code] = null;
                }
            }
            $quote = $quotes[$code];
            $estimate = $quote === null ? null : self::round4(bcmul($document['open'], $quote['yer_per_unit'], 12));
            $aging[] = $document + [
                'bucket' => $bucket, 'days_overdue' => $days === null ? null : max(0, $days),
                'estimate_yer' => $estimate,
                'unrealized' => $estimate === null ? null : self::add($estimate, self::neg($document['open_yer'])),
                'estimate_rate' => $quote['yer_per_unit'] ?? null,
                'estimate_rate_id' => $quote['rate_id'] ?? null,
            ];
            $key = $document['key'];
            $buckets[$key][$bucket] = self::add($buckets[$key][$bucket] ?? '0.0000', $document['open']);
        }
        ksort($cash, SORT_NUMERIC);

        $agingTotals = [];
        foreach ($buckets as $key => $amounts) {
            $agingTotals[] = [
                'supplier_id' => $totals[$key]['supplier_id'], 'supplier' => $totals[$key]['supplier'],
                'currency' => $totals[$key]['currency'], 'closing' => $totals[$key]['closing'],
            ] + $amounts + array_fill_keys(['undated', 'current', 'day_1_30', 'day_31_60', 'day_61_90', 'day_91'], '0.0000');
        }

        return ['totals' => array_values($totals), 'activity' => $activity, 'aging' => $aging,
            'aging_totals' => $agingTotals, 'cash' => array_values($cash), 'cash_excluded' => $eligibility];
    }

    private static function event(array $document, string $kind, string $date, string $amount, string $yer): array
    {
        return [
            'supplier' => $document['supplier'], 'invoice_id' => $document['invoice_id'],
            'reference' => $document['reference'], 'currency' => $document['currency'],
            'invoice_date' => $document['invoice_date'],
            'kind' => $kind, 'date' => $date, 'amount' => $amount, 'historical_yer' => $yer,
            'actual_yer' => null, 'realized' => null,
        ];
    }

    private static function apply(array &$total, array &$document, array &$activity, array $event, string $from): void
    {
        $document['open'] = self::add($document['open'], $event['amount']);
        $document['open_yer'] = self::add($document['open_yer'], $event['historical_yer']);
        $total['closing'] = self::add($total['closing'], $event['amount']);
        $total['closing_yer'] = self::add($total['closing_yer'], $event['historical_yer']);
        if ($event['date'] < $from) {
            $total['opening'] = self::add($total['opening'], $event['amount']);
            $total['opening_yer'] = self::add($total['opening_yer'], $event['historical_yer']);
            return;
        }
        $total['movement'] = self::add($total['movement'], $event['amount']);
        $total['movement_yer'] = self::add($total['movement_yer'], $event['historical_yer']);
        if ($event['realized'] !== null) {
            $total['realized'] = self::add($total['realized'], $event['realized']);
            $total['payments_yer'] = self::add($total['payments_yer'], $event['actual_yer']);
        }
        $activity[] = $event;
    }

    private static function add(string $a, string $b): string
    {
        return bcadd($a, $b, self::SCALE);
    }

    private static function neg(string $amount): string
    {
        return bcsub('0', $amount, self::SCALE);
    }

    private static function round4(string $amount): string
    {
        return bcadd($amount, str_starts_with($amount, '-') ? '-0.00005' : '0.00005', self::SCALE);
    }
}
