<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\PurchaseFx;
use CodeIgniter\Model;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Supplier AP is separate from receiving, inventory, customer receipts and expenses. */
class SupplierPayable extends Model
{
    public const PERMISSION = 'purchase_supplier_pay';

    protected $table = 'purchase_supplier_payments';
    protected $primaryKey = 'payment_id';

    public function invoices(int $page, int $supplier = 0, ?int $exportLimit=null): array
    {
        $builder = $this->db->table('purchase_currency_invoices AS i')
            ->select('i.*, s.company_name, t.due_date, t.invoice_id AS terms_id')
            ->join('suppliers AS s', 's.person_id=i.supplier_id')
            ->join('purchase_supplier_terms AS t', 't.invoice_id=i.invoice_id', 'left')
            ->where('i.status', 'posted');
        if ($supplier > 0) {
            $builder->where('i.supplier_id', $supplier);
        }

        return $builder->orderBy('i.invoice_id', 'DESC')->limit($exportLimit===null?31:min(5001,max(1,$exportLimit)), $exportLimit===null?($page-1)*30:0)->get()->getResultArray();
    }

    public function invoice(int $id): ?array
    {
        return $this->db->table('purchase_currency_invoices AS i')
            ->select('i.*, s.company_name, t.due_date, t.invoice_id AS terms_id')
            ->join('suppliers AS s', 's.person_id=i.supplier_id')
            ->join('purchase_supplier_terms AS t', 't.invoice_id=i.invoice_id', 'left')
            ->where('i.invoice_id', $id)->get()->getRowArray();
    }

    public function paymentHistory(int $id): array
    {
        return $this->db->table($this->table)->where('invoice_id', $id)
            ->orderBy('payment_date', 'DESC')->orderBy('payment_id', 'DESC')->get()->getResultArray();
    }

    public static function balances(array $invoice, array $payments): array
    {
        $original = (string) $invoice['invoice_total'];
        $base = (string) $invoice['historical_yer_total'];
        foreach ($payments as $payment) {
            $op = $payment['reversal_of_id'] === null ? 'bcsub' : 'bcadd';
            $original = $op($original, $payment['invoice_amount'], 4);
            $base = $op($base, $payment['historical_yer_amount'], 4);
        }

        return [$original, $base];
    }

    /**
     * Allocate base currency at the original invoice ratio, including a final rounding remainder.
     * Inputs are bounded DECIMAL(19,4) strings, validated in the transaction.
     */
    public static function historicalAllocation(string $amount, string $invoiceTotal, string $baseTotal, string $remaining, string $baseRemaining): string
    {
        $comparison = bccomp($amount, $remaining, 4);
        if ($comparison > 0) {
            throw new DomainException('overpayment');
        }
        if ($comparison === 0) {
            return $baseRemaining;
        }
        $historical = bcadd(bcdiv(bcmul($amount, $baseTotal, 8), $invoiceTotal, 8), '0.00005', 4);

        return bccomp($historical, $baseRemaining, 4) <= 0 ? $historical : $baseRemaining;
    }

    public function drawers(): array
    {
        return $this->db->table('cash_up')->select('cashup_id, open_date, description')
            ->where('deleted', 0)->where('open_date >=', date('Y-m-d') . ' 00:00:00')
            ->groupStart()->where('close_date', null)->orWhere('close_date = open_date', null, false)->groupEnd()
            ->where('closed_amount_cash', 0)->where('closed_amount_due', 0)
            ->where('closed_amount_card', 0)->where('closed_amount_check', 0)
            ->orderBy('cashup_id', 'DESC')->get()->getResultArray();
    }

