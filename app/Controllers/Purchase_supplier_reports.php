<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\PurchaseSupplierReport;
use App\Libraries\FinancialPrint;
use Config\OSPOS;
use InvalidArgumentException;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DateTimeZone;
use OverflowException;

final class Purchase_supplier_reports extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('receivings');
    }

    public function getIndex(): ResponseInterface
    {
        return $this->render('screen');
    }

    public function getPrint(): ResponseInterface
    {
        return $this->render('print');
    }

    public function getExport(): ResponseInterface
    {
        return $this->render('export');
    }

    private function render(string $mode): ResponseInterface
    {
        $employee = (int) $this->session->get('person_id');
        if (!$this->employee->isAdmin($employee) && !$this->employee->has_grant(PurchaseSupplierReport::PERMISSION, $employee)) {
            return $this->response->setStatusCode(403);
        }
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $from = $this->request->getGet('from') ?? date('Y-m-01');
        $through = $this->request->getGet('through') ?? date('Y-m-d');
        $supplier = $this->request->getGet('supplier_id') ?? '';
        $currency = $this->request->getGet('currency') ?? '';
        if (!self::date($from) || !self::date($through) || $from > $through || $through > date('Y-m-d')
            || !is_string($supplier) || ($supplier !== '' && preg_match('/\A[1-9][0-9]{0,9}\z/', $supplier) !== 1)
            || !in_array($currency, ['', 'YER', 'SAR', 'USD'], true)) {
            return $this->response->setStatusCode(422)->setBody(lang('PurchaseSupplierReports.invalid'));
        }
        $cashAccess = $this->employee->has_module_grant('cashups', $employee);
        $sections = ['balances', 'activity', 'aging_totals', 'aging'];
        if ($cashAccess) {
            $sections[] = 'drawer';
        }
        $tab = $mode === 'screen' ? $this->request->getGet('tab') : null;
        if ($tab === 'drawer' && !$cashAccess) {
            return $this->response->setStatusCode(403);
        }
        $activeSection = in_array($tab, $sections, true) ? $tab : 'balances';
        try {
            $result = model(PurchaseSupplierReport::class)->statement($from, $through, $supplier === '' ? null : (int) $supplier, $currency, $cashAccess);
        } catch (OverflowException) {
            return $this->response->setStatusCode(422)->setBody(lang('PurchaseSupplierReports.limit'));
        }
        $query = ['from' => $from, 'through' => $through, 'supplier_id' => $supplier, 'currency' => $currency];
        if ($mode === 'export') {
            return $this->csv($result, $query);
        }
        $nativeReport = null;
        if ($mode === 'print') {
            $scope = $this->request->getGet('scope') ?? 'all';
            if ($scope === 'drawer' && !$cashAccess) return $this->response->setStatusCode(403);
            if (!is_string($scope) || ($scope !== 'all' && !in_array($scope,$sections,true))) {
                return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
            }
            $search = $this->request->getGet('local_search') ?? '';
            $sort = $this->request->getGet('local_sort') ?? '';
            $order = $this->request->getGet('local_order') ?? 'asc';
            if (!is_string($search) || mb_strlen($search)>200 || !is_string($sort) || !in_array($order,['asc','desc'],true)) {
                return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
            }
            try {
                $nativeReport = FinancialPrint::supplier(config(OSPOS::class)->settings,$result,$query,$sections,$scope,
                    $this->request->getGet('columns'),$search,$sort,$order);
            } catch (InvalidArgumentException|OverflowException $error) {
                return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label($error instanceof OverflowException?'limit':'invalid')]);
            }
            if ($this->request->getGet('format') === 'pdf-data') return $this->response->setJSON($nativeReport);
            if ($scope !== 'all') $activeSection=$scope;
        }
        $suppliers = db_connect()->table('suppliers')->select('person_id,company_name')->orderBy('company_name')->get(2000)->getResultArray();

        return $this->response->setBody(view('receivings/purchase_supplier_reports', $result + [
            'filters' => $query, 'print' => $mode === 'print', 'can_drawer' => $cashAccess, 'nativeReport'=>$nativeReport, 'printScope'=>$scope ?? 'all',
            'suppliers' => $suppliers, 'sections' => $sections, 'activeSection' => $activeSection, 'query' => http_build_query($query, '', '&', PHP_QUERY_RFC3986),
        ]));
    }

    private static function date(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value && $value >= '1970-01-01';
    }

    private function csv(array $data, array $filters): ResponseInterface
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            return $this->response->setStatusCode(503);
        }
        fwrite($stream, "\xEF\xBB\xBF");
        // Strings originating outside the system must not become spreadsheet formulas.
        $safe = static fn (?string $value): string => preg_match('/\A[\p{Z}\p{C}]*[=+@-]|\A[\t\r\n]/u', $value ?? '') === 1 ? "'" . $value : ($value ?? '');
        $write = static function (array $row) use ($stream): void {
            fputcsv($stream, $row, ',', '"', '');
        };
        $write(['section','period_from','period_through','date','supplier','invoice_id','invoice_reference','kind','currency','opening','movement',
            'closing','historical_yer','actual_yer','realized_loss_yer','due_date','aging_bucket','estimate_yer','estimated_loss_yer','drawer','cash_out_yer',
            'cash_returned_yer','cash_net_yer','opening_yer','movement_yer','payment_id','reversal_of_id','payment_reference','payment_currency','payment_amount',
            'estimate_rate_yer','estimate_rate_id','invoice_date','liability_recognized_date']);
        $row = static function (array $fields) use ($write, $filters): void {
            $values = array_fill(0, 34, '');
            $values[1] = $filters['from'];
            $values[2] = $filters['through'];
            foreach ($fields as $key => $value) {
                $values[$key] = $value;
            }
            $write($values);
        };
        foreach ($data['totals'] as $t) {
            $row([0=>'balances',4=>$safe($t['supplier']),8=>$t['currency'],9=>$t['opening'],10=>$t['movement'],11=>$t['closing'],
                12=>$t['closing_yer'],13=>$t['payments_yer'],14=>$t['realized'],23=>$t['opening_yer'],24=>$t['movement_yer']]);
        }
        foreach ($data['activity'] as $a) {
            $row([0=>'activity',3=>$a['date'],4=>$safe($a['supplier']),5=>$a['invoice_id'],6=>$safe($a['reference']),7=>$a['kind'],
                8=>$a['currency'],10=>$a['amount'],12=>$a['historical_yer'],13=>$a['actual_yer'],14=>$a['realized'],
                25=>$a['payment_id']??null,26=>$a['reversal_of_id']??null,27=>$safe($a['payment_reference']??null),
                28=>$a['payment_currency']??null,29=>$a['payment_amount']??null,32=>$a['invoice_date'],
                33=>$a['kind'] === 'invoice' ? $a['date'] : null]);
        }
        foreach ($data['aging'] as $a) {
            $row([0=>'aging',3=>$a['invoice_date'],4=>$safe($a['supplier']),5=>$a['invoice_id'],6=>$safe($a['reference']),8=>$a['currency'],
                11=>$a['open'],12=>$a['open_yer'],15=>$a['due_date'],16=>$a['bucket'],17=>$a['estimate_yer'],18=>$a['unrealized'],
                30=>$a['estimate_rate'],31=>$a['estimate_rate_id'],32=>$a['invoice_date'],33=>$a['recognized_date']]);
        }
        foreach ($data['cash'] as $cash) {
            $row([0=>'drawer',8=>'YER',19=>$cash['cashup_id'],20=>$cash['out'],21=>$cash['returned'],22=>$cash['net']]);
        }
        foreach ($data['cash_excluded'] as $code => $amount) {
            $row([0=>'cash_outside_drawer',28=>$code,29=>$amount]);
        }
        rewind($stream);
        $body = stream_get_contents($stream);
        fclose($stream);

        return $this->response->setHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->setHeader('X-Content-Type-Options', 'nosniff')->setHeader('Content-Disposition', 'attachment; filename="supplier-statement.csv"')
            ->setBody($body === false ? '' : $body);
    }
}
