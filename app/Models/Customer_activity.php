<?php

namespace App\Models;

use CodeIgniter\Model;

class Customer_activity extends Model
{
    protected $table = 'sales';
    public const PAGE_SIZE = 25;

    public function history(int $customerId, string $kind, string $from, string $to, string $search, int $page, string $type = 'all'): array
    {
        if ($kind === 'collections') {
            $builder = $this->db->table('customer_collection_receipts AS c')
                ->select('c.receipt_id AS id, c.received_at AS occurred_at, c.amount, COALESCE(s.invoice_number, o.source_ref) AS reference', false)
                ->join('customer_receivables AS r', 'r.sale_id = c.sale_id', 'left')
                ->join('customer_opening_balances AS o', 'o.opening_id = c.opening_id', 'left')
                ->join('sales AS s', 's.sale_id = c.sale_id', 'left')
                ->groupStart()->where('r.customer_id', $customerId)->orWhere('o.customer_id', $customerId)->groupEnd();
            $date = 'c.received_at';
            $id = 'c.receipt_id';
            $refs = ['s.invoice_number', 'o.source_ref'];
        } else {
            $builder = $this->db->table('sales AS s')
                ->select('s.sale_id AS id, s.sale_time AS occurred_at, s.invoice_number AS reference, r.original_due AS amount')
                ->join('customer_receivables AS r', 'r.sale_id = s.sale_id', 'left')
                ->where('s.customer_id', $customerId)->where('s.sale_status', COMPLETED);
            $legacy = array_unique([lang('Sales.due'), lang('Sales.due', [], 'en'), lang('Sales.due', [], 'ar-EG')]);
            $dueTypes = implode(', ', $this->db->escape($legacy));
            $payments = $this->db->table('sales_payments AS p')
                ->select("p.sale_id, SUM(CASE WHEN p.payment_type NOT IN ($dueTypes) THEN p.payment_amount - p.cash_refund ELSE 0 END) AS paid, SUM(CASE WHEN p.payment_type IN ($dueTypes) THEN p.payment_amount ELSE 0 END) AS legacy_due", false)
                ->join('customer_collection_receipts AS cr', 'cr.payment_id = p.payment_id', 'left')
                ->where('cr.receipt_id', null)->where('p.cash_adjustment', 0)->groupBy('p.sale_id')->getCompiledSelect();
            $builder->join("($payments) pay", 'pay.sale_id = s.sale_id', 'left', false);
            if ($kind === 'returns') {
                $credits = $this->db->table('customer_return_credits')->select('return_sale_id, SUM(amount) AS credit', false)->groupBy('return_sale_id')->getCompiledSelect();
                $builder->select('COALESCE(k.credit, 0) AS debt_credit', false)
                    ->join("($credits) k", 'k.return_sale_id = s.sale_id', 'left', false)
                    ->join('pos_linked_returns AS lr', 'lr.return_sale_id = s.sale_id', 'left')
                    ->join('sales AS original', 'original.sale_id = lr.original_sale_id', 'left')
                    ->select('lr.original_sale_id, original.invoice_number AS original_reference, lr.amount AS return_total, CASE WHEN lr.kind = \'cash_refund\' THEN lr.amount WHEN lr.kind = \'debt_credit\' THEN 0 ELSE NULL END AS cash_refunded', false)
                    ->where('s.sale_type', SALE_TYPE_RETURN);
            } else {
                $due = 'COALESCE(r.original_due, pay.legacy_due, 0)';
                $paid = 'COALESCE(pay.paid, 0)';
                $builder->select("$due AS original_due, $paid AS paid_at_sale, ($due + $paid) AS settlement_total", false)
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
            if (ctype_digit($search)) $builder->orWhere($id, $search);
            $builder->groupEnd();
        }
        $summaryBuilder = clone $builder;
        $summarySql = $summaryBuilder->getCompiledSelect();
        $sum = match ($kind) {
            'sales' => 'SUM(paid_at_sale) AS paid_at_sale, SUM(original_due) AS original_due, SUM(settlement_total) AS settlement_total',
            'returns' => 'SUM(return_total) AS return_total, SUM(cash_refunded) AS cash_refunded, SUM(debt_credit) AS debt_credit, COUNT(*) - COUNT(return_total) AS unknown_returns',
            default => 'SUM(amount) AS amount',
        };
        $summary = $this->db->query("SELECT COUNT(*) AS count, $sum FROM ($summarySql) activity")->getRowArray();
        $rows = $builder->orderBy($date, 'DESC')->orderBy($id, 'DESC')
            ->limit(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE)->get()->getResultArray();
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) array_pop($rows);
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
}