    public function open(int $id, string $dueDate, int $employee, string $key, ?array $payment): int
    {
        $due = $dueDate === '' ? null : $this->date($dueDate);
        $this->key($key);
        $signature = $this->signature(['open', $id, $due, $employee, $payment]);

        return $this->transaction(function () use ($id, $due, $employee, $key, $payment, $signature): int {
            $invoice = $this->invoiceLock($id);
            $existing = $this->terms($id);
            if ($existing !== null) {
                if ($key !== $existing['request_key'] || !hash_equals($existing['request_signature'], $signature)) {
                    throw new DomainException('terms_exist');
                }

                return $payment === null ? 0 : (int) $this->replay($id, $key, $signature);
            }
            $now = $this->postingDate(date('Y-m-d'), $invoice);
            if ($due !== null && $due < $invoice['invoice_date']) {
                throw new InvalidArgumentException('invalid_date');
            }
            if (!$this->db->table('purchase_supplier_terms')->insert([
                'invoice_id' => $id, 'due_date' => $due, 'recorded_at' => $now, 'employee_id' => $employee,
                'request_key' => $key, 'request_signature' => $signature,
            ])) {
                throw new RuntimeException('Cannot open supplier terms.');
            }

            return $payment === null ? 0 : $this->appendPayment($invoice, $payment, $employee, $key, $signature);
        });
    }

    public function pay(int $id, array $payment, int $employee, string $key): int
    {
        $this->key($key);
        $signature = $this->signature(['pay', $id, $employee, $payment]);

        return $this->transaction(function () use ($id, $payment, $employee, $key, $signature): int {
            $invoice = $this->invoiceLock($id);
            $replay = $this->replay($id, $key, $signature);
            if ($replay !== null) {
                return $replay;
            }
            if ($this->terms($id) === null) {
                throw new DomainException('terms_required');
            }

            return $this->appendPayment($invoice, $payment, $employee, $key, $signature);
        });
    }

    public function reverse(int $id, int $paymentId, string $date, int $drawer, string $reason, int $employee, string $key): int
    {
        $this->key($key);
        $reason = trim($reason);
        $this->date($date);
        if ($paymentId <= 0 || mb_strlen($reason) < 3 || mb_strlen($reason) > 250) {
            throw new InvalidArgumentException('invalid_reversal');
        }
        $signature = $this->signature(['reverse', $id, $paymentId, $date, $drawer, $reason, $employee]);

        return $this->transaction(function () use ($id, $paymentId, $date, $drawer, $reason, $employee, $key, $signature): int {
            $invoice = $this->invoiceLock($id);
            $replay = $this->replay($id, $key, $signature);
            if ($replay !== null) {
                return $replay;
            }
            $original = $this->db->table($this->table)->where('invoice_id', $id)->where('payment_id', $paymentId)
                ->where('reversal_of_id', null)->get()->getRowArray();
            if ($original === null || $this->db->table($this->table)->where('reversal_of_id', $paymentId)->countAllResults() > 0) {
                throw new DomainException('already_reversed_or_missing');
            }
            $now = $this->postingDate($date, $invoice);
            if ($date < $original['payment_date']) {
                throw new InvalidArgumentException('invalid_date');
            }
            $shift = $this->paymentShift($original['payment_method'], $original['payment_currency'], $drawer, $date, $now, $employee);
            $cashup = $shift ? null : $this->drawer($original['payment_method'], $original['payment_currency'], $drawer, $date, $now);
            $allocation = array_intersect_key($original, array_flip([
                'invoice_id', 'invoice_amount', 'payment_currency', 'payment_amount', 'actual_yer_amount',
                'historical_yer_amount', 'payment_method', 'reference',
            ]));

            $payment = $this->insertRow($allocation + [
                'payment_date' => $date, 'cash_up_id' => $cashup, 'employee_id' => $employee,
                'recorded_at' => $now, 'request_key' => $key, 'request_signature' => $signature,
                'reversal_of_id' => $paymentId, 'reason' => $reason,
            ]);
            if ($shift) {
                (new CashDrawer($this->db))->record($shift, $employee, 'supplier_reversal', 'cash',
                    $original['actual_yer_amount'], $payment, $reason);
            }
            return $payment;

        });
    }

    public function paymentInput(array $input): array
    {
        $value = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $method = $value('payment_method');
        $drawer = $value('cash_up_id');
        $reference = $value('reference');
        if (!in_array($method, ['cash', 'bank'], true) || ($drawer !== '' && !ctype_digit($drawer))
            || $reference === '' || mb_strlen($reference) > 160) {
            throw new InvalidArgumentException('invalid_payment');
        }
        $currency = PurchaseFx::currency($value('payment_currency'));
        $paid = $this->amount($value('payment_amount'));

        return [
            'payment_date' => $this->date($value('payment_date')),
            'invoice_amount' => $this->amount($value('invoice_amount')),
            'payment_currency' => $currency,
            'payment_amount' => $paid,
            'actual_yer_amount' => $currency === 'YER' ? $paid : $this->amount($value('actual_yer_amount')),
            'payment_method' => $method, 'cash_up_id' => (int) $drawer, 'reference' => $reference,
        ];
    }

