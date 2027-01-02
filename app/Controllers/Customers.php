<?php

namespace App\Controllers;

use App\Libraries\SafeCsvUpload;

use App\Libraries\CollectionFollowupInput;
use App\Libraries\CustomerActivityReport;
use App\Libraries\CustomerStatementExport;
use App\Libraries\CustomerStatementPrint;
use App\Libraries\CustomerStatementFlat;
use App\Libraries\ReceivableDueDate;
use App\Libraries\TableExportPolicy;
use App\Libraries\GridDocument;
use App\Models\Customer;
use App\Models\Customer_activity;
use App\Models\Customer_collection_followup;
use App\Models\Customer_receivable;
use App\Models\Customer_receivable_due_change;
use App\Models\Customer_rewards;
use App\Models\Tax_code;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use Config\Services;
use DomainException;
use InvalidArgumentException;
use ZipArchive;

class Customers extends Persons
{
    private Customer_rewards $customer_rewards;
    private Customer $customer;
    private Tax_code $tax_code;
    private array $config;

    public function __construct()
    {
        parent::__construct('customers');

        $this->customer_rewards = model(Customer_rewards::class);
        $this->customer = model(Customer::class);
        $this->tax_code = model(Tax_code::class);
        $this->config = config(OSPOS::class)->settings;
    }

    public function getIndex(): string
    {
        $data['show_receivables']  = $this->canReadReceivables();
        $data['can_open_balances'] = $this->canOpenBalances();
        $data['table_headers']     = get_customer_manage_table_headers($data['show_receivables']);
        if ($data['show_receivables'] && env('POS_MODERN_UI', 'on') !== 'off') {
            $this->response->setHeader('Cache-Control', 'private, no-store');
            $summary                     = model(Customer_receivable::class)->agingOverview(date('Y-m-d'), '', 'all', 'overdue', 1);
            $data['people_debt_summary'] = array_intersect_key($summary, array_flip(['count', 'outstanding', 'overdue']));
        }

        return view('people/manage', $data);
    }

    public function getActivity(int $customerId): string|ResponseInterface
    {
        return $this->customerActivity($customerId);
    }

