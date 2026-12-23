<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\CashDrawer;
use App\Libraries\FinancialPrint;
use Config\OSPOS;
use App\Models\Employee;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use Throwable;

final class Cash_drawers extends Secure_Controller
{
    private CashDrawer $ledger;
    private int $actor;
    private bool $manager;

    public function __construct()
    {
        $this->actor = (int) session()->get('person_id');
        $employee = model(Employee::class);
        $this->manager = $employee->isAdmin($this->actor) && $employee->has_module_grant('office', $this->actor);
        parent::__construct($this->manager ? 'office' : ($employee->has_module_grant('sales', $this->actor) ? 'sales' : 'cashups'));
        $this->ledger = new CashDrawer(db_connect());
    }

    public function getIndex(): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!db_connect()->tableExists('pos_cash_shifts')) {
            return $this->response->setStatusCode(503)->setBody(esc(lang('CashDrawers.error_unavailable')));
        }
        $id = $this->number('shift', true);
        $detail = $id ? $this->ledger->detail($id, $this->actor, $this->manager) : null;
        if ($id && !$detail) {
            return $this->response->setStatusCode(404)->setBody(esc(lang('CashDrawers.error_not_found')));
        }
        // Show historical bookkeeping corrections separately from the immutable
        // counted/expected close snapshot; never add them to a current cash total.
        $historicalCorrections = [];
        if ($detail && $this->manager && $this->employee->has_grant('reports_sales', $this->actor)
            && db_connect()->tableExists('customer_collection_corrections')) {
            $historicalCorrections = db_connect()->table('customer_collection_corrections a')
                ->select('a.*, COALESCE(o.account_amount, o.amount) AS old_amount, COALESCE(n.account_amount, n.amount, 0) AS new_amount, o.channel AS old_channel, n.channel AS new_channel', false)
                ->join('customer_collection_receipts o', 'o.receipt_id=a.original_receipt_id')
                ->join('customer_collection_receipts n', 'n.receipt_id=a.replacement_receipt_id','left')
                ->where('a.original_shift_id',$id)->where('a.scope','historical')->orderBy('a.recorded_at','DESC')
                ->limit(FinancialPrint::LIMIT+1)->get()->getResultArray();
        }
        if ($this->request->getGet('format') === 'pdf-data') {
            $scope = $this->request->getGet('scope') ?? 'all';
            if (!in_array($scope,['all','summary'],true)) return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
            $settings = config(OSPOS::class)->settings;
            if ($detail) {
                $rows = $scope === 'all' ? $this->ledger->movements($id,0,FinancialPrint::LIMIT+1) : [];
                if (count($rows) + count($historicalCorrections) > FinancialPrint::LIMIT - 3) return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('limit')]);
                $totals = $scope === 'all' ? CashDrawer::totalsFromMovements($detail,$rows) : $this->ledger->totals($detail);
                return $this->response->setJSON(FinancialPrint::shift($settings,$detail,$totals,$rows,$scope,$historicalCorrections));
            }
            if ($this->request->getGet('tab') !== 'history') return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
            $history = $this->ledger->history($this->actor,$this->manager,0,FinancialPrint::LIMIT+1);
            if (count($history) > FinancialPrint::LIMIT) return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('limit')]);
            return $this->response->setJSON(FinancialPrint::drawerHistory($settings,$history));
        }
        $person = $this->employee->get_logged_in_employee_info();
        $employees = [$this->actor => trim($person->first_name . ' ' . $person->last_name)];
        if ($this->manager) {
            foreach ($this->employee->get_all()->getResultArray() as $row) {
                $employees[(int) $row['person_id']] = trim($row['first_name'] . ' ' . $row['last_name']);
            }
        }
        $history = $this->request->getGet('tab') === 'history'
            ? $this->ledger->history($this->actor, $this->manager, $this->number('before', true)) : [];
        $movements = $id ? $this->ledger->movements($id, $this->number('movement_before', true)) : [];
        return view('cash_drawers/workspace', [
            'manager' => $this->manager, 'employees' => $employees, 'detail' => $detail,
            'historicalCorrections' => $historicalCorrections,
            'drawers' => $this->ledger->drawers($this->actor, $this->manager),
            'history' => array_slice($history, 0, 50), 'nextHistory' => count($history) > 50 ? $history[49]['id'] : null,
            'totals' => $detail ? $this->ledger->totals($detail) : [],
            'movements' => array_slice($movements, 0, 100),
            'nextMovements' => count($movements) > 100 ? $movements[99]['id'] : null,
        ]);
    }

    public function postConfigure(): ResponseInterface
    {
        if (!$this->manager) {
            return $this->response->setStatusCode(403);
        }
        return $this->perform(function (): void {
            if (!$this->validNumber('drawer_id') || !$this->validNumber('employee_id')) {
                throw new DomainException('invalid');
            }
            $this->ledger->configure($this->number('drawer_id'), $this->field('name'), $this->number('employee_id') ?: null,
                $this->field('sale_default') === '1', $this->field('withdraw_default') === '1');
        }, 'saved');
    }

    public function postOpen(): ResponseInterface
    {
        return $this->perform(fn (): int => $this->ledger->open($this->number('drawer_id'), $this->actor,
            $this->manager, $this->field('opening_cash')), 'opened');
    }

    public function postMovement(): ResponseInterface
    {
        $id = $this->number('shift_id');
        if (!$this->validNumber('shift_id', false)) {
            return $this->response->setStatusCode(422)->setBody(esc(lang('CashDrawers.error_invalid')));
        }
        if ($id === 0 && !$this->manager) {
            return $this->response->setStatusCode(403);
        }
        return $this->perform(function () use ($id): void {
            $this->ledger->recordManual($id, $this->actor, $this->manager, $this->field('kind'),
                $this->field('amount'), $this->field('note'), $this->field('operation_key'));
        }, 'movement', $id);
    }

    public function postClose(): ResponseInterface
    {
        $id = $this->number('shift_id');
        return $this->perform(function () use ($id): void {
            $raw = $this->field('version');
            if (!ctype_digit($raw) || strlen($raw) > 17) {
                throw new DomainException('invalid');
            }
            $this->ledger->close($id, $this->actor, $this->manager, (int) $raw, $this->field('counted_cash'),
                $this->field('counted_bank'), $this->field('counted_check'), $this->field('note'));
        }, 'closed', $id);
    }

    private function perform(callable $change, string $notice, int $id = 0): ResponseInterface
    {
        try {
            $result = $change();
            $id = is_int($result) ? $result : $id;
            $this->session->setFlashdata('success', lang('CashDrawers.notice_' . $notice));
        } catch (DomainException $error) {
            if ($error->getMessage() === 'not_found') {
                return $this->response->setStatusCode(404)->setBody(esc(lang('CashDrawers.error_not_found')));
            }
            $this->session->setFlashdata('error', lang('CashDrawers.error_' . $error->getMessage()));
            $this->session->setFlashdata('cash_form_old', array_intersect_key($this->request->getPost(), array_flip([
                'drawer_id', 'name', 'employee_id', 'sale_default', 'withdraw_default', 'opening_cash',
                'counted_cash', 'counted_bank', 'counted_check', 'note', 'kind', 'amount', 'operation_key',
            ])));
            $this->session->setFlashdata('cash_form_error', $notice);
        } catch (Throwable $error) {
            log_message('error', 'Cash drawer operation failed: {type}', ['type' => $error::class]);
            $this->session->setFlashdata('error', lang('CashDrawers.error_unavailable'));
        }
        return redirect()->to(site_url('cash_drawers') . ($id ? '?shift=' . $id : ''))->setStatusCode(303);
    }

    private function field(string $key): string
    {
        $value = $this->request->getPost($key);
        return is_string($value) ? $value : '';
    }

    private function validNumber(string $key, bool $optional = true): bool
    {
        $field = $this->request->getPost($key);
        return ($optional && ($field === null || $field === ''))
            || (is_string($field) && ctype_digit($field) && strlen($field) <= 17);
    }

    private function number(string $key, bool $get = false): int
    {
        $value = $get ? $this->request->getGet($key) : $this->field($key);
        return is_string($value) && ctype_digit($value) && strlen($value) <= 17 ? (int) $value : 0;
    }
}