    private function appendPayment(array $invoice, array $p, int $employee, string $key, string $signature): int
    {
        $id = (int) $invoice['invoice_id'];
        $now = $this->postingDate($p['payment_date'], $invoice);
        $terms = $this->terms($id);
        if ($terms === null || $p['payment_date'] < substr($terms['recorded_at'], 0, 10)) {
            throw new InvalidArgumentException('invalid_date');
        }
        $currency = $invoice['currency_code'];
        if ($p['payment_currency'] !== 'YER' && $p['payment_currency'] !== $currency) {
            throw new DomainException('unsupported_cross_currency');
        }
        if ($p['payment_currency'] === $currency && bccomp($p['invoice_amount'], $p['payment_amount'], 4) !== 0) {
            throw new DomainException('same_currency_amount_mismatch');
        }
        [$remaining, $remainingBase] = self::balances($invoice, $this->paymentHistory($id));
        $historical = self::historicalAllocation(
            $p['invoice_amount'], $invoice['invoice_total'], $invoice['historical_yer_total'], $remaining, $remainingBase
        );
        $shift = $this->paymentShift($p['payment_method'], $p['payment_currency'], $p['cash_up_id'], $p['payment_date'], $now, $employee);
        $p['cash_up_id'] = $shift ? null : $this->drawer($p['payment_method'], $p['payment_currency'], $p['cash_up_id'], $p['payment_date'], $now);
        // Native YER drawer records two fractional digits; do not silently truncate physical cash.
        if (($shift || $p['cash_up_id'] !== null) && (bccomp($p['actual_yer_amount'], bcadd($p['actual_yer_amount'], '0', 2), 4) !== 0
            || bccomp($p['actual_yer_amount'], '9999999999999.99', 4) > 0)) {
            throw new InvalidArgumentException('invalid_drawer_amount');
        }

        $payment = $this->insertRow($p + [
            'invoice_id' => $id, 'historical_yer_amount' => $historical,
            'employee_id' => $employee, 'recorded_at' => $now,
            'request_key' => $key, 'request_signature' => $signature,
            'reversal_of_id' => null, 'reason' => '',
        ]);
        if ($shift) {
            (new CashDrawer($this->db))->record($shift, $employee, 'supplier', 'cash',
                bcsub('0', $p['actual_yer_amount'], 4), $payment, $p['reference']);
        }
        return $payment;
    }

    private function paymentShift(string $method, string $currency, int $legacyId, string $date, string $now, int $actor): ?array
    {
        if ($method !== 'cash') {
            return null;
        }
        $shift = (new CashDrawer($this->db))->resolve($actor, 'withdraw');
        if ($shift && ($legacyId !== 0 || $currency !== 'YER' || $date !== substr($now, 0, 10)
            || (config(\Config\OSPOS::class)->settings['currency_code'] ?? null) !== 'YER')) {
            throw new DomainException('invalid_drawer');
        }
        return $shift;
    }

    private function drawer(string $method, string $currency, int $id, string $date, string $now): ?int
    {
        if ($method === 'bank') {
            if ($id !== 0) {
                throw new InvalidArgumentException('invalid_drawer');
            }

            return null;
        }
        if ($method !== 'cash' || $currency !== 'YER' || (config(\Config\OSPOS::class)->settings['currency_code'] ?? null) !== 'YER'
            || $id <= 0 || $date !== substr($now, 0, 10)) {
            throw new DomainException('invalid_drawer');
        }
        $cash = $this->locked('cash_up', ['cashup_id' => $id]);
        if ($cash === null || (int) $cash['deleted'] !== 0 || $cash['open_date'] === null
            || substr($cash['open_date'], 0, 10) !== $date || $cash['open_date'] > $now
            || ($cash['close_date'] !== null && $cash['close_date'] !== $cash['open_date'])) {
            throw new DomainException('drawer_closed');
        }
        foreach (['cash', 'due', 'card', 'check'] as $type) {
            if (bccomp($cash['closed_amount_' . $type], '0', 2) !== 0) {
                throw new DomainException('drawer_closed');
            }
        }

        return $id;
    }

