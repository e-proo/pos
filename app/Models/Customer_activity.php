<?php

namespace App\Models;

use CodeIgniter\Model;

class Customer_activity extends Model
{
    protected $table = 'sales';
    public const PAGE_SIZE = 25;

    public function history(int $customerId, string $kind, string $from, string $to, string $search, int $page, string $type = 'all', string $channel = 'all', ?int $exportLimit = null): array
    {
        if ($kind === 'collections') {
            $builder = $this->db->table('customer_collection_receipts AS c')
                ->select("c.receipt_id AS id, c.received_at AS occurred_at, COALESCE(c.account_amount, c.amount) AS amount, c.account_amount, COALESCE(NULLIF(s.invoice_number, ''), o.source_ref, CONCAT('POS ', s.sale_id)) AS reference, c.channel, c.reference_code, c.correction_scope", false)
                ->join('customer_receivables AS r', 'r.sale_id = c.sale_id', 'left')
                ->join('customer_opening_balances AS o', 'o.opening_id = c.opening_id', 'left')
                ->join('sales AS s', 's.sale_id = c.sale_id', 'left')
                ->where('c.parent_receipt_id', null)
                ->groupStart()->where('r.customer_id', $customerId)->orWhere('o.customer_id', $customerId)->groupEnd();
            $date = 'c.received_at';
            $id = 'c.receipt_id';
            $refs = ['s.invoice_number', 'o.source_ref', 'c.reference_code'];
            if ($channel !== 'all') {
                $builder->where('c.channel', $channel);
            }
        } else {
            $legacy = array_unique([lang('Sales.due'), lang('Sales.due', [], 'en'), lang('Sales.due', [], 'ar-EG')]);
            $dueTypes = implode(', ', $this->db->escape($legacy));
            $payments = $this->db->table('sales_payments AS p')
                ->select("p.sale_id, SUM(CASE WHEN p.payment_type NOT IN ($dueTypes) THEN p.payment_amount - p.cash_refund ELSE 0 END) AS paid, SUM(CASE WHEN p.payment_type IN ($dueTypes) THEN p.payment_amount ELSE 0 END) AS legacy_due", false)
                ->join('customer_collection_receipts AS cr', 'cr.payment_id = p.payment_id', 'left')
                ->where('cr.receipt_id', null)->where('p.cash_adjustment', 0)->groupBy('p.sale_id')->getCompiledSelect();
            // Compile independent subqueries before starting the outer builder:
            // resetting a builder can also clear connection-level table aliases.
            $credits = $kind === 'returns'
                ? $this->db->table('customer_return_credits')->select('return_sale_id, SUM(amount) AS credit', false)->groupBy('return_sale_id')->getCompiledSelect()
                : null;
            $invoiceTotals = $kind === 'sales' ? $this->invoiceTotals($customerId) : null;
            $builder = $this->db->table('sales AS s')
                ->select('s.sale_id AS id, s.sale_time AS occurred_at, s.invoice_number AS reference, r.original_due AS amount')
                ->join('customer_receivables AS r', 'r.sale_id = s.sale_id', 'left')
                ->where('s.customer_id', $customerId)->where('s.sale_status', COMPLETED);
            $builder->join("($payments) pay", 'pay.sale_id = s.sale_id', 'left', false);
            if ($kind === 'returns') {
                // Legacy report field cash_refunded represents the total actual refund;
                // the stored refund_channel distinguishes cash from bank.
                $builder->select('CASE WHEN lr.return_sale_id IS NULL THEN NULL ELSE COALESCE(k.credit, 0) END AS debt_credit', false)
                    ->join("($credits) k", 'k.return_sale_id = s.sale_id', 'left', false)
                    ->join('pos_linked_returns AS lr', 'lr.return_sale_id = s.sale_id', 'left')
                    ->join('sales AS original', 'original.sale_id = lr.original_sale_id', 'left')
                    ->select('lr.original_sale_id, original.invoice_number AS original_reference, lr.amount AS return_total, lr.amount - COALESCE(k.credit, 0) AS cash_refunded, lr.refund_channel, lr.refund_reference', false)
                    ->where('s.sale_type', SALE_TYPE_RETURN);
            } else {
                $due = 'COALESCE(r.original_due, pay.legacy_due, 0)';
                $paid = 'COALESCE(pay.paid, 0)';
                $builder->join("($invoiceTotals) inv", 'inv.sale_id = s.sale_id', 'left', false)
                    ->select("$due AS original_due, $paid AS paid_at_sale, inv.invoice_total AS invoice_total", false)
                    ->select("CASE WHEN $due = 0 THEN 'paid' WHEN $paid > 0 THEN 'mixed' ELSE 'credit' END AS payment_class", false)
                    ->whereIn('s.sale_type', [SALE_TYPE_POS, SALE_TYPE_INVOICE]);
                if ($type === 'paid') $builder->where("$due = 0", null, false);
                if ($type === 'credit') $builder->where("$due > 0", null, false)->where("$paid = 0", null, false);
                if ($type === 'mixed') $builder->where("$due > 0", null, false)->where("$paid > 0", null, false);
            }
            $date = 's.sale_time';
            $id = 's.sale_id';
            $refs = ['s.invoice_number'];
        }
        if ($from !== '') $builder->where($date . ' >=', $from . ' 00:00:00');
        if ($to !== '') $builder->where($date . ' <=', $to . ' 23:59:59');
        if ($search !== '') {
            $builder->groupStart();
            foreach ($refs as $ref) $builder->orLike($ref, $search);
            if (ctype_digit($search)) {
                $builder->orWhere($id, $search);
            }
            if ($kind === 'collections') {
                $parts = $this->db->table('customer_collection_receipts a')
                    ->select('a.parent_receipt_id')->where('a.parent_receipt_id IS NOT NULL', null, false)
                    ->join('sales sa', 'sa.sale_id = a.sale_id', 'left')
                    ->join('customer_opening_balances ob', 'ob.opening_id = a.opening_id', 'left')
                    ->groupStart()->like('sa.invoice_number', $search)->orLike('ob.source_ref', $search);
                if (preg_match('/^POS ([0-9]+)$/iD', $search, $match)) {
                    $parts->orWhere('a.sale_id', $match[1]);
                }
                $builder->orWhereIn('c.receipt_id', $parts->groupEnd());
            }
            if ($kind === 'collections' && preg_match('/^POS ([0-9]+)$/iD', $search, $match)) {
                $builder->orWhere('s.sale_id', $match[1]);
            }
            $builder->groupEnd();
        }
        // The same filtered builder supplies both the summary and paginated rows.
        $summarySql = $builder->getCompiledSelect(false);
        $sum = match ($kind) {
            'sales' => 'SUM(paid_at_sale) AS paid_at_sale, SUM(original_due) AS original_due, SUM(invoice_total) AS invoice_total',
            'returns' => 'SUM(return_total) AS return_total, SUM(cash_refunded) AS cash_refunded, SUM(debt_credit) AS debt_credit, COUNT(*) - COUNT(return_total) AS unknown_returns',
            default => "SUM(amount) AS amount, SUM(CASE WHEN channel = 'cash' THEN amount ELSE 0 END) AS cash_total,
                        SUM(CASE WHEN channel = 'bank' THEN amount ELSE 0 END) AS bank_total",
        };
        $summary = $this->db->query("SELECT COUNT(*) AS count, $sum FROM ($summarySql) activity")->getRowArray();
        if ($exportLimit !== null && (int) $summary['count'] > $exportLimit) {
            return ['rows' => [], 'more' => false, 'summary' => $summary, 'over_limit' => true];
        }
        $limit = $exportLimit ?? self::PAGE_SIZE;
        $rows = $builder->orderBy($date, 'DESC')->orderBy($id, 'DESC')
            ->limit($limit + 1, $exportLimit === null ? ($page - 1) * self::PAGE_SIZE : 0)->get()->getResultArray();
        $more = count($rows) > $limit;
        if ($exportLimit !== null && $more) {
            return ['rows' => [], 'more' => false, 'summary' => $summary, 'over_limit' => true];
        }
        if ($more) {
            array_pop($rows);
        }
        if ($kind === 'collections') {
            foreach ($rows as &$row) {
                if (isset($row['account_amount'])) {
                    $row['reference'] = lang('AccountPayment.account');
                }
                if (!empty($row['correction_scope'])) {
                    $tag = bccomp($row['amount'], '0', 2) < 0
                        ? ($row['correction_scope'] === 'refund' ? 'returned' : 'reversal') : 'replacement';
                    $row['reference'] = lang('CollectionCorrections.' . $tag) . ' · ' . $row['reference'];
                }
                unset($row['account_amount']);
            }
            unset($row);
        }
        if ($kind === 'sales') {
            $balances = model(Customer_receivable::class)->balancesForSales(array_column($rows, 'id'));
            foreach ($rows as &$row) {
                $balance = $balances[$row['id']] ?? null;
                $row['collected'] = $balance['collected'] ?? null;
                $row['remaining'] = $balance['remaining'] ?? null;
            }
            unset($row);
        }
        return ['rows' => $rows, 'more' => $more, 'summary' => $summary];
    }

