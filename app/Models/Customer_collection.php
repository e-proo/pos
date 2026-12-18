<?php

namespace App\Models;

use CodeIgniter\Model;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class Customer_collection extends Model
{
    protected $table = 'customer_collection_receipts';
    protected $primaryKey = 'receipt_id';

    public function details(int $saleId): ?array
    {
        $row = $this->db->table('customer_receivables')->where('sale_id', $saleId)->get()->getRowArray();
        if (!$row) {
            return null;
        }
        $sum = $this->db->table($this->table)->selectSum('amount')
            ->where('sale_id', $saleId)->get()->getRowArray()['amount'] ?? '0';
        $row['balance'] = bcsub(bcsub((string)$row['original_due'], (string)$sum, 2), $this->returnCredits($saleId), 2);
        return $row;
    }

    private function returnCredits(int $saleId): string
    {
        // POS-5 can be staged independently; when installed it participates
        // under the same original sales row lock as every new collection.
        if (!$this->db->tableExists('customer_return_credits')) {
            return '0';
        }
        return (string)($this->db->table('customer_return_credits')->selectSum('amount')
            ->where('original_sale_id', $saleId)->get()->getRowArray()['amount'] ?? '0');
    }

    public function receipt(int $receiptId): ?array
    {
        return $this->db->table($this->table . ' AS receipt')
            ->select('receipt.*, receivable.customer_id, sales.invoice_number')
            ->join('customer_receivables AS receivable', 'receivable.sale_id = receipt.sale_id')
            ->join('sales', 'sales.sale_id = receipt.sale_id')
            ->where('receipt.receipt_id', $receiptId)->get()->getRowArray();
    }

    public function record(int $saleId, int $employeeId, string $amount, string $key): int
    {
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?\z/D', $amount)
            || bccomp($amount, '0', 2) <= 0
            || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $key)) {
            throw new InvalidArgumentException('Invalid collection amount or request key.');
        }
        $amount = bcadd($amount, '0', 2);
        $receivables = $this->db->protectIdentifiers('customer_receivables', true);
        $sales = $this->db->protectIdentifiers('sales', true);
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Could not start collection transaction.');
        }
        try {
            // An original sale is the shared serialization point for credit
            // allocation, cash collections and POS-5 returns.
            $sale = $this->db->query("SELECT sale_id, customer_id, sale_status FROM $sales WHERE sale_id = ? FOR UPDATE",
                [$saleId])->getRowArray();
            $debt = $this->db->query("SELECT * FROM $receivables WHERE sale_id = ? FOR UPDATE", [$saleId])->getRowArray();
            if (!$sale || !$debt || (int)$sale['sale_status'] !== COMPLETED
                || (int)$sale['customer_id'] !== (int)$debt['customer_id']) {
                throw new DomainException('missing');
            }
            $existing = $this->db->table($this->table)->where('request_key', $key)->get()->getRowArray();
            if ($existing) {
                if ((int)$existing['sale_id'] !== $saleId || (int)$existing['employee_id'] !== $employeeId
                    || bccomp((string)$existing['amount'], $amount, 2) !== 0) {
                    throw new DomainException('conflict');
                }
                if (!$this->db->transCommit()) {
                    throw new RuntimeException('Could not finish receipt replay.');
                }
                return (int)$existing['receipt_id'];
            }
            $sum = $this->db->table($this->table)->selectSum('amount')
                ->where('sale_id', $saleId)->get()->getRowArray()['amount'] ?? '0';
            $remaining = bcsub(bcsub((string)$debt['original_due'], (string)$sum, 2), $this->returnCredits($saleId), 2);
            if (bccomp($amount, $remaining, 2) > 0) {
                throw new DomainException('balance');
            }

            $stamp = date('Y-m-d H:i:s');
            if (!$this->db->table('sales_payments')->insert([
                'sale_id' => $saleId,
                'employee_id' => $employeeId,
                'payment_type' => lang('Sales.cash'),
                'payment_amount' => $amount,
                'payment_time' => $stamp,
                'cash_refund' => '0.00',
                'cash_adjustment' => 0,
                'reference_code' => '',
            ])) {
                throw new RuntimeException('Could not record native payment.');
            }
            $payment = (int)$this->db->insertID();
            if (!$payment || !$this->db->table($this->table)->insert([
                'request_key' => $key,
                'sale_id' => $saleId,
                'payment_id' => $payment,
                'amount' => $amount,
                'balance_after' => bcsub($remaining, $amount, 2),
                'received_at' => $stamp,
                'employee_id' => $employeeId,
            ])) {
                throw new RuntimeException('Could not record collection receipt.');
            }
            $id = (int)$this->db->insertID();
            if (!$id || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Could not commit collection.');
            }
            return $id;
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }
}