    private function invoiceLock(int $id): array
    {
        $invoice = $this->locked('purchase_currency_invoices', ['invoice_id' => $id]);
        if ($invoice === null || $invoice['status'] !== 'posted' || bccomp($invoice['invoice_total'], '0', 4) <= 0) {
            throw new DomainException('invoice_not_posted');
        }

        return $invoice;
    }

    private function terms(int $id): ?array
    {
        return $this->db->table('purchase_supplier_terms')->where('invoice_id', $id)->get()->getRowArray();
    }

    private function locked(string $table, array $where): ?array
    {
        $sql = $this->db->table($table)->where($where)->getCompiledSelect();

        return $this->db->query($sql . ' FOR UPDATE')->getRowArray();
    }

    private function postingDate(string $date, array $invoice): string
    {
        $sql = $this->db->table('inventory_history_window')->where('id', 1)->getCompiledSelect();
        $window = $this->db->query($sql . ' LOCK IN SHARE MODE')->getRowArray();
        $now = date('Y-m-d H:i:s');
        if ($date < $invoice['invoice_date'] || $date > substr($now, 0, 10)) {
            throw new InvalidArgumentException('invalid_date');
        }
        if ($window === null || ($window['closed_through'] !== null && $date <= $window['closed_through'])
            || ($window['open_from'] !== null && $date < $window['open_from'])) {
            throw new DomainException('closed_period');
        }

        return $now;
    }

    private function replay(int $id, string $key, string $signature): ?int
    {
        $row = $this->db->table($this->table)->where('invoice_id', $id)->where('request_key', $key)->get()->getRowArray();
        if ($row === null) {
            return null;
        }
        if (!hash_equals($row['request_signature'], $signature)) {
            throw new DomainException('key_reused');
        }

        return (int) $row['payment_id'];
    }

    private function insertRow(array $record): int
    {
        if (!$this->db->table($this->table)->insert($record)) {
            throw new RuntimeException('Cannot append supplier payment.');
        }

        return (int) $this->db->insertID();
    }

    private function transaction(callable $body): int
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Cannot begin supplier payable transaction.');
        }
        try {
            $id = $body();
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Cannot commit supplier payable transaction.');
            }

            return $id;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    private function amount(string $raw): string
    {
        $raw = strtr($raw, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.']);
        if (preg_match('/\A[0-9]{1,15}(?:\.[0-9]{1,4})?\z/', $raw) !== 1 || bccomp($raw, '0', 4) <= 0) {
            throw new InvalidArgumentException('invalid_payment');
        }

        return bcadd($raw, '0', 4);
    }

    private function date(string $value): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('invalid_date');
        }

        return $value;
    }

    private function key(string $key): void
    {
        if (preg_match('/\A[0-9a-f]{32,64}\z/', $key) !== 1) {
            throw new InvalidArgumentException('invalid_payment');
        }
    }

    private function signature(array $input): string
    {
        return hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    }

    /** Caller holds the canonical invoice row lock shared by all settlement operations. */
    public function hasUnreversedPayment(int $id): bool
    {
        $p = $this->db->prefixTable($this->table);

        return $this->db->query("SELECT p.payment_id FROM `$p` p
            LEFT JOIN `$p` r ON r.reversal_of_id = p.payment_id
            WHERE p.invoice_id = ? AND p.reversal_of_id IS NULL AND r.payment_id IS NULL
            LIMIT 1 LOCK IN SHARE MODE", [$id])->getNumRows() > 0;
    }


    /** Revision and outflow are read together to keep a cash-close form consistent. */
    public function drawerMovements(int $id): array
    {
        $row = $this->db->table($this->table)
            ->select('COUNT(*) AS revision, MAX(recorded_at) AS last_at, COALESCE(SUM(CASE WHEN reversal_of_id IS NULL THEN actual_yer_amount ELSE -actual_yer_amount END), 0) AS total', false)
            ->where('cash_up_id', $id)->get()->getRowArray();

        return ['revision' => (int) $row['revision'], 'last_at' => $row['last_at'], 'total' => (string) $row['total']];
    }
}
