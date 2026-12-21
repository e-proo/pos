<?php

namespace App\Models;

use App\Libraries\SaleTenderPolicy;
use CodeIgniter\Database\RawSql;
use CodeIgniter\Model;
use Config\OSPOS;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class Customer_collection extends Model
{
    protected $table = 'customer_collection_receipts';
    protected $primaryKey = 'receipt_id';

    public function details(int $saleId, bool $opening = false): ?array
    {
        $table = $opening ? 'customer_opening_balances' : 'customer_receivables';
        $column = $opening ? 'opening_id' : 'sale_id';
        $row = $this->db->table($table)->where($column, $saleId)->get()->getRowArray();
        if (!$row) {
            return null;
        }
        $sum = $this->db->table($this->table)->selectSum('amount')
            ->where($column, $saleId)->get()->getRowArray()['amount'] ?? '0';
        $row['balance'] = bcsub(bcsub((string)$row['original_due'], (string)$sum, 2), ($opening ? '0' : $this->returnCredits($saleId)), 2);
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
        $row = $this->db->table($this->table . ' AS receipt')
            ->select('receipt.*, COALESCE(receivable.customer_id, opening.customer_id) AS customer_id, COALESCE(sold.invoice_number, opening.source_ref) AS invoice_number', false)
            ->join('customer_receivables AS receivable', 'receivable.sale_id = receipt.sale_id', 'LEFT')
            ->join('sales AS sold', 'sold.sale_id = receipt.sale_id', 'LEFT')
            ->join('customer_opening_balances AS opening', 'opening.opening_id = receipt.opening_id', 'LEFT')
            ->select('person.first_name, person.last_name')
            ->join('people AS person', new RawSql('person.person_id = COALESCE(receivable.customer_id, opening.customer_id)'), 'LEFT')
            ->where('receipt.receipt_id', $receiptId)->get()->getRowArray();
        if (!empty($row['parent_receipt_id'])) {
            return $this->receipt((int) $row['parent_receipt_id']);
        }
        if (isset($row['account_amount'])) {
            $row['allocations'] = $this->db->table($this->table . ' a')
                ->select('a.sale_id, a.opening_id, a.amount, a.balance_after, s.invoice_number, o.source_ref')
                ->join('sales s', 's.sale_id = a.sale_id', 'left')
                ->join('customer_opening_balances o', 'o.opening_id = a.opening_id', 'left')
                ->where('a.receipt_id', $receiptId)->orWhere('a.parent_receipt_id', $receiptId)
                ->orderBy('a.receipt_id')->get()->getResultArray();
            $row['amount'] = $row['account_amount'];
            $row['balance_after'] = $row['account_balance_after'];
        }
        return $row;
    }

    public function openingPayments(string $start, string $end, ?string $search = null, bool $timestamps = false, ?int $customerId = null): array
    {
        $byDate = !$timestamps && empty(config(OSPOS::class)->settings['date_or_time_format']);
        $date = $byDate ? 'DATE(receipt.received_at)' : 'receipt.received_at';
        $count = $this->db->fieldExists('parent_receipt_id', $this->table)
            ? 'COUNT(DISTINCT COALESCE(receipt.parent_receipt_id, receipt.receipt_id))' : 'COUNT(*)';
        $builder = $this->db->table($this->table . ' receipt')
            ->select("receipt.channel, $count AS count, SUM(receipt.amount) AS amount", false)
            ->where('receipt.opening_id IS NOT NULL', null, false)
            ->where("$date >=", rawurldecode($start))
            ->where("$date <=", rawurldecode($end));
        if ($customerId !== null || ($search !== null && $search !== '')) {
            $builder->join('customer_opening_balances o', 'o.opening_id = receipt.opening_id');
        }
        if ($customerId !== null) {
            $builder->where('o.customer_id', $customerId);
        }
        if ($search !== null && $search !== '') {
            $builder->join('people p', 'p.person_id = o.customer_id')
                ->join('customers c', 'c.person_id = o.customer_id')
                ->groupStart()->like('o.source_ref', $search)->orLike('p.first_name', $search)
                ->orLike('p.last_name', $search)->orLike('c.company_name', $search)->groupEnd();
        }
        return $builder->groupBy('receipt.channel')->get()->getResultArray();
    }

    private function validateTender(string $amount, string $key, string $channel, string $reference): string
    {
        if (!in_array($channel, ['cash', 'bank'], true)
            || ($channel === 'cash' && $reference !== '')
            || ($channel === 'bank' && !preg_match('/\A[^\p{C}]{1,40}\z/u', $reference))) {
            throw new InvalidArgumentException('Invalid collection channel or reference.');
        }
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?\z/D', $amount)
            || bccomp($amount, '0', 2) <= 0
            || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $key)) {
            throw new InvalidArgumentException('Invalid collection amount or request key.');
        }
        return bcadd($amount, '0', 2);
    }

    private function saveAllocation(
        int $saleId, int $employeeId, string $amount, string $key, bool $opening,
        string $channel, string $reference, string $remaining, string $stamp, array $group = [],
    ): int {
        $column = $opening ? 'opening_id' : 'sale_id';
        $payment = null;
        if (!$opening) {
            if (!$this->db->table('sales_payments')->insert([
                'sale_id' => $saleId,
                'employee_id' => $employeeId,
                'payment_type' => lang($channel === 'bank' ? 'Sales.bank_transfer' : 'Sales.cash'),
                'payment_amount' => $amount,
                'payment_time' => $stamp,
                'cash_refund' => '0.00',
                'cash_adjustment' => 0,
                'reference_code' => $reference,
            ])) {
                throw new RuntimeException('Could not record native payment.');
            }
            $payment = (int)$this->db->insertID();
            if (!$payment) {
                throw new RuntimeException('Missing native payment ID.');
            }
        }
        if (!$this->db->table($this->table)->insert([
            'request_key' => $key,
            'channel' => $channel,
            'reference_code' => $reference,
            $column => $saleId,
            'payment_id' => $payment,
            'amount' => $amount,
            'balance_after' => bcsub($remaining, $amount, 2),
            'received_at' => $stamp,
            'employee_id' => $employeeId,
        ] + $group)) {
            throw new RuntimeException('Could not record collection receipt.');
        }
        $id = (int)$this->db->insertID();
        if (!$id) {
            throw new RuntimeException('Missing receipt ID.');
        }
        return $id;
    }

    public function account(int $customerId): ?array
    {
        if (!$this->db->table('customers')->where('person_id', $customerId)->countAllResults()) {
            return null;
        }
        $statement = (new Customer_receivable($this->db))->statement($customerId);
        return ['customer_id' => $customerId, 'balance' => $statement['outstanding'], 'account' => true];
    }

    public function recordAccount(
        int $customerId, int $employeeId, string $amount, string $key, string $channel, string $reference,
    ): int {
        $reference = trim($reference);
        $amount = $this->validateTender($amount, $key, $channel, $reference);
        $table = fn (string $name) => $this->db->protectIdentifiers($name, true);
        $customers = $table('customers');
        $sales = $table('sales');
        $receivables = $table('customer_receivables');
        $openings = $table('customer_opening_balances');
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Could not start account collection.');
        }
        try {
            // Use locking reads before the first consistent read. Single-invoice receipts
            // and returns also serialize on the sale, opening receipts on the opening row.
            if (!$this->db->query("SELECT person_id FROM $customers WHERE person_id = ? FOR UPDATE", [$customerId])->getRowArray()) {
                throw new DomainException('missing');
            }
            $locked = $this->db->query("SELECT r.sale_id, s.sale_status, s.customer_id
                FROM $receivables r JOIN $sales s ON s.sale_id = r.sale_id
                WHERE r.customer_id = ? ORDER BY r.sale_id FOR UPDATE", [$customerId])->getResultArray();
            $this->db->query("SELECT opening_id FROM $openings WHERE customer_id = ? ORDER BY opening_id FOR UPDATE", [$customerId])->freeResult();
            $existing = $this->db->table($this->table)->where('request_key', $key)->get()->getRowArray();
            if ($existing) {
                if (!isset($existing['account_amount']) || (int) $existing['employee_id'] !== $employeeId
                    || bccomp($existing['account_amount'], $amount, 2) !== 0 || $existing['channel'] !== $channel
                    || $existing['reference_code'] !== $reference
                    || (int) $this->receipt((int) $existing['receipt_id'])['customer_id'] !== $customerId) {
                    throw new DomainException('conflict');
                }
                if (!$this->db->transCommit()) {
                    throw new RuntimeException('Could not finish receipt replay.');
                }
                return (int) $existing['receipt_id'];
            }
            if (!SaleTenderPolicy::enabled(config(OSPOS::class)->settings, $channel)) {
                throw new DomainException('channel_disabled');
            }
            $statement = (new Customer_receivable($this->db))->statement($customerId);
            $after = bcsub($statement['outstanding'], $amount, 2);
            if (bccomp($after, '0', 2) < 0) {
                throw new DomainException('balance');
            }
            $salesById = array_column($locked, null, 'sale_id');
            $drawer = new CashDrawer($this->db);
            $shift = $drawer->resolve($employeeId);
            $stamp = date('Y-m-d H:i:s');
            $left = $amount;
            $root = null;
            // statement() orders by opening timestamp, then stable source identifiers.
            foreach ($statement['invoices'] as $index => $row) {
                if (bccomp($row['remaining'], '0', 2) <= 0) {
                    continue;
                }
                $opening = $row['opening_id'] !== null;
                if (!$opening) {
                    $sale = $salesById[$row['sale_id']] ?? null;
                    if (!$sale || (int) $sale['sale_status'] !== COMPLETED || (int) $sale['customer_id'] !== $customerId) {
                        throw new DomainException('conflict');
                    }
                }
                $part = bccomp($left, $row['remaining'], 2) > 0 ? $row['remaining'] : $left;
                $id = $this->saveAllocation(
                    (int) ($row['opening_id'] ?? $row['sale_id']), $employeeId, $part,
                    $root === null ? $key : "part-$root-$index", $opening, $channel, $reference, $row['remaining'], $stamp,
                    $root === null ? ['account_amount' => $amount, 'account_balance_after' => $after] : ['parent_receipt_id' => $root]
                );
                $root ??= $id;
                $left = bcsub($left, $part, 2);
                if (bccomp($left, '0', 2) === 0) {
                    break;
                }
            }
            if (!$root || bccomp($left, '0', 2) !== 0) {
                throw new DomainException('balance');
            }
            if ($shift) {
                $drawer->record($shift, $employeeId, 'collection', $channel, $amount, $root);
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Could not commit account collection.');
            }
            return $root;
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }

    public function record(
        int $saleId,
        int $employeeId,
        string $amount,
        string $key,
        bool $opening = false,
        string $channel = 'cash',
        string $reference = '',
    ): int {
        $reference = trim($reference);
        $amount = $this->validateTender($amount, $key, $channel, $reference);
        $receivables = $this->db->protectIdentifiers('customer_receivables', true);
        $sales = $this->db->protectIdentifiers('sales', true);
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Could not start collection transaction.');
        }
        try {
            $drawer = new CashDrawer($this->db);
            // An original sale is the shared serialization point for credit
            // allocation, collections and POS-5 returns.
            $column = $opening ? 'opening_id' : 'sale_id';
            if ($opening) {
                $balances = $this->db->protectIdentifiers('customer_opening_balances', true);
                $debt = $this->db->query("SELECT * FROM $balances WHERE opening_id = ? FOR UPDATE", [$saleId])->getRowArray();
                if (!$debt) {
                    throw new DomainException('missing');
                }
            } else {
                $sale = $this->db->query("SELECT sale_id, customer_id, sale_status FROM $sales WHERE sale_id = ? FOR UPDATE",
                    [$saleId])->getRowArray();
                $debt = $this->db->query("SELECT * FROM $receivables WHERE sale_id = ? FOR UPDATE", [$saleId])->getRowArray();
                if (!$sale || !$debt || (int)$sale['sale_status'] !== COMPLETED
                    || (int)$sale['customer_id'] !== (int)$debt['customer_id']) {
                    throw new DomainException('missing');
                }
            }
            $existing = $this->db->table($this->table)->where('request_key', $key)->get()->getRowArray();
            if ($existing) {
                if (isset($existing['account_amount']) || (int)$existing[$column] !== $saleId || (int)$existing['employee_id'] !== $employeeId
                    || bccomp((string)$existing['amount'], $amount, 2) !== 0
                    || $existing['channel'] !== $channel || $existing['reference_code'] !== $reference) {
                    throw new DomainException('conflict');
                }
                if (!$this->db->transCommit()) {
                    throw new RuntimeException('Could not finish receipt replay.');
                }
                return (int)$existing['receipt_id'];
            }
            if (!SaleTenderPolicy::enabled(config(OSPOS::class)->settings, $channel)) {
                throw new DomainException('channel_disabled');
            }
            $sum = $this->db->table($this->table)->selectSum('amount')
                ->where($column, $saleId)->get()->getRowArray()['amount'] ?? '0';
            $remaining = bcsub(bcsub((string)$debt['original_due'], (string)$sum, 2), ($opening ? '0' : $this->returnCredits($saleId)), 2);
            if (bccomp($amount, $remaining, 2) > 0) {
                throw new DomainException('balance');
            }

            $shift = $drawer->resolve($employeeId);
            $stamp = date('Y-m-d H:i:s');
            $id = $this->saveAllocation($saleId, $employeeId, $amount, $key, $opening, $channel, $reference, $remaining, $stamp);
            if ($shift && $id) {
                $drawer->record($shift, $employeeId, 'collection', $channel, $amount, $id);
            }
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
