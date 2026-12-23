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
        if ($row && $this->db->tableExists('customer_collection_corrections')) {
            $row['corrected_by'] = $this->db->table('customer_collection_corrections')
                ->where('original_receipt_id', $receiptId)->get()->getRowArray();
            $row['correction_of'] = $this->db->table('customer_collection_corrections')
                ->groupStart()->where('reversal_receipt_id', $receiptId)->orWhere('replacement_receipt_id', $receiptId)
                ->groupEnd()->get()->getRowArray();
        }
        return $row;
    }

    public static function tenderLabel(string $channel, ?string $scope = null): string
    {
        return lang($scope === 'historical'
            ? ($channel === 'bank' ? 'CollectionCorrections.historical_bank' : 'CollectionCorrections.historical_cash')
            : ($channel === 'bank' ? 'Sales.bank_transfer' : 'Sales.cash'));
    }

    public function openingPayments(string $start, string $end, ?string $search = null, bool $timestamps = false, ?int $customerId = null): array
    {
        $byDate = !$timestamps && empty(config(OSPOS::class)->settings['date_or_time_format']);
        $date = $byDate ? 'DATE(receipt.received_at)' : 'receipt.received_at';
        $count = $this->db->fieldExists('parent_receipt_id', $this->table)
            ? 'COUNT(DISTINCT COALESCE(receipt.parent_receipt_id, receipt.receipt_id))' : 'COUNT(*)';
        $scope = $this->db->fieldExists('correction_scope', $this->table);
        $scopeSelect = $scope ? ", CASE WHEN receipt.correction_scope = 'historical' THEN 'historical' ELSE 'normal' END AS scope" : '';
        $builder = $this->db->table($this->table . ' receipt')
            ->select("receipt.channel, $count AS count, SUM(receipt.amount) AS amount" . $scopeSelect, false)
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
        if ($scope) $builder->groupBy("CASE WHEN receipt.correction_scope = 'historical' THEN 'historical' ELSE 'normal' END", false);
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
        string $channel, string $reference, string $remaining, string $stamp, array $group = [], ?string $scope = null,
    ): int {
        $column = $opening ? 'opening_id' : 'sale_id';
        $payment = null;
        if (!$opening) {
            if (!$this->db->table('sales_payments')->insert([
                'sale_id' => $saleId,
                'employee_id' => $employeeId,
                'payment_type' => self::tenderLabel($channel, $scope),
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
        ] + $group + ($scope === null ? [] : ['correction_scope'=>$scope]))) {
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

    /** The request is validated again inside the locking transaction, independent of the UI. */
    private function correctionInput(array $input): array
    {
        foreach (['mode','target','amount','channel','reference','reason','key'] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field])) {
                throw new InvalidArgumentException('invalid');
            }
        }
        $input['reason'] = trim($input['reason']);
        $input['reference'] = trim($input['reference']);
        if (!in_array($input['mode'], ['correct','refund'], true)
            || $input['reason'] === '' || mb_strlen($input['reason']) > 240
            || preg_match('/\p{C}/u', $input['reason'])
            || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', $input['target'])
            || !preg_match('/\A(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?\z/D', $input['amount'])) {
            throw new InvalidArgumentException('invalid');
        }
        // Validate channel, reference and UUID even for a pure reversal.
        $this->validateTender('1', $input['key'], $input['channel'], $input['reference']);
        $input['amount'] = bcadd($input['amount'], '0', 2);
        if ($input['mode'] === 'refund' && bccomp($input['amount'], '0', 2) !== 0) {
            throw new InvalidArgumentException('invalid');
        }
        if ($input['mode'] === 'correct' && bccomp($input['amount'], '0', 2) > 0 && !(int)$input['target']) {
            throw new InvalidArgumentException('invalid');
        }
        return array_replace(array_fill_keys(['mode','target','amount','channel','reference','reason','key'], ''), array_intersect_key($input, array_flip(['mode','target','amount','channel','reference','reason','key'])));
    }

    private function lockCorrectionSources(array $customers): void
    {
        $table = fn (string $name) => $this->db->protectIdentifiers($name, true);
        sort($customers, SORT_NUMERIC);
        $customers = array_values(array_unique($customers));
        $params = implode(',', array_fill(0, count($customers), '?'));
        $active = $this->db->query("SELECT person_id, deleted FROM {$table('customers')}
            WHERE person_id IN ($params) ORDER BY person_id FOR UPDATE", $customers)->getResultArray();
        if (count($active) !== count($customers) || array_filter($active, static fn($c)=> (int)$c['deleted'] !== 0)) {
            throw new DomainException('missing');
        }
        $this->db->query("SELECT r.sale_id FROM {$table('customer_receivables')} r JOIN {$table('sales')} s ON s.sale_id=r.sale_id
            WHERE r.customer_id IN ($params) ORDER BY r.sale_id FOR UPDATE", $customers)->freeResult();
        $this->db->query("SELECT opening_id FROM {$table('customer_opening_balances')}
            WHERE customer_id IN ($params) ORDER BY opening_id FOR UPDATE", $customers)->freeResult();
    }

    /**
     * A receipt's original allocations are immutable. Undo precisely those allocations,
     * never the current oldest debts, then allocate the corrected tender on the selected
     * customer's current account. A recorded refund is a full refund of the voucher.
     */
    public function correction(int $receiptId, int $actor, array $raw, ?string $approvedPreview = null): array
    {
        if (!model(Employee::class)->isAdmin($actor)) throw new DomainException('forbidden');
        $input = $this->correctionInput($raw);
        // This initial read occurs before the transaction: it only determines which
        // customer locks must be acquired. The authoritative read follows these locks.
        $initial = $this->receipt($receiptId);
        if (!$initial || (int)$initial['receipt_id'] !== $receiptId) throw new DomainException('missing');
        $origin = (int)$initial['customer_id'];
        $target = $input['mode'] === 'correct' && bccomp($input['amount'], '0', 2) > 0
            ? (int)$input['target'] : $origin;
        $requestDigest = hash('sha256', json_encode([$receiptId, $actor, $input], JSON_THROW_ON_ERROR));
        if (!$this->db->transBegin()) throw new RuntimeException('Could not start correction');
        try {
            $this->lockCorrectionSources([$origin,$target]);
            // The customer and sale locks serialize with collections and linked returns.
            $receipt = $this->receipt($receiptId);
            $past = $this->db->table('customer_collection_corrections')->where('original_receipt_id',$receiptId)->get()->getRowArray();
            if ($past) {
                if ($approvedPreview !== null && hash_equals($past['request_digest'], $requestDigest)) {
                    if (!$this->db->transCommit()) throw new RuntimeException('Correction replay commit');
                    return ['receipt_id'=>(int)($past['replacement_receipt_id'] ?? $past['reversal_receipt_id'])];
                }
                throw new DomainException('already_corrected');
            }
            if ($this->db->table('customer_collection_corrections')->where('request_key',$input['key'])->countAllResults()
                || $this->db->table($this->table)->where('request_key',$input['key'])->countAllResults()) {
                throw new DomainException('conflict');
            }
            if (!$receipt || bccomp((string)$receipt['amount'], '0', 2) <= 0 || (int)$receipt['customer_id'] !== $origin) {
                throw new DomainException('conflict');
            }
            // Reject a correction if a subsequent linked return may depend upon the
            // amounts previously collected. Do not fabricate a new debt after refund.
            $parts = $receipt['allocations'] ?? [$receipt];
            $saleIds = array_values(array_filter(array_column($parts, 'sale_id')));
            if ($saleIds !== [] && $this->db->table('pos_linked_returns lr')
                ->join('sales ret', 'ret.sale_id = lr.return_sale_id')
                ->whereIn('lr.original_sale_id', $saleIds)->where('ret.sale_time >=', $receipt['received_at'])->countAllResults()) {
                throw new DomainException('return_conflict');
            }
            $reversalChannel = $input['mode'] === 'refund' ? $input['channel'] : $receipt['channel'];
            $reversalReference = $input['mode'] === 'refund' ? $input['reference'] : $receipt['reference_code'];
            if ($input['mode'] === 'refund' && $reversalChannel === 'bank'
                && $reversalReference === $receipt['reference_code']) {
                throw new DomainException('payout_reference');
            }
            if (($input['mode'] === 'refund' || bccomp($input['amount'], '0', 2) > 0)
                && !SaleTenderPolicy::enabled(config(OSPOS::class)->settings, $input['channel'])) {
                throw new DomainException('channel_disabled');
            }
            $movement = $this->db->table('pos_cash_movements')->where('kind','collection')
                ->where('source_id',$receiptId)->get()->getRowArray();
            $originalShift = $movement ? (int)$movement['shift_id'] : null;
            // Current read locks the same shift used to publish the original tender.
            // For a real payout, use the current authorized drawer, never the old one.
            $drawer = new CashDrawer($this->db);
            if ($input['mode'] === 'refund') {
                $scope = 'refund';
                $shift = $drawer->resolve($actor, 'withdraw');
                if (!$shift) throw new DomainException('shift_required');
                if ($reversalChannel === 'cash' && bccomp($drawer->totals($shift, true)['cash'], $receipt['amount'], 2) < 0) {
                    throw new DomainException('insufficient');
                }
            } else {
                $shift = null;
                if ($originalShift !== null) {
                    $sql = $this->db->table('pos_cash_shifts')->where('id',$originalShift)->getCompiledSelect();
                    $locked = $this->db->query($sql . ' FOR UPDATE')->getRowArray();
                    if ($locked && $locked['closed_at'] === null) $shift = $locked;
                }
                $scope = $shift ? 'open' : 'historical';
            }
            $receivable = new Customer_receivable($this->db);
            $originStatement = $receivable->statement($origin);
            $targetStatement = $target === $origin ? $originStatement : $receivable->statement($target);
            $sourceKey = static fn(array $row) => $row['opening_id'] !== null ? 'o'.$row['opening_id'] : 's'.$row['sale_id'];
            $afterUndo = [];
            foreach ($originStatement['invoices'] as $invoice) $afterUndo[$sourceKey($invoice)] = $invoice;
            $negative = [];
            foreach ($parts as $part) {
                $key = $sourceKey($part);
                if (!isset($afterUndo[$key])) throw new DomainException('conflict');
                $invoice = $afterUndo[$key];
                // Reversal itself cannot make collected net negative or exceed original debt.
                if (bccomp($invoice['collected'], $part['amount'], 2) < 0) throw new DomainException('conflict');
                $negative[] = ['source'=>$invoice, 'amount'=>bcsub('0',$part['amount'],2)];
                $afterUndo[$key]['remaining'] = bcadd($invoice['remaining'],$part['amount'],2);
                $afterUndo[$key]['collected'] = bcsub($invoice['collected'],$part['amount'],2);
            }
            $undoneBalance = bcadd($originStatement['outstanding'],$receipt['amount'],2);
            $replacementBefore = $target === $origin ? $undoneBalance : $targetStatement['outstanding'];
            $replacementAfter = bcsub($replacementBefore,$input['amount'],2);
            if (bccomp($replacementAfter,'0',2)<0) throw new DomainException('balance');
            $left = $input['amount'];
            $positive = [];
            $allocatable = $target === $origin ? array_values($afterUndo) : $targetStatement['invoices'];
            // Preserve the chosen source of a standalone invoice/opening receipt when
            // correcting it for the same customer. Account receipts allocate FIFO.
            if ($target === $origin && !isset($receipt['allocations'])) {
                $allocatable = [$afterUndo[$sourceKey($receipt)]];
            }
            foreach ($allocatable as $invoice) {
                if (bccomp($left,'0',2) === 0) break;
                if (bccomp($invoice['remaining'],'0',2)<=0) continue;
                $amount = bccomp($left,$invoice['remaining'],2)>0 ? $invoice['remaining'] : $left;
                $positive[] = ['source'=>$invoice, 'amount'=>$amount];
                $left = bcsub($left,$amount,2);
            }
            if (bccomp($left,'0',2)!==0) throw new DomainException('balance');
            $plan = [
                'origin'=>$origin,'target'=>$target,'origin_before'=>$originStatement['outstanding'],
                'origin_after'=>$target===$origin ? $replacementAfter : $undoneBalance,
                'target_before'=>$targetStatement['outstanding'],'target_after'=>$replacementAfter,
                'undo_balance'=>$undoneBalance,
                'scope'=>$scope,'original_shift'=>$originalShift,'shift_id'=>$shift['id']??null,'shift_name'=>$shift['drawer_name']??'',
                'negative'=>$negative,'positive'=>$positive,'reverse_channel'=>$reversalChannel,'reverse_reference'=>$reversalReference,
                'old_amount'=>$receipt['amount'],'new_amount'=>$input['amount'],'old_channel'=>$receipt['channel'],
            ];
            $digest = hash('sha256',json_encode([$requestDigest,$plan],JSON_THROW_ON_ERROR));
            if ($approvedPreview === null) {
                $this->db->transRollback();
                return $plan + ['preview'=>$digest];
            }
            if (!hash_equals($digest,$approvedPreview)) throw new DomainException('stale');
            $stamp = date('Y-m-d H:i:s');
            $reverseKey = $input['key'];
            $reverse = $this->writeCorrectionGroup($negative, $actor, $reverseKey, $reversalChannel,
                $reversalReference, $stamp, bcsub('0',$receipt['amount'],2), $undoneBalance, $scope);
            $replacement = null;
            if ($positive !== []) {
                // The replacement is explicitly a linked receipt, not a second physical receipt.
                $replacement = $this->writeCorrectionGroup($positive,$actor,"fix-$reverse",$input['channel'],
                    $input['reference'],$stamp,$input['amount'],$replacementAfter,$scope);
            }
            if ($shift) {
                // Drawer history is visible to the assigned cashier. Keep the
                // private reason solely in the administrator's audit record.
                $drawerNote = lang($scope==='refund'?'CollectionCorrections.returned':'CollectionCorrections.correction') . ' #' . $receiptId;
                $drawer->record($shift,$actor,'collection',$reversalChannel,bcsub('0',$receipt['amount'],2),$reverse,$drawerNote);
                if ($replacement !== null) {
                    $drawer->record($shift,$actor,'collection',$input['channel'],$input['amount'],$replacement,$drawerNote);
                }
            }
            if (!$this->db->table('customer_collection_corrections')->insert([
                'original_receipt_id'=>$receiptId,'reversal_receipt_id'=>$reverse,'replacement_receipt_id'=>$replacement,
                'request_key'=>$input['key'],'request_digest'=>$requestDigest,'employee_id'=>$actor,
                'mode'=>$input['mode'],'scope'=>$scope,'reason'=>$input['reason'],'recorded_at'=>$stamp,
                'original_shift_id'=>$originalShift,'affected_shift_id'=>$shift['id']??null,
            ]) || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Could not commit correction');
            }
            return ['receipt_id'=>$replacement??$reverse];
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }

    private function writeCorrectionGroup(array $allocations, int $actor, string $key, string $channel,
        string $reference, string $stamp, string $total, string $after, string $scope): int
    {
        $root = null;
        foreach ($allocations as $index=>$part) {
            $source = $part['source'];
            $id = $this->saveAllocation((int)($source['opening_id']??$source['sale_id']),$actor,$part['amount'],
                $root===null ? $key : "part-$root-$index",$source['opening_id']!==null,$channel,$reference,
                $source['remaining'],$stamp,$root===null ? ['account_amount'=>$total,'account_balance_after'=>$after] : ['parent_receipt_id'=>$root],$scope);
            $root ??= $id;
        }
        if (!$root) throw new RuntimeException('No correction allocations');
        return $root;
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
