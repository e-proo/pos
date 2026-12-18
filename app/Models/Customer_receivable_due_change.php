<?php

namespace App\Models;

use CodeIgniter\Model;

class Customer_receivable_due_change extends Model
{
    protected $table = 'customer_receivable_due_changes';
    protected $primaryKey = 'change_id';
    protected $allowedFields = ['sale_id', 'employee_id', 'previous_due_date', 'new_due_date', 'reason', 'changed_at'];

    public function historyForSale(int $saleId): array
    {
        $changes = $this->db->table($this->table . ' AS h')
            ->select('h.*, p.first_name, p.last_name')
            ->join('people AS p', 'p.person_id = h.employee_id', 'left')
            ->where('h.sale_id', $saleId)
            ->orderBy('h.change_id', 'DESC')->limit(100)->get();

        return $changes->getResultArray();
    }
}
