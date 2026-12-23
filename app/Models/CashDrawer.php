<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\SaleTenderPolicy;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use RuntimeException;
use Throwable;

final class CashDrawer
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function enabled(): bool
    {
        return $this->db->tableExists('pos_cash_drawer_settings')
            && (int) $this->db->table('pos_cash_drawer_settings')->where('id', 1)->get()->getRowArray()['active'] === 1;
    }

    public function configure(int $id, string $name, ?int $employee, bool $sale, bool $withdraw): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException('invalid');
        }
        $this->atomic(function () use ($id, $name, $employee, $sale, $withdraw): void {
            $settings = $this->locked('pos_cash_drawer_settings', 'id', 1);
            $existing = $id ? $this->locked('pos_cash_drawers', 'id', $id) : null;
            $drawers = $this->db->table('pos_cash_drawers');
            if ($id && !$existing) {
                throw new DomainException('not_found');
            }
            if ($employee !== null && !$this->db->table('employees')->where(['person_id' => $employee, 'deleted' => 0])->countAllResults()) {
                throw new DomainException('invalid');
            }
            if ($drawers->where('id !=', $id)->groupStart()->where('name', $name)
                ->orWhere('employee_id', $employee ?? 0)->groupEnd()->countAllResults()) {
                throw new DomainException('duplicate_drawer');
            }
            if ($existing && (int) $existing['employee_id'] !== (int) $employee && $this->openShift($id)) {
                throw new DomainException('assignment_open');
            }
            $values = ['name' => $name, 'employee_id' => $employee];
            if ($id === 0) {
                $this->write($drawers->insert($values));
                $id = (int) $this->db->insertID();
            } else {
                $this->write($drawers->where('id', $id)->update($values));
            }
            $updates = ['active' => 1];
            foreach (['sale' => $sale, 'withdraw' => $withdraw] as $key => $selected) {
                $column = $key . '_drawer_id';
                if ($selected || (int) $settings[$column] === $id) {
                    $updates[$column] = $selected ? $id : null;
                }
            }
            $this->write($this->db->table('pos_cash_drawer_settings')->where('id', 1)->update($updates));
        });
    }

    public function open(int $id, int $actor, bool $manager, string $amount): int
    {
        $amount = self::money($amount);
        return $this->atomic(function () use ($id, $actor, $manager, $amount): int {
            $drawer = $this->locked('pos_cash_drawers', 'id', $id);
            $this->requireAccess($drawer, $actor, $manager, 'employee_id');
            if ($this->openShift($id)) {
                throw new DomainException('already_open');
            }
            $this->write($this->db->table('pos_cash_shifts')->insert([
                'drawer_id' => $id, 'open_drawer_id' => $id, 'drawer_name' => $drawer['name'],
                'assigned_employee_id' => $drawer['employee_id'], 'opened_at' => date('Y-m-d H:i:s'),
                'opened_by_id' => $actor, 'opened_by' => $this->actorName($actor), 'opening_cash' => $amount,
            ]));
            return (int) $this->db->insertID();
        });
    }

    public function recordManual(int $id, int $actor, bool $manager, string $kind, string $value, string $note, string $key): void
    {
        $value = self::money($value);
        $note = trim($note);
        if (!in_array($kind, ['deposit', 'withdraw'], true) || bccomp($value, '0', 4) <= 0
            || $note === '' || mb_strlen($note) > 240 || !preg_match('/\A[0-9a-f]{32}\z/', $key)) {
            throw new DomainException('invalid');
        }
        $this->atomic(function () use ($id, $actor, $manager, $kind, $value, $note, $key): void {
            $shift = $id ? $this->lockShift($id, $actor, $manager, false) : $this->resolve($actor, 'withdraw');
            if (!$shift) {
                throw new DomainException('shift_required');
            }
            $prior = $this->db->table('pos_cash_movements')->where('operation_key', $key)->get()->getRowArray();
            $amount = $kind === 'withdraw' ? bcsub('0', $value, 4) : $value;
            if ($prior) {
                if ((int) $prior['shift_id'] !== (int) $shift['id'] || (int) $prior['actor_id'] !== $actor
                    || $prior['kind'] !== $kind || $prior['note'] !== $note || bccomp($prior['amount'], $amount, 4) !== 0) {
                    throw new DomainException('stale');
                }
                return;
            }
            if ($shift['closed_at'] !== null) {
                throw new DomainException('shift_required');
            }
            if ($kind === 'withdraw' && bccomp($this->totals($shift, true)['cash'], $value, 4) < 0) {
                throw new DomainException('insufficient');
            }
            $this->record($shift, $actor, $kind, 'cash', $amount, null, $note, $key);
        });
    }

    public function close(int $id, int $actor, bool $manager, int $version, string $cash, string $bank, string $check, string $note): void
    {
        $cash = self::money($cash);
        $bank = $bank === '' ? null : self::money($bank, true);
        $check = $check === '' ? null : self::money($check, true);
        $note = trim($note);
        if (mb_strlen($note) > 240) {
            throw new DomainException('invalid');
        }
        $this->atomic(function () use ($id, $actor, $manager, $version, $cash, $bank, $check, $note): void {
            $shift = $this->lockShift($id, $actor, $manager);
            if ((int) $shift['version'] !== $version) {
                throw new DomainException('stale');
            }
            $expected = $this->totals($shift, true);
            if ((bccomp($expected['cash'], $cash, 4) !== 0
                || ($bank !== null && bccomp($expected['bank'], $bank, 4) !== 0)
                || ($check !== null && bccomp($expected['check'], $check, 4) !== 0)) && $note === '') {
                throw new DomainException('difference_note');
            }
            $this->write($this->db->table('pos_cash_shifts')->where('id', $id)->update([
                'open_drawer_id' => null, 'closed_by_id' => $actor, 'closed_at' => date('Y-m-d H:i:s'),
                'closed_by' => $this->actorName($actor), 'note' => $note,
                'expected_cash' => $expected['cash'], 'counted_cash' => $cash,
                'expected_bank' => $expected['bank'], 'counted_bank' => $bank,
                'expected_check' => $expected['check'], 'counted_check' => $check,
            ]));
        });
    }

    /** Caller owns the transaction shared with the source operation. */
    public function resolve(int $actor, string $purpose = 'sale'): ?array
    {
        if (!$this->db->tableExists('pos_cash_drawer_settings')) {
            return null;
        }
        $settingsQuery = $this->db->table('pos_cash_drawer_settings')->where('id', 1)->getCompiledSelect();
        $settings = $this->db->query($settingsQuery . ' LOCK IN SHARE MODE')->getRowArray();
        if (!(int) $settings['active']) {
            return null;
        }
        $manager = model(Employee::class)->isAdmin($actor);
        if ($manager) {
            $field = $purpose === 'withdraw' ? 'withdraw_drawer_id' : 'sale_drawer_id';
            $id = (int) $settings[$field];
            $drawer = $id ? $this->locked('pos_cash_drawers', 'id', $id) : null;
        } else {
            $drawer = $this->locked('pos_cash_drawers', 'employee_id', $actor);
        }
        $shift = $drawer ? $this->openShift((int) $drawer['id']) : null;
        if (!$shift) {
            throw new DomainException('shift_required');
        }
        return $shift;
    }

    public function record(array $shift, int $actor, string $kind, string $channel, string $amount, ?int $source, string $note = '', ?string $key = null): void
    {
        if (bccomp($amount, '0', 4) === 0) {
            return;
        }
        $this->write($this->db->table('pos_cash_movements')->insert([
            'shift_id' => $shift['id'], 'actor_id' => $actor, 'actor_name' => $this->actorName($actor),
            'occurred_at' => date('Y-m-d H:i:s'), 'amount' => $amount,
            'kind' => $kind, 'channel' => $channel, 'source_id' => $source, 'note' => $note, 'operation_key' => $key,
        ]));
        $this->write($this->db->table('pos_cash_shifts')->where('id', $shift['id'])->where('closed_at', null)
            ->set('version', 'version + 1', false)->update());
        if ($this->db->affectedRows() !== 1) {
            throw new DomainException('shift_required');
        }
    }

    public function recordSale(array $shift, int $actor, int $sale, array $payments, ?string $debt, bool $isReturn): void
    {
        $this->write($this->db->table('pos_cash_shift_sales')->insert(['sale_id' => $sale, 'shift_id' => $shift['id']]));
        $totals = [];
        $channels = [lang('Sales.cash') => 'cash', lang('Sales.check') => 'check',
            lang('Sales.bank_transfer') => 'bank', lang('Sales.wallet') => 'bank',
            lang('Sales.credit') => 'bank', lang('Sales.debit') => 'bank'];
        foreach (['en', 'ar-EG', 'ar-LB'] as $locale) {
            foreach (['cash'=>'cash', 'check'=>'check', 'credit'=>'bank', 'debit'=>'bank'] as $type => $channel) {
                $channels[lang('Sales.' . $type, [], $locale)] = $channel;
            }
        }
        foreach (SaleTenderPolicy::bankTypes() as $type) {
            $channels[$type] = 'bank';
        }
        $nonDrawer = [lang('Sales.giftcard'), lang('Sales.rewards'), lang('Sales.due')];
        foreach ($payments as $payment) {
            if ((int) $payment['cash_adjustment'] !== 0) {
                continue;
            }
            $type = explode(':', $payment['payment_type'], 2)[0];
            $channel = $channels[$type] ?? null;
            $net = bcsub((string) $payment['payment_amount'], (string) $payment['cash_refund'], 4);
            if ($channel !== null) {
                $totals[$channel] = bcadd($totals[$channel] ?? '0', $net, 4);
            } elseif (!in_array($type, $nonDrawer, true) && bccomp($net, '0', 4) !== 0) {
                $totals['other'] = bcadd($totals['other'] ?? '0', $net, 4);
            }
        }
        foreach ($totals as $channel => $value) {
            $this->record($shift, $actor, $isReturn ? 'return' : 'sale', $channel, $value, $sale);
        }
        if ($debt !== null) {
            $this->record($shift, $actor, 'sale', 'debt', $debt, $sale);
        }
    }

    public function wasRecorded(int $sale): bool
    {
        return $this->db->tableExists('pos_cash_shift_sales')
            && $this->db->table('pos_cash_shift_sales')->where('sale_id', $sale)->countAllResults() > 0;
    }

    public function hasExpense(array $ids): bool
    {
        return $ids !== [] && $this->db->tableExists('pos_cash_movements')
            && $this->db->table('pos_cash_movements')->where('kind', 'expense')
                ->whereIn('source_id', $ids)->countAllResults() > 0;
    }

    public function drawers(int $actor, bool $manager): array
    {
        $settings = $this->db->table('pos_cash_drawer_settings')->where('id', 1)->get()->getRowArray();
        $builder = $this->db->table('pos_cash_drawers d')->select('d.*, s.id AS shift_id, s.opened_at, s.opening_cash, s.opened_by')
            ->join('pos_cash_shifts s', 's.open_drawer_id = d.id', 'left')->orderBy('d.name');
        if (!$manager) {
            $builder->where('d.employee_id', $actor);
        }
        return array_map(static fn (array $row): array => $row + [
            'sale_default' => (int) $row['id'] === (int) $settings['sale_drawer_id'],
            'withdraw_default' => (int) $row['id'] === (int) $settings['withdraw_drawer_id'],
        ], $builder->get()->getResultArray());
    }

    public function history(int $actor, bool $manager, int $before = 0, int $limit = 51): array
    {
        $builder = $this->db->table('pos_cash_shifts')->orderBy('id', 'DESC');
        if (!$manager) {
            $builder->where('assigned_employee_id', $actor);
        }
        if ($before > 0) {
            $builder->where('id <', $before);
        }
        return $builder->get(max(1, min(5001, $limit)))->getResultArray();
    }

    public function detail(int $id, int $actor, bool $manager): ?array
    {
        $shift = $this->db->table('pos_cash_shifts')->where('id', $id)->get()->getRowArray();
        if (!$shift || (!$manager && (int) $shift['assigned_employee_id'] !== $actor)) {
            return null;
        }
        return $shift;
    }

    public function totals(array $shift, bool $locking = false): array
    {
        $builder = $this->db->table('pos_cash_movements')->select('kind, channel')->where('shift_id', $shift['id']);
        // The shift lock serializes posting and close. Use a current read rather than any earlier consistent snapshot.
        $rows = $locking
            ? $this->db->query($builder->select('amount')->getCompiledSelect() . ' FOR UPDATE')->getResultArray()
            : $builder->selectSum('amount')->groupBy(['kind', 'channel'])->get()->getResultArray();
        return self::totalsFromMovements($shift, $rows);
    }

    /** Aggregate the exact rows used by a full document, so an active shift's
     * movements and printed totals cannot disagree across successive reads. */
    public static function totalsFromMovements(array $shift, array $rows): array
    {
        $values = ['cash' => $shift['opening_cash'], 'bank' => '0', 'check' => '0', 'debt' => '0',
            'cash_sales' => '0', 'cash_collections' => '0', 'deposits' => '0', 'withdrawals' => '0',
            'cash_expenses' => '0', 'bank_expenses' => '0', 'check_expenses' => '0', 'other_expenses' => '0',
            'supplier_cash' => '0', 'debt_returns' => '0', 'other' => '0', 'debt_collections' => '0'];
        foreach ($rows as $row) {
            $channel = $row['channel'];
            if ($row['kind'] === 'collection') {
                $values['debt_collections'] = bcadd($values['debt_collections'], $row['amount'], 4);
            }
            if (!($channel === 'debt' && $row['kind'] === 'return')) {
                $values[$channel] = bcadd($values[$channel], $row['amount'], 4);
            }
            $key = match ($row['kind'] . ':' . $channel) {
                'sale:cash', 'return:cash' => 'cash_sales',
                'return:debt' => 'debt_returns',
                'collection:cash' => 'cash_collections',
                'deposit:cash' => 'deposits',
                'withdraw:cash' => 'withdrawals',
                'expense:cash' => 'cash_expenses',
                'expense:bank' => 'bank_expenses',
                'expense:check' => 'check_expenses',
                'expense:other' => 'other_expenses',
                'supplier:cash', 'supplier_reversal:cash' => 'supplier_cash',
                default => null,
            };
            if ($key !== null) {
                $values[$key] = bcadd($values[$key], $row['amount'], 4);
            }
        }
        return $values;
    }

    public function movements(int $id, int $before = 0, int $limit = 101): array
    {
        $builder = $this->db->table('pos_cash_movements')->where('shift_id', $id)->orderBy('id', 'DESC');
        if ($before > 0) {
            $builder->where('id <', $before);
        }
        return $builder->get(max(1, min(5001, $limit)))->getResultArray();
    }

    private function lockShift(int $id, int $actor, bool $manager, bool $open = true): array
    {
        $row = $this->detail($id, $actor, $manager);
        $this->requireAccess($row, $actor, $manager, 'assigned_employee_id');
        $this->locked('pos_cash_drawers', 'id', (int) $row['drawer_id']);
        $shift = $this->locked('pos_cash_shifts', 'id', $id);
        if ($open && $shift['closed_at'] !== null) {
            throw new DomainException('shift_required');
        }
        return $shift;
    }

    private function requireAccess(?array $row, int $actor, bool $manager, string $column): void
    {
        if (!$row || (!$manager && (int) $row[$column] !== $actor)) {
            throw new DomainException('not_found');
        }
    }

    private function openShift(int $id): ?array
    {
        return $this->locked('pos_cash_shifts', 'open_drawer_id', $id);
    }

    private function locked(string $table, string $column, int $id): ?array
    {
        $query = $this->db->table($table)->where($column, $id)->getCompiledSelect();
        return $this->db->query($query . ' FOR UPDATE')->getRowArray();
    }

    private function actorName(int $actor): string
    {
        $row = $this->db->table('people')->select('first_name, last_name')->where('person_id', $actor)->get()->getRowArray();
        return mb_substr(trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')), 0, 100);
    }

    private static function money(string $amount, bool $signed = false): string
    {
        $amount = strtr(trim($amount), ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.']);
        if (!preg_match($signed ? '/\A-?[0-9]{1,13}(?:\.[0-9]{1,4})?\z/' : '/\A[0-9]{1,13}(?:\.[0-9]{1,4})?\z/', $amount)) {
            throw new DomainException('invalid');
        }
        return bcadd($amount, '0', 4);
    }

    private function write(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('Cash drawer database write failed.');
        }
    }

    private function atomic(callable $operation): mixed
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Cannot start cash drawer transaction.');
        }
        try {
            $result = $operation();
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Cannot commit cash drawer transaction.');
            }
            return $result;
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }
}
