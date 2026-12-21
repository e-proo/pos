<?php

namespace App\Models;

use CodeIgniter\Model;

class Customer_activity extends Model
{
    protected $table = 'sales';
    public const PAGE_SIZE = 25;

    public function history(int $customerId, string $kind, string $from, string $to, string $search, int $page): array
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
            if ($kind === 'returns') {
                $credits = $this->db->table('customer_return_credits')->select('return_sale_id, SUM(amount) AS credit', false)->groupBy('return_sale_id')->getCompiledSelect();
                $builder->select('COALESCE(k.credit, 0) AS debt_credit', false)
                    ->join("($credits) k", 'k.return_sale_id = s.sale_id', 'left', false)
                    ->where('s.sale_type', SALE_TYPE_RETURN);
            } else {
                $builder->whereIn('s.sale_type', [SALE_TYPE_POS, SALE_TYPE_INVOICE]);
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
        $rows = $builder->orderBy($date, 'DESC')->orderBy($id, 'DESC')
            ->limit(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE)->get()->getResultArray();
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) array_pop($rows);
        return ['rows' => $rows, 'more' => $more];
    }
}