    /** Item detail is informational. It never creates ledger movements. */
    public function purchases(int $customerId, string $from, string $to, int $limit): ?array
    {
        $documents = [];
        foreach (['sales', 'returns'] as $kind) {
            $history = $this->history($customerId, $kind, $from, $to, '', 1, 'all', 'all', $limit);
            if (!empty($history['over_limit']) || count($documents) + count($history['rows']) > $limit) {
                return null;
            }
            foreach ($history['rows'] as $row) {
                $documents[$row['id']] = $row + ['kind' => $kind, 'lines' => [], 'tax' => '0.0000', 'adjustment' => '0.00'];
            }
        }
        if (!$documents) {
            return [];
        }
        $ids = array_keys($documents);
        $subtotal = $this->lineSubtotal((int) totals_decimals());
        $lines = $this->db->table('sales_items l')
            ->select("l.sale_id, l.line, l.item_id, CASE WHEN l.unit_label IS NULL THEN i.name ELSE CONCAT(i.name, ' · ', l.unit_label) END AS product, l.quantity_purchased AS quantity,
                      l.item_unit_price AS price, l.discount, l.discount_type, $subtotal AS subtotal", false)
            ->join('items i', 'i.item_id = l.item_id', 'left')
            ->whereIn('l.sale_id', $ids)->orderBy('l.sale_id')->orderBy('l.line')
            ->limit($limit + 1)->get()->getResultArray();
        if (count($lines) > $limit) {
            return null;
        }
        // Stored line taxes, not today's tax rates. Group before joining to avoid
        // multiplying lines when several taxes apply to the same item.
        $lineTaxes = [];
        foreach ($this->db->table('sales_items_taxes')->select('sale_id, line, SUM(item_tax_amount) AS tax, SUM(CASE WHEN tax_type = 1 THEN item_tax_amount ELSE 0 END) AS added', false)
            ->whereIn('sale_id', $ids)->groupBy(['sale_id', 'line'])->get()->getResultArray() as $tax) {
            $lineTaxes[$tax['sale_id']][$tax['line']] = $tax;
        }
        $tenders = $this->db->table('sales_payments p')->select('p.sale_id, p.payment_type')
            ->join('customer_collection_receipts cr', 'cr.payment_id = p.payment_id', 'left')
            ->where('cr.receipt_id', null)->where('p.cash_adjustment', 0)
            ->whereIn('p.sale_id', $ids)->where('p.payment_amount != p.cash_refund', null, false)
            ->groupBy(['p.sale_id', 'p.payment_type'])->get()->getResultArray();
        foreach ($tenders as $tender) {
            $documents[$tender['sale_id']]['tenders'][] = $tender['payment_type'];
        }
        foreach ($lines as $line) {
            $tax = $lineTaxes[$line['sale_id']][$line['line']] ?? [];
            $line['tax'] = $tax['tax'] ?? '0';
            $line['added_tax'] = $tax['added'] ?? '0';
            $line['product'] = $line['product'] ?: '#' . $line['item_id'];
            $line['discount'] .= (int) $line['discount_type'] === PERCENT ? '%' : '';
            if (str_contains($line['quantity'], '.')) {
                $line['quantity'] = rtrim(rtrim($line['quantity'], '0'), '.') ?: '0';
            }
            $line['subtotal'] = preg_replace('/(\.\d{2}\d*?)0+$/', '$1', $line['subtotal']);
            $documents[$line['sale_id']]['lines'][] = $line;
        }
        foreach (['tax' => ['sales_items_taxes', 'item_tax_amount', 'tax_type'],
                  'adjustment' => ['sales_payments', 'payment_amount', 'cash_adjustment']] as $field => [$table, $value, $flag]) {
            $sums = $this->db->table($table)->select('sale_id')->selectSum($value)->where($flag, 1)
                ->whereIn('sale_id', $ids)->groupBy('sale_id')->get()->getResultArray();
            foreach ($sums as $sum) {
                $documents[$sum['sale_id']][$field] = $sum[$value];
            }
        }
        usort($documents, static fn ($a, $b) => [$a['occurred_at'], (int) $a['id']] <=> [$b['occurred_at'], (int) $b['id']]);
        return $documents;
    }

    private function lineSubtotal(int $decimals): string
    {
        return 'COALESCE(l.historical_return_net, CASE WHEN l.discount_type = ' . PERCENT
            . " THEN l.quantity_purchased * l.item_unit_price - ROUND(l.quantity_purchased * l.item_unit_price * l.discount / 100, $decimals) "
            . 'ELSE l.quantity_purchased * (l.item_unit_price - l.discount) END)';
    }

    /** Original line prices, discounts, stored external taxes and sale rounding; never later collections. */
    private function invoiceTotals(int $customerId): string
    {
        $decimals = (int) totals_decimals();
        $taxes = $this->db->table('sales_taxes')
            ->select('sale_id, SUM(sale_tax_amount) AS tax', false)
            ->where('tax_type', 1)->groupBy('sale_id')->getCompiledSelect();
        $rounding = $this->db->table('sales_payments')
            ->select('sale_id, SUM(payment_amount) AS adjustment', false)
            ->where('cash_adjustment', 1)->groupBy('sale_id')->getCompiledSelect();
        $lineTotal = $this->lineSubtotal($decimals);
        return $this->db->table('sales_items AS l')
            ->select("l.sale_id, ROUND(SUM($lineTotal), $decimals) + COALESCE(MAX(tx.tax), 0) + COALESCE(MAX(rd.adjustment), 0) AS invoice_total", false)
            ->join('sales AS parent_sale', 'parent_sale.sale_id = l.sale_id')
            ->join("($taxes) tx", 'tx.sale_id = l.sale_id', 'left', false)
            ->join("($rounding) rd", 'rd.sale_id = l.sale_id', 'left', false)
            ->where('parent_sale.customer_id', $customerId)
            ->groupBy('l.sale_id')->getCompiledSelect();
    }
}
