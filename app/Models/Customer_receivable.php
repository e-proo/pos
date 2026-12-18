<?php

namespace App\Models;

use CodeIgniter\Model;

class Customer_receivable extends Model
{
    public function containsAny(array $saleIds): bool
    {
        if ($saleIds === []) {
            return false;
        }

        return $this->db->table('customer_receivables')->whereIn('sale_id', $saleIds)->countAllResults() > 0;
    }

    public function statement(int $customerId): array
    {
        // One query provides a consistent snapshot of invoices and movements.
        $p = fn (string $name): string => $this->db->protectIdentifiers($this->db->prefixTable($name));
        $r = $p('customer_receivables');
        $s = $p('sales');
        $c = $p('customer_collection_receipts');
        $k = $p('customer_return_credits');
        $rows = $this->db->query(
            "SELECT r.sale_id, s.invoice_number, r.original_due, r.opened_at,
                    COALESCE(c.total, 0.00) AS collected, COALESCE(k.total, 0.00) AS credited
             FROM $r AS r JOIN $s AS s ON s.sale_id = r.sale_id
             LEFT JOIN (SELECT sale_id, SUM(amount) AS total FROM $c GROUP BY sale_id) c ON c.sale_id = r.sale_id
             LEFT JOIN (SELECT original_sale_id, SUM(amount) AS total FROM $k GROUP BY original_sale_id) k ON k.original_sale_id = r.sale_id
             WHERE r.customer_id = ? ORDER BY r.opened_at, r.sale_id",
            [$customerId]
        )->getResultArray();
        $total = '0.00';
        foreach ($rows as &$row) {
            $row['remaining'] = bcsub(bcsub($row['original_due'], $row['collected'], 2), $row['credited'], 2);
            $total = bcadd($total, $row['remaining'], 2);
        }
        unset($row);

        return ['outstanding' => $total, 'invoices' => $rows];
    }
}