    /** Preserve old URLs and exports; all interactive activity now lives in the statement workspace. */
    private function customerActivity(int $customerId, ?string $workspaceKind = null): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!$this->canReadReceivables()) return $this->response->setStatusCode(403);
        if (!$this->customer->exists($customerId)) return $this->response->setStatusCode(404);
        $kind = $workspaceKind ?? $this->request->getGet('kind') ?? 'sales';
        $type = $this->request->getGet('type') ?? 'all';
        $channel = $this->request->getGet('channel') ?? 'all';
        $format = $this->request->getGet('format') ?? 'html';
        $search = $this->request->getGet('search') ?? '';
        $page = $this->request->getGet('page') ?? '1';
        $today = date('Y-m-d');
        try {
            $from = ReceivableDueDate::parse($this->request->getGet('from')) ?? '';
            $to = ReceivableDueDate::parse($this->request->getGet('to')) ?? '';
            $range = $this->request->getGet('range') ?? 'period';
            if ($workspaceKind !== null) {
                if ($range === 'all') {
                    $from = '';
                    $to = $today;
                } else {
                    $from = $from ?: date('Y-m-01');
                    $to = $to ?: $today;
                }
            }
            if (!in_array($range, ['period', 'all'], true)
                || ($workspaceKind !== null && $to > $today)
                || !in_array($type, ['all', 'paid', 'credit', 'mixed'], true)
                || !in_array($channel, ['all', 'cash', 'bank'], true)
                || !in_array($kind, ['sales', 'collections', 'returns', 'aging'], true)
                || !in_array($format, ['html', 'print', 'xlsx', 'csv', 'pdf-data'], true)
                || ($format === 'pdf-data' && ($workspaceKind === null || $this->request->getGet('scope') !== 'report'))
                || !is_string($page) || !ctype_digit($page) || (int) $page < 1 || (int) $page > 10000
                || !is_string($search) || mb_strlen($search) > 100 || ($from !== '' && $to !== '' && $from > $to)) {
                throw new InvalidArgumentException();
            }
        } catch (InvalidArgumentException) {
            return $this->response->setStatusCode(400)->setBody(CustomerActivityReport::label('invalid_filter'));
        }

        $page = (int) $page;
        $search = trim($search);
        $type = $kind === 'sales' ? $type : 'all';
        $channel = $kind === 'collections' ? $channel : 'all';
        $accountTab = match ($kind) {
            'collections' => 'collections',
            'aging' => 'aging',
            default => 'purchases',
        };
        $activityOptions = ['tab' => $accountTab];
        if ($accountTab === 'purchases') $activityOptions += ['view' => 'documents', 'kind' => $kind];
        $all = $workspaceKind !== null ? $range === 'all' : $from === '' && $to === '';
        $periodOptions = $all ? ['range' => 'all'] : ['from' => $from ?: '1000-01-01', 'to' => $to ?: $today];
        if ($workspaceKind === null && $format === 'html') {
            return redirect()->to(site_url('customers/statementPrint/' . $customerId) . '?' . http_build_query(
                $periodOptions + $activityOptions + compact('type', 'channel', 'search', 'page')
            ))->setHeader('Cache-Control','private, no-store');
        }
        $customer = $this->customer->getInfo($customerId);
        $canDocument = $this->employee->has_grant('sales', $this->session->get('person_id'));
        $xlsxEnabled = class_exists(ZipArchive::class);
        $csvEnabled = TableExportPolicy::showsExtraFormats();
        $print = $format === 'print';
        if ($format === 'csv' && !$csvEnabled) {
            return $this->response->setStatusCode(404);
        }
        if ($format === 'xlsx' && !$xlsxEnabled) {
            return $this->response->setStatusCode(503)->setBody(CustomerStatementExport::label('xlsx_unavailable'));
        }

        $limit = match ($format) {
            'html' => null,
            'print' => 500,
            default => CustomerStatementExport::MAX_MOVEMENTS,
        };
        $history = $kind === 'aging'
            ? model(Customer_receivable::class)->agingOverview($today, '', 'all', 'balance', 1, null, $customerId)
            : model(Customer_activity::class)->history($customerId, $kind, $from, $to, $search, $page, $type, $channel, $limit);
        if (!empty($history['over_limit'])) {
            return $this->response->setStatusCode(422)->setBody(CustomerActivityReport::label('report_limit'));
        }

        $currency = $this->config['currency_code'] ?? '';
        if ($format === 'xlsx' || $format === 'csv') {
            $rows = CustomerActivityReport::rows($kind, trim($customer->first_name . ' ' . $customer->last_name),
                $customerId, $currency, compact('from', 'to', 'search', 'channel', 'type', 'today'), $history);
            $bytes = $format === 'csv' ? CustomerStatementExport::csvRows($rows)
                : CustomerStatementExport::xlsxRows($rows, $this->usesRtlSheet());
            return $this->sendCustomerExport('customer-report-' . $customerId . '-' . $kind, $format, $bytes);
        }
        $data = compact('customerId', 'customer', 'kind', 'from', 'to', 'search', 'page', 'canDocument',
            'history', 'type', 'channel', 'today', 'currency', 'print', 'xlsxEnabled', 'csvEnabled',
            'accountTab', 'activityOptions', 'periodOptions', 'all');
        if ($format === 'pdf-data') {
            return $this->response->setJSON(CustomerStatementPrint::activityPayload($data, $this->config));
        }
        return view($print ? 'customers/activity' : 'customers/activity_workspace', $data);
    }

    public function getProfile(int $customerId): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!$this->customer->exists($customerId)) {
            return $this->response->setStatusCode(404);
        }
        $customer = $this->customer->getInfo($customerId);
        $canRead = $this->canReadReceivables();
        $summary = null;
        if ($canRead) {
            $statement = model(Customer_receivable::class)->statement($customerId);
            $summary = ['outstanding' => $statement['outstanding'], 'open_count' => 0, 'overdue' => '0.00'];
            $today = date('Y-m-d');
            foreach ($statement['invoices'] as $entry) {
                if (bccomp($entry['remaining'], '0', 2) > 0) {
                    ++$summary['open_count'];
                    if ($entry['due_date'] !== null && $entry['due_date'] < $today) {
                        $summary['overdue'] = bcadd($summary['overdue'], $entry['remaining'], 2);
                    }
                }
            }
        }

        return view('customers/profile', [
            'customer'        => $customer,
            'canRead'         => $canRead,
            'canOpenBalances' => (int) $customer->deleted === 0 && $this->canOpenBalances(),
            'canCollect'      => $canRead && $this->employee->has_grant('sales', $this->session->get('person_id')),
            'summary'         => $summary,
        ]);
    }

    public function getStatement(int $customerId): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!$this->canReadReceivables()) {
            return $this->response->setStatusCode(403);
        }
        if (!$this->customer->exists($customerId)) {
            return $this->response->setStatusCode(404);
        }

        $customer                  = $this->customer->getInfo($customerId);
        $data                      = model(Customer_receivable::class)->statement($customerId);
        $data['customer_name']     = $customer->first_name . ' ' . $customer->last_name;
        $data['can_open_balances'] = (int) $customer->deleted === 0 && $this->canOpenBalances();
        $data['can_edit_due_date'] = $this->canEditDueDate();
        $data['can_collect']       = $this->employee->has_grant('sales', $this->session->get('person_id'));
        if ($this->request->getGet('format') === 'json') {
            return $this->response->setJSON($data);
        }

        return view('customers/statement', $data + ['customer_id' => $customerId, 'collect_mode' => $this->request->getGet('collect') === '1']);
    }

    public function getStatementPrint(int $customerId): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!$this->canReadReceivables()) {
            return $this->response->setStatusCode(403);
        }
        if (!$this->customer->exists($customerId)) {
            return $this->response->setStatusCode(404);
        }

        $today = date('Y-m-d');
        $from = date('Y-m-01');
        $to = $today;
        $range = $this->request->getGet('range') ?? 'period';
        $format = $this->request->getGet('format') ?? 'html';
        $all = $range === 'all';
        $scope = $this->request->getGet('scope');
        $pdfData = $format === 'pdf-data';
        $requestedTab = $this->request->getGet('tab');
        if ($requestedTab !== null && !in_array($requestedTab, ['summary', 'purchases', 'collections', 'aging'], true)) {
            return $this->response->setStatusCode(400);
        }
        $accountTab = $requestedTab ?? ($this->request->getGet('items') === '1' ? 'purchases' : 'summary');
        $requestedView = $this->request->getGet('view');
        if ($requestedView !== null && ($accountTab !== 'purchases' || $requestedView !== 'documents')) {
            return $this->response->setStatusCode(400);
        }
        $documents = $accountTab === 'purchases' && $requestedView === 'documents';
        if (($accountTab === 'collections' || $accountTab === 'aging' || $documents) && (!$pdfData || $scope === 'report')) {
            $reportKind = $documents ? ($this->request->getGet('kind') ?? 'sales') : $accountTab;
            if ($documents && !in_array($reportKind, ['sales', 'returns'], true)) return $this->response->setStatusCode(400);
            return $this->customerActivity($customerId, $reportKind);
        }
        $itemized = $pdfData ? $scope !== 'ledger' : $accountTab === 'purchases';
        $layout = $this->queryString('layout') === 'table' || ($requestedTab === 'purchases' && $this->queryString('layout') !== 'invoices') ? 'table' : 'invoices';
        $splitWorkspace = $requestedTab !== null || ($format === 'html' && $this->request->getGet('items') === null);
        $purchaseSummary = null;
        $summaryMode = $splitWorkspace && $accountTab === 'summary' && !$itemized;
        $flatMode = $itemized && ($pdfData || $layout === 'table');
        $flat = null;
        $columnInput = $this->request->getGet('columns');
        $columnSelection = is_array($columnInput) ? implode(',', array_filter($columnInput, 'is_string')) : $this->queryString('columns');
        $columns = CustomerStatementFlat::columns($columnSelection);
        $search = mb_substr(trim($this->queryString('q')), 0, 100);
        $sort = $this->queryString('sort') ?: 'date';
        if (!in_array($sort, CustomerStatementFlat::FIELDS, true)) $sort = 'date';
        $direction = $this->queryString('direction') === 'desc' ? 'desc' : 'asc';
        $page = max(1, (int) $this->queryString('page'));
        $receiptPage = max(1, (int) $this->queryString('receipt_page'));
        $ledgerPage = max(1, (int) $this->queryString('ledger_page'));
        $purchases = [];
        $state = null;
        $period = null;
        try {
            if (!in_array($range, ['period', 'all'], true) || !in_array($format, ['html', 'csv', 'xlsx', 'pdf-data'], true)
                || ($pdfData && !in_array($scope, CustomerStatementPrint::SCOPES, true))) {
                throw new InvalidArgumentException();
            }
            $from = $all ? '1000-01-01' : (ReceivableDueDate::parse($this->request->getGet('from')) ?? $from);
            $to = $all ? $today : (ReceivableDueDate::parse($this->request->getGet('to')) ?? $to);
            if ($from > $to || $to > $today) {
                throw new InvalidArgumentException();
            }
            $db = db_connect();
            $snapshot = $itemized || $summaryMode;
            if ($snapshot && !$db->transBegin()) {
                return $this->response->setStatusCode(503);
            }
            try {
                $period = model(Customer_receivable::class)->periodStatement($customerId, $from, $to, CustomerStatementExport::MAX_MOVEMENTS);
                if ($period === null) {
                    $state = 'limit';
                    $this->response->setStatusCode(422);
                } elseif ($summaryMode) {
                    $activity = model(Customer_activity::class);
                    $sales = $activity->history($customerId, 'sales', $from, $to, '', 1);
                    $returns = $activity->history($customerId, 'returns', $from, $to, '', 1);
                    $purchaseSummary = [
                        'invoice_total' => $sales['summary']['invoice_total'] ?? '0',
                        'paid_at_sale' => $sales['summary']['paid_at_sale'] ?? '0',
                        'cash_refunded' => !empty($returns['summary']['unknown_returns']) ? null : ($returns['summary']['cash_refunded'] ?? '0'),
                    ];
                } elseif ($itemized) {
                    $purchases = model(Customer_activity::class)->purchases($customerId, $from, $to, CustomerStatementExport::MAX_MOVEMENTS);
                    if ($purchases === null) {
                        $period = null;
                        $state = 'item_limit';
                        $this->response->setStatusCode(422);
                    } elseif ($flatMode) {
                        $receipts = model(Customer_activity::class)->history($customerId, 'collections', $from, $to, '', 1, 'all', 'all', CustomerStatementExport::MAX_MOVEMENTS);
                        if (!empty($receipts['over_limit'])) {
                            $period = null;
                            $state = 'limit';
                            $this->response->setStatusCode(422);
                        } else {
                            $flat = CustomerStatementFlat::matrix($purchases, $receipts['rows'], $period, $columns, $search, $sort, $direction);
                            $page = min($page, max(1, (int) ceil(count($flat['rows']) / CustomerStatementFlat::PAGE_SIZE)));
                            $receiptPage = min($receiptPage, max(1, (int) ceil(count($flat['collections']) / CustomerStatementFlat::PAGE_SIZE)));
                        }
                    }
                }
            } finally {
                if ($snapshot) {
                    $db->transRollback(); // Release the read snapshot without persisting any changes.
                }
            }
        } catch (InvalidArgumentException) {
            $state = 'invalid_period';
            $this->response->setStatusCode(400);
        }

        if ($period !== null && $splitWorkspace) {
            $ledgerPage = min($ledgerPage, max(1, (int) ceil(count($period['entries']) / CustomerStatementFlat::PAGE_SIZE)));
            if ($itemized && !$flatMode) $page = min($page, max(1, (int) ceil(count($purchases) / CustomerStatementFlat::PAGE_SIZE)));
        }
        $customer = $this->customer->getInfo($customerId);
        $data     = [
            'customerId'      => $customerId,
            'canOpenBalances' => (int) $customer->deleted === 0 && $this->canOpenBalances(),
            'customerName'    => trim($customer->first_name . ' ' . $customer->last_name),
            'storeName'       => $this->config['company'] ?? '',
            'currencyCode'    => $this->config['currency_code'] ?? '',
            'from'            => $from,
            'to'              => $to,
            'today'           => $today,
            'period'          => $period,
            'itemized'        => $itemized,
            'purchases'       => $purchases,
            'flat'            => $flat, 'layout' => $layout, 'columns' => $columns, 'search' => $search,
            'accountTab'      => $accountTab, 'splitWorkspace' => $splitWorkspace, 'purchaseSummary' => $purchaseSummary,
            'sort'            => $sort, 'direction' => $direction, 'page' => $page, 'receiptPage' => $receiptPage, 'ledgerPage' => $ledgerPage,
            'all'             => $all,
            'state'           => $state,
            'xlsxEnabled'     => class_exists(ZipArchive::class),
        ];
        if ($pdfData) {
            if ($state !== null) {
                return $this->response->setJSON(['error' => $state === 'item_limit'
                    ? lang('AccountPayment.limit') : CustomerStatementExport::label($state)]);
            }
            return $this->response->setJSON(CustomerStatementPrint::payload($data, $this->config, $scope));
        }
        if ($state !== null || $format === 'html') {
            return view('customers/statement_print', $data);
        }
        if ($format === 'xlsx' && !$data['xlsxEnabled']) {
            $this->response->setStatusCode(503);
            return view('customers/statement_print', array_replace($data, ['state' => 'xlsx_unavailable', 'period' => null]));
        }

        $bytes = $format === 'csv' ? CustomerStatementExport::csv($data)
            : CustomerStatementExport::xlsx($data, $this->usesRtlSheet());

        return $this->sendCustomerExport('customer-statement-' . $customerId, $format, $bytes);
    }

    public function getContactExport(): ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!$this->employee->has_grant('customers', $this->session->get('person_id'))) {
            return $this->response->setStatusCode(403);
        }
        $search = $this->request->getGet('search') ?? '';
        $format = $this->request->getGet('format') ?? 'csv';
        if (!is_string($search) || strlen($search) > 200 || !in_array($format, ['csv', 'xlsx'], true)) {
            return $this->response->setStatusCode(400);
        }
        if ($format === 'xlsx' && !class_exists(ZipArchive::class)) {
            return $this->response->setStatusCode(503)->setBody(CustomerStatementExport::label('xlsx_unavailable'));
        }
        $contacts = $this->customer->search($search, CustomerStatementExport::MAX_MOVEMENTS + 1, 0, 'people.person_id', 'asc')->getResult();
        if (count($contacts) > CustomerStatementExport::MAX_MOVEMENTS) {
            return $this->response->setStatusCode(422)->setBody(CustomerStatementExport::label('contact_limit'));
        }
        $rows = (static function () use ($contacts): iterable {
            yield [[lang('Common.first_name'), lang('Common.last_name'), lang('Common.phone_number'),
                lang('Common.email'), lang('Customers.company_name'), lang('Customers.account_number')], []];
            foreach ($contacts as $person) {
                yield [[$person->first_name, $person->last_name, $person->phone_number, $person->email,
                    $person->company_name, $person->account_number], []];
            }
        })();
        $bytes = $format === 'csv' ? CustomerStatementExport::csvRows($rows)
            : CustomerStatementExport::xlsxRows($rows, $this->usesRtlSheet());

        return $this->sendCustomerExport('customer-contacts', $format, $bytes);
    }

    private function usesRtlSheet(): bool
    {
        return in_array(strtolower(explode('-', current_language_code())[0]), ['ar', 'ckb', 'fa', 'he', 'ur'], true);
    }

    private function sendCustomerExport(string $name, string $format, string $bytes): ResponseInterface
    {
        $contentType = $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        return $this->response->setHeader('Content-Type', $contentType)
            ->setHeader('Content-Disposition', 'attachment; filename="' . $name . '.' . $format . '"')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setBody($bytes);
    }

    private function canReadReceivables(): bool
    {
        return $this->employee->has_grant('reports_sales', $this->session->get('person_id'));
    }

    private function canOpenBalances(): bool
    {
        return $this->canReadReceivables() && $this->employee->isAdmin((int) $this->session->get('person_id'));
    }

    private function canEditDueDate(): bool
    {
        return $this->canReadReceivables()
            && $this->employee->has_grant('sales_delete', $this->session->get('person_id'));
    }

    private function queryString(string $key): string
    {
        $value = $this->request->getGet($key);

        return is_string($value) ? $value : '';
    }

    public function getReceivables(): string|ResponseInterface
    {
        if (!$this->canReadReceivables()) {
            return $this->response->setStatusCode(403);
        }
        $search = mb_substr(trim($this->queryString('q')), 0, 100);
        $filter = $this->queryString('filter');
        $sort = $this->queryString('sort');
        $page = max(1, min(100000, (int) $this->queryString('page')));
        $today = date('Y-m-d');
        $format = $this->queryString('format');
        $native = $format === 'pdf-data';
        $export = in_array($format, ['csv', 'xlsx'], true);
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if ($format === 'xlsx' && !class_exists(ZipArchive::class)) {
            return $this->response->setStatusCode(503)->setBody(CustomerStatementExport::label('xlsx_unavailable'));
        }
        $data = model(Customer_receivable::class)->agingOverview(
            $today, $search, $filter, $sort, $page, ($export || $native) ? CustomerStatementExport::MAX_MOVEMENTS : null
        );
        if ($native) {
            if ($data['count'] > GridDocument::LIMIT) return GridDocument::tooMany($this->response);
            $label=static fn(string $key)=>lang('ReceivableAging.'.$key);
            $headings=[$label('name'),lang('OpeningBalances.open_entries'),...array_map($label,['balance','overdue','earliest',...Customer_receivable::BUCKETS])];
            $rows=array_map(static fn(array $row):array=>[
                html_entity_decode(trim($row['first_name'].' '.$row['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                (int)$row['open_invoices']+(int)$row['open_opening_balances'],to_currency($row['outstanding']),to_currency($row['overdue']),
                $row['earliest_due']??lang('ReceivableAging.undated'),...array_map(static fn($key)=>to_currency($row[$key]),Customer_receivable::BUCKETS)
            ],$data['rows']);
            return GridDocument::respond($this->response,$label('title'),$headings,$rows,[1,2,3,5,6,7,8,9,10,11],
                lang('ReceivableAging.as_of',['date'=>$today]).' · '.$search.' · '.$label(in_array($filter,array_merge(['all','overdue'],Customer_receivable::BUCKETS),true)?$filter:'all'),
                [[$label('balance'),to_currency($data['outstanding'])],[$label('overdue'),to_currency($data['overdue'])]]);
        }
        if ($export) {
            if ($data['count'] > CustomerStatementExport::MAX_MOVEMENTS) {
                return $this->response->setStatusCode(422)->setBody(CustomerStatementExport::label('contact_limit'));
            }
            $rows = (static function () use ($data, $today): iterable {
                $label = static fn (string $key, array $args = []) => lang('ReceivableAging.' . $key, $args);
                yield [[$label('as_of', ['date' => $today]), $today], []];
                yield [[$label('balance'), $data['outstanding'], $label('overdue'), $data['overdue']], [1, 3]];
                yield [[$label('name'), lang('OpeningBalances.open_entries'),
                    ...array_map($label, ['balance', 'overdue', 'earliest', ...Customer_receivable::BUCKETS])], []];
                foreach ($data['rows'] as $row) {
                    yield [[html_entity_decode(trim($row['first_name'] . ' ' . $row['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        (int) $row['open_invoices'] + (int) $row['open_opening_balances'],
                        $row['outstanding'], $row['overdue'], $row['earliest_due'] ?? '',
                        ...array_map(static fn ($key) => $row[$key], Customer_receivable::BUCKETS)],
                        [1, 2, 3, 5, 6, 7, 8, 9, 10, 11]];
                }
            })();
            $bytes = $format === 'csv' ? CustomerStatementExport::csvRows($rows)
                : CustomerStatementExport::xlsxRows($rows, $this->usesRtlSheet());
            return $this->sendCustomerExport('customer-receivables-' . $today, $format, $bytes);
        }
        $data += ['today' => $today, 'page' => $page, 'page_size' => Customer_receivable::PAGE_SIZE];
        if ($format === 'json') {
            return $this->response->setJSON($data);
        }

        return view('customers/receivables', $data + [
            'search'            => $search,
            'filter'            => $filter,
            'sort'              => $sort,
            'buckets'           => Customer_receivable::BUCKETS,
            'can_collect'       => $this->employee->has_grant('sales', $this->session->get('person_id')),
            'can_open_balances' => $this->canOpenBalances(),
        ]);
    }

    public function getCollectionQueue(): ResponseInterface|string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!$this->canReadReceivables()) {
            return $this->response->setStatusCode(403);
        }

        $filter = $this->queryString('filter');
        $filter = in_array($filter, ['due', 'today', 'overdue', 'upcoming', 'unscheduled', 'open'], true) ? $filter : 'due';
        $search = mb_substr(trim($this->queryString('q')), 0, 100);
        $outcome = $this->queryString('outcome');
        $outcome = in_array($outcome, CollectionFollowupInput::OUTCOMES, true) ? $outcome : '';
        $page = max(1, min(100000, (int) $this->queryString('page')));
        $today = date('Y-m-d');
        $native=GridDocument::requested();
        $rows = model(Customer_receivable::class)->collectionQueue($today, $filter, $page, $search, $outcome,$native?GridDocument::LIMIT+1:null);
        if($native){
            $label=static fn(string $key)=>lang('CollectionFollowup.'.$key);
            $payload=array_map(static fn(array $row):array=>[
                html_entity_decode(trim($row['first_name'].' '.$row['last_name']),ENT_QUOTES | ENT_HTML5,'UTF-8'),to_currency($row['outstanding']),
                $row['contact_at'],$label('outcome_'.$row['outcome']),$row['next_on']??'—'
            ],$rows);
            return GridDocument::respond($this->response,$label('queue'),[lang('ReceivableAging.name'),lang('ReceivableAging.balance'),$label('last_contact'),$label('outcome'),$label('next_on')],
                $payload,[1],$today.' · '.$search.' · '.($filter==='unscheduled'?lang('CustomerFollowupWorkspace.unscheduled'):$label($filter)).($outcome?' · '.$label('outcome_'.$outcome):''));
        }

        return view('customers/collection_queue', [
            'rows' => array_slice($rows, 0, Customer_collection_followup::PAGE_SIZE),
            'hasNext' => count($rows) > Customer_collection_followup::PAGE_SIZE,
            'filter' => $filter,
            'page' => $page,
            'search' => $search,
            'outcome' => $outcome,
            'outcomes' => CollectionFollowupInput::OUTCOMES,
            'today' => $today,
        ]);
    }

    public function getCollectionFollowup(int $customerId): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!$this->canReadReceivables()) {
            return $this->response->setStatusCode(403);
        }
        if (!$this->customer->exists($customerId)) {
            return $this->response->setStatusCode(404);
        }

        return $this->renderCollectionFollowup($customerId);
    }

    public function postCollectionFollowup(int $customerId): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if (!$this->canWriteCollectionFollowup()) {
            return $this->response->setStatusCode(403);
        }
        if (!$this->customer->exists($customerId)) {
            return $this->response->setStatusCode(404);
        }

        $post = $this->request->getPost();
        try {
            $event = CollectionFollowupInput::parse($post, date('Y-m-d'));
            $actor = $this->employee->get_logged_in_employee_info();
            model(Customer_collection_followup::class)->saveEvent(
                $customerId,
                (int) $this->session->get('person_id'),
                trim($actor->first_name . ' ' . $actor->last_name),
                $event,
                date('Y-m-d H:i:s')
            );
        } catch (InvalidArgumentException) {
            return $this->renderCollectionFollowup($customerId, 422, 'invalid', $post);
        } catch (DomainException) {
            return $this->renderCollectionFollowup($customerId, 409, 'conflict');
        }

        return redirect()->to(site_url('customers/collectionFollowup/' . $customerId), 303);
    }

    private function canWriteCollectionFollowup(): bool
    {
        return $this->canReadReceivables()
            && $this->employee->has_grant(CollectionFollowupInput::PERMISSION, $this->session->get('person_id'));
    }

    private function renderCollectionFollowup(int $customerId, int $status = 200, string $error = '', array $submitted = []): string
    {
        $page = max(1, min(100000, (int) $this->queryString('page')));
        $customer = $this->customer->getInfo($customerId);
        $followup = model(Customer_collection_followup::class);
        $events = $followup->history($customerId, $page);
        $current = $followup->current($customerId);
        $this->response->setStatusCode($status);

        return view('customers/collection_followup', [
            'customerId' => $customerId,
            'customerName' => trim($customer->first_name . ' ' . $customer->last_name),
            'current' => $current,
            'events' => array_slice($events, 0, Customer_collection_followup::PAGE_SIZE),
            'hasNext' => count($events) > Customer_collection_followup::PAGE_SIZE,
            'canWrite' => $this->canWriteCollectionFollowup(),
            'channels' => CollectionFollowupInput::CHANNELS,
            'outcomes' => CollectionFollowupInput::OUTCOMES,
            'page' => $page,
            'error' => $error,
            'submitted' => array_intersect_key($submitted, array_flip([
                'action', 'revision', 'channel', 'outcome', 'note', 'next_on', 'promise_on', 'promise_amount', 'reason',
            ])),
        ]);
    }

    public function getReceivableDueDate(int $saleId): string|ResponseInterface
    {
        if (!$this->canReadReceivables()) {
            return $this->response->setStatusCode(403);
        }

        return $this->renderDueDate($saleId);
    }

    public function postReceivableDueDate(int $saleId): string|ResponseInterface
    {
        if (!$this->canEditDueDate()) {
            return $this->response->setStatusCode(403);
        }
        $model = model(Customer_receivable::class);
        if ($model->dueDateDetails($saleId) === null) {
            return $this->response->setStatusCode(404);
        }
        $date = $this->request->getPost('due_date');
        $expected = $this->request->getPost('expected_due_date');
        $rawReason = $this->request->getPost('reason');
        $reason = is_string($rawReason) ? trim($rawReason) : '';
        try {
            if (!is_string($date) || !is_string($expected) || $reason === '' || mb_strlen($reason) > 250) {
                throw new InvalidArgumentException('Missing or invalid update fields.');
            }
            $model->reviseDueDate(
                $saleId,
                (int) $this->session->get('person_id'),
                ReceivableDueDate::parse($expected),
                ReceivableDueDate::parse($date),
                $reason
            );
        } catch (InvalidArgumentException) {
            return $this->renderDueDate($saleId, 422, 'ReceivableAging.invalid_change', is_string($date) ? $date : '', $reason);
        } catch (DomainException) {
            return $this->renderDueDate($saleId, 409, 'ReceivableAging.changed', $date, $reason);
        }

        return redirect()->to(site_url('customers/receivableDueDate/' . $saleId), 303);
    }

    private function renderDueDate(int $saleId, int $status = 200, string $error = '', ?string $draftDate = null, string $draftReason = ''): string|ResponseInterface
    {
        $row = model(Customer_receivable::class)->dueDateDetails($saleId);
        if ($row === null) {
            return $this->response->setStatusCode(404);
        }
        $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store');

        return view('customers/receivable_due_date', [
            'invoice' => $row,
            'history' => model(Customer_receivable_due_change::class)->historyForSale($saleId),
            'can_edit' => $this->canEditDueDate(),
            'error' => $error,
            'draftDate' => $draftDate,
            'draftReason' => $draftReason,
        ]);
    }

    /**
     * Gets one row for a customer manage table. This is called using AJAX to update one row.
     */
    public function getRow(int $row_id): ResponseInterface
    {
        $person = $this->customer->getInfo($row_id);
        if (empty($person->person_id)) {
            return $this->response->setStatusCode(404);
        }
        $canRead = $this->canReadReceivables();
        $outstanding = $canRead ? (model(Customer_receivable::class)->outstandingForCustomers([$row_id])[$row_id] ?? '0') : null;

        return $this->response->setHeader('Cache-Control', 'private, no-store')
            ->setJSON(get_customer_data_row($person, $outstanding, $this->canOpenBalances()));
    }

    /**
     * Returns customer table data rows. This will be called with AJAX.
     */
    public function getSearch(): ResponseInterface
    {
        $search = $this->queryString('search');
        $limit = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort = $this->sanitizeSortColumn(customer_headers(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'people.person_id');
        $order = $this->sanitizeSortOrder($this->request->getGet('order'));

        $people = $this->customer->search($search, $limit, $offset, $sort, $order)->getResult();
        $totalRows = $this->customer->get_found_rows($search);
        $canRead   = $this->canReadReceivables();
        $balances  = $canRead ? model(Customer_receivable::class)->outstandingForCustomers(array_column($people, 'person_id')) : [];

        $rows    = [];
        $canOpen = $this->canOpenBalances();

        foreach ($people as $person) {
            $rows[] = get_customer_data_row($person, $canRead ? ($balances[$person->person_id] ?? '0') : null, $canOpen);
        }

        return $this->response->setHeader('Cache-Control', 'private, no-store')
            ->setJSON(['total' => $totalRows, 'rows' => $rows]);
    }

    /**
     * Gives search suggestions based on what is being searched for
     */
    public function getSuggest(): ResponseInterface
    {
        $search = $this->request->getGet('term');
        $suggestions = $this->customer->get_search_suggestions($search);

        return $this->response->setJSON($suggestions);
    }

    public function suggest_search(): ResponseInterface
    {
        $search = $this->request->getGet('term');
        $suggestions = $this->customer->get_search_suggestions($search, 25, false);

        return $this->response->setJSON($suggestions);
    }

    /**
     * Loads the customer edit form
     */
    public function getView(int $customerId = NEW_ENTRY): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if ($customerId == null) {
            $customerId = NEW_ENTRY;
        }

        $info = $this->customer->getInfo($customerId);
        foreach (get_object_vars($info) as $property => $value) {
            $info->$property = $value;
        }
        $data['person_info'] = $info;
        $data['can_read_followup'] = $this->canReadReceivables();

        if (empty($info->person_id) || empty($info->date) || empty($info->employee_id)) {
            $data['person_info']->date = date('Y-m-d H:i:s');
            $data['person_info']->employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        }

        $employee_info = $this->employee->getInfo($info->employee_id);
        $data['employee'] = $employee_info->first_name . ' ' . $employee_info->last_name;

        $tax_code_info = $this->tax_code->get_info($info->sales_tax_code_id);

        if ($tax_code_info->tax_code != null) {
            $data['sales_tax_code_label'] = $tax_code_info->tax_code . ' ' . $tax_code_info->tax_code_name;
        } else {
            $data['sales_tax_code_label'] = '';
        }

        $packages = ['' => lang('Items.none')];
        foreach ($this->customer_rewards->get_all()->getResultArray() as $row) {
            $packages[$row['package_id']] = $row['package_name'];
        }
        $data['packages'] = $packages;
        $data['selected_package'] = $info->package_id;

        $data['use_destination_based_tax'] = $this->config['use_destination_based_tax'];

        // Retrieve the total amount the customer spent so far together with min, max and average values
        $stats = $data['can_read_followup'] && $customerId > 0 ? $this->customer->get_stats($customerId) : null;
        if (!empty($stats)) {
            foreach (get_object_vars($stats) as $property => $value) {
                $info->$property = $value;
            }
            $data['stats'] = $stats;
        }

        Events::trigger('customer_loaded', $customerId, []);

        return view("customers/form", $data);
    }

    /**
     * Inserts/updates a customer
     */
    public function postSave(int $customerId = NEW_ENTRY): ResponseInterface
    {
        $date = $this->request->getPost('date');
        $format = $this->config['dateformat'] . ' ' . $this->config['timeformat'];
        $dateFormatter = is_string($date) && !str_contains($date, "\0")
            ? date_create_from_format($format, $date) : false;
        $dateErrors = $dateFormatter === false ? false : date_get_last_errors();
        if ($dateFormatter === false || $dateErrors !== false) {
            // Keep the existing AJAX contract so the form can keep the operator's input.
            return $this->response->setJSON([
                'success' => false,
                'field' => 'date',
                'message' => lang('Sales.date_required'),
                'id' => $customerId,
            ]);
        }

        $firstName = $this->request->getPost('first_name');
        $lastName = $this->request->getPost('last_name');
        $email = strtolower($this->request->getPost('email', FILTER_SANITIZE_EMAIL));

        // Format first and last name properly
        $firstName = $this->nameize($firstName);
        $lastName = $this->nameize($lastName);

        $personData = [
            'first_name'   => $firstName,
            'last_name'    => $lastName,
            'gender'       => $this->request->getPost('gender', FILTER_SANITIZE_NUMBER_INT),
            'email'        => $email,
            'phone_number' => $this->request->getPost('phone_number'),
            'address_1'    => $this->request->getPost('address_1'),
            'address_2'    => $this->request->getPost('address_2'),
            'city'         => $this->request->getPost('city'),
            'state'        => $this->request->getPost('state'),
            'zip'          => $this->request->getPost('zip'),
            'country'      => $this->request->getPost('country'),
            'comments'     => $this->request->getPost('comments')
        ];

        $customerData = [
            'consent'           => $this->request->getPost('consent') != null,
            'account_number'    => $this->request->getPost('account_number') == '' ? null : $this->request->getPost('account_number'),
            'tax_id'            => $this->request->getPost('tax_id'),
            'company_name'      => $this->request->getPost('company_name') == '' ? null : $this->request->getPost('company_name'),
            'discount'          => $this->request->getPost('discount') == '' ? 0.00 : parse_decimals($this->request->getPost('discount')),
            'discount_type'     => $this->request->getPost('discount_type') == null ? PERCENT : $this->request->getPost('discount_type', FILTER_SANITIZE_NUMBER_INT),
            'package_id'        => $this->request->getPost('package_id') == '' ? null : $this->request->getPost('package_id'),
            'taxable'           => $this->request->getPost('taxable') != null,
            'date'              => $dateFormatter->format('Y-m-d H:i:s'),
            'employee_id'       => $this->request->getPost('employee_id', FILTER_SANITIZE_NUMBER_INT),
            'sales_tax_code_id' => $this->request->getPost('sales_tax_code_id') == '' ? null : $this->request->getPost('sales_tax_code_id', FILTER_SANITIZE_NUMBER_INT)
        ];

        if ($this->customer->saveCustomer($personData, $customerData, $customerId)) {
            $pluginData = decodePluginData($this->request->getPost('plugin_data'));
            triggerPluginEvent('customer_saved', [$customerData['person_id']], $pluginData);

            // New customer
            if ($customerId == NEW_ENTRY) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Customers.successful_adding') . " $firstName $lastName",
                    'id'      => $customerData['person_id']
                ]);
            } else { // Existing customer
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Customers.successful_updating') . " $firstName $lastName",
                    'id'      => $customerId
                ]);
            }
        } else { // Failure
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('Customers.error_adding_updating') . " $firstName $lastName",
                'id'      => NEW_ENTRY
            ]);
        }
    }

    /**
     * Verifies if an email address already exists. Used in app/Views/customers/form.php
     *
     * @noinspection PhpUnused
     */
    public function postCheckEmail(): ResponseInterface
    {
        $email = strtolower($this->request->getPost('email', FILTER_SANITIZE_EMAIL));
        $person_id = $this->request->getPost('person_id', FILTER_SANITIZE_NUMBER_INT);

        $exists = $this->customer->check_email_exists($email, $person_id);

        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    /**
     * Verifies if an account number already exists. Used in app/Views/customers/form.php
     *
     * @noinspection PhpUnused
     */
    public function postCheckAccountNumber(): ResponseInterface
    {
        $exists = $this->customer->check_account_number_exists($this->request->getPost('account_number'), $this->request->getPost('person_id', FILTER_SANITIZE_NUMBER_INT));

        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    /**
     * This deletes customers from the customers table
     */
    public function postDelete(): ResponseInterface
    {
        $selection = $this->request->getPost('ids');
        if (!is_array($selection) || $selection === [] || count($selection) > 1000) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Customers.none_selected')]);
        }
        $ids = [];
        foreach ($selection as $id) {
            $validated = (is_string($id) || is_int($id))
                ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($validated === false) {
                return $this->response->setJSON(['success' => false, 'message' => lang('Customers.cannot_be_deleted')]);
            }
            $ids[] = $validated;
        }
        $ids = array_values(array_unique($ids));
        $customers = $this->customer->get_multiple_info($ids)->getResult();
        if (count($customers) !== count($ids)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Customers.cannot_be_deleted')]);
        }

        $outcome = $this->customer->deleteAccounts($ids);
        if ($outcome !== 'deleted') {
            $message = $outcome === 'outstanding' && $this->canReadReceivables()
                ? 'CustomerCollectionWorkspace.cannot_delete_outstanding' : 'Customers.cannot_be_deleted';
            return $this->response->setJSON(['success' => false, 'message' => lang($message)]);
        }

        $pluginData = decodePluginData($this->request->getPost('plugin_data'));
        foreach ($customers as $customer) {
            triggerPluginEvent('customer_deleted', (int) $customer->person_id, (string) $customer->email, $pluginData);
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => lang('Customers.successful_deleted') . ' ' . count($ids) . ' ' . lang('Customers.one_or_multiple')
        ]);
    }

    /**
     * Customers import from csv spreadsheet
     *
     * @return DownloadResponse The template for Customer CSV imports is returned and download forced.
     * @noinspection PhpUnused
     */
    public function getCsv(): DownloadResponse
    {
        $name = 'importCustomers.csv';
        $data = file_get_contents(WRITEPATH . "uploads/$name");
        return $this->response->download($name, $data);
    }

    /**
     * Displays the customer CSV import modal. Used in app/Views/people/manage.php
     *
     * @noinspection PhpUnused
     */
    public function getCsvImport(): string
    {
        return view('customers/form_csv_import');
    }

    /**
     * Imports a CSV file containing customers. Used in app/Views/customers/form_csv_import.php
     *
     * @noinspection PhpUnused
     */
    public function postImportCsvFile(): ResponseInterface
    {
        if (!SafeCsvUpload::validFileArray($_FILES['file_path'] ?? null)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Customers.csv_import_failed')]);
        } else {
            if (($handle = fopen($_FILES['file_path']['tmp_name'], 'r')) !== false) {
                // Skip the first row as it's the table description
                if (($header = fgetcsv($handle, 0, ',', '"', '')) === false || count($header) !== 18) {
                    fclose($handle);
                    return $this->response->setJSON(['success' => false, 'message' => lang('Customers.csv_import_nodata_wrongformat')]);
                }
                $rowNumber = 2;

                $failCodes = [];
                $customerIds = [];

                while (($data = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    if ($data === [null]) {
                        ++$rowNumber;
                        continue;
                    }
                    if (count($data) !== 18) {
                        $failCodes[] = $rowNumber++;
                        continue;
                    }
                    $consent = $data[3] == '' ? 0 : 1;

                    if ($consent) {
                        $email = filter_var(strtolower($data[4]), FILTER_SANITIZE_EMAIL);

                        // Empty email is allowed, but if provided it must be valid
                        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $failCodes[] = lang('CustomerExperience.invalid_email', [$rowNumber]);
                            ++$rowNumber;
                            continue;
                        }

                        $personData = [
                            'first_name'   => $data[0],
                            'last_name'    => $data[1],
                            'gender'       => $data[2],
                            'email'        => $email,
                            'phone_number' => $data[5],
                            'address_1'    => $data[6],
                            'address_2'    => $data[7],
                            'city'         => $data[8],
                            'state'        => $data[9],
                            'zip'          => $data[10],
                            'country'      => $data[11],
                            'comments'     => $data[12]
                        ];

                        $customerData = [
                            'consent'       => $consent,
                            'company_name'  => $data[13],
                            'discount'      => $data[15],
                            'discount_type' => $data[16],
                            'taxable'       => $data[17] == '' ? 0 : 1,
                            'date'          => date('Y-m-d H:i:s'),
                            'employee_id'   => $this->employee->get_logged_in_employee_info()->person_id
                        ];
                        $accountNumber = $data[14];

                        // Don't duplicate people with same email
                        $invalidated = $this->customer->check_email_exists($email);

                        if ($accountNumber != '') {
                            $customerData['account_number'] = $accountNumber;
                            $invalidated = $invalidated || $this->customer->check_account_number_exists($accountNumber);
                        }
                    } else {
                        $invalidated = true;
                    }

                    if ($invalidated) {
                        $failCodes[] = $rowNumber;
                        log_message('error', "Row $rowNumber was not imported: Either email or account number already exist or data was invalid.");
                    } elseif ($this->customer->saveCustomer($personData, $customerData)) {
                        $customerIds[] = $customerData['person_id'];
                    } else {
                        $failCodes[] = $rowNumber;
                    }

                    ++$rowNumber;
                }

                fclose($handle);
                if ($failCodes === [] && $customerIds === []) {
                    return $this->response->setJSON(['success' => false, 'message' => lang('Customers.csv_import_nodata_wrongformat')]);
                }
                if (count($failCodes) > 0) {
                    $message = lang('Customers.csv_import_partially_failed', [count($failCodes), implode(', ', $failCodes)]);

                    return $this->response->setJSON(['success' => false, 'message' => $message, 'imported_count' => count($customerIds)]);
                } else {
                    $pluginData = decodePluginData($this->request->getPost('plugin_data'));
                    triggerPluginEvent('customer_saved', $customerIds, $pluginData);

                    return $this->response->setJSON(['success' => true, 'message' => lang('Customers.csv_import_success')]);
                }
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Customers.csv_import_nodata_wrongformat')]);
            }
        }
    }
}
