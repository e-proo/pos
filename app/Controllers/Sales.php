<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\Email_lib;
use App\Libraries\FinancialPrint;
use App\Libraries\Linked_sale_return;
use App\Libraries\ReceiptPrint;
use App\Libraries\ReceivableDueDate;
use App\Libraries\RegisterCheckout;
use App\Libraries\Sale_lib;
use App\Libraries\SaleDocumentPrint;
use App\Libraries\SaleSourceCost;
use App\Libraries\SaleTenderPolicy;
use App\Libraries\Tax_lib;
use App\Libraries\Token_lib;
use App\Models\Customer;
use App\Models\Customer_receivable;
use App\Models\Customer_rewards;
use App\Models\Dinner_table;
use App\Models\Employee;
use App\Models\FxRetail;
use App\Models\Giftcard;
use App\Models\InventoryScopedPolicy;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\ItemUnitProfile;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Tokens\Token_customer;
use App\Models\Tokens\Token_invoice_count;
use App\Models\Tokens\Token_invoice_sequence;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use Config\Services;
use DomainException;
use InvalidArgumentException;
use OverflowException;
use ReflectionException;
use stdClass;
use Throwable;

class Sales extends Secure_Controller
{
    protected $helpers = ['file'];
    private Barcode_lib $barcode_lib;
    private Email_lib $email_lib;
    private Sale_lib $sale_lib;
    private Tax_lib $tax_lib;
    private Token_lib $token_lib;
    private Customer $customer;
    private Customer_rewards $customer_rewards;
    private Dinner_table $dinner_table;
    protected Employee $employee;
    private Item $item;
    private Item_kit $item_kit;
    private Sale $sale;
    private Stock_location $stock_location;
    private array $config;

    public function __construct()
    {
        parent::__construct('sales');

        $this->session = session();
        $this->barcode_lib = new Barcode_lib();
        $this->email_lib = new Email_lib();
        $this->sale_lib = new Sale_lib();
        $this->tax_lib = new Tax_lib();
        $this->token_lib = new Token_lib();
        $this->config = config(OSPOS::class)->settings;

        $this->customer = model(Customer::class);
        $this->sale = model(Sale::class);
        $this->item = model(Item::class);
        $this->item_kit = model(Item_kit::class);
        $this->stock_location = model(Stock_location::class);
        $this->customer_rewards = model(Customer_rewards::class);
        $this->dinner_table = model(Dinner_table::class);
        $this->employee = model(Employee::class);
    }

    public function getIndex(): ResponseInterface|string
    {
        $this->session->set('allow_temp_items', 1);
        // A new visit starts in direct sale only if there is no in-progress transaction.
        // POST actions call reload() directly and must retain the explicitly chosen mode.
        if ($this->sale_lib->get_mode() !== 'sale'
            && (int) ($this->session->get('sale_id') ?? NEW_ENTRY) <= 0
            && $this->sale_lib->get_cart() === []
            && $this->sale_lib->getPayments() === []
            && $this->sale_lib->get_customer() === NEW_ENTRY
            && $this->sale_lib->get_comment() === ''
            && $this->sale_lib->getReturnOriginalSaleId() === 0
            && in_array($this->sale_lib->get_invoice_number(), [null, ''], true)
            && in_array($this->sale_lib->get_quote_number(), [null, ''], true)
            && in_array($this->sale_lib->get_work_order_number(), [null, ''], true)) {
            $this->sale_lib->set_mode('sale');
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
        }

        return $this->reload();
    }

    /**
     * Load the sale edit modal. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function getManage(): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        } else {
            $data['table_headers'] = get_sales_manage_table_headers();

            $data['filters'] = [
                'only_cash'         => lang('Sales.cash_filter'),
                'only_due'          => lang('Sales.due_filter'),
                'only_check'        => lang('Sales.check_filter'),
                'only_creditcard'   => lang('Sales.credit_filter'),
                'only_debit'        => lang('Sales.debit'),
                'only_bank_transfer'=> lang('Sales.bank_transfer'),
                'only_wallet'       => lang('Sales.wallet'),
                'only_invoices'     => lang('Sales.invoice_filter'),
                'selected_customer' => lang('Sales.selected_customer')
            ];

            if ($this->sale_lib->get_customer() != -1) {
                $selectedFilters = ['selected_customer'];
                $data['customer_selected'] = true;
            } else {
                $data['customer_selected'] = false;
                $selectedFilters = [];
            }

            // Restore filters from URL query string
            $filters = restoreTableFilters($this->request);
            if (!empty($filters['selected_filters'])) {
                $selectedFilters = array_merge($selectedFilters, $filters['selected_filters']);
            }
            if (isset($filters['start_date'])) {
                $data['start_date'] = $filters['start_date'];
            }
            if (isset($filters['end_date'])) {
                $data['end_date'] = $filters['end_date'];
            }
            $data['selected_filters'] = $selectedFilters;

            return view('sales/manage', $data);
        }
    }

    public function getRow(int $rowId): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleInfo = $this->sale->getInfo($rowId)->getRow();
        if ($saleInfo === null) {
            return $this->response->setStatusCode(404)->setJSON([]);
        }
        $dataRow = getSaleDataRow($saleInfo, $this->dailySettlements([$saleInfo])[$rowId]);

        return $this->response->setJSON($dataRow);
    }

    public function getSearch(): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $pdf = $this->request->getGet('format') === 'pdf-data';
        if ($pdf) $this->response->setHeader('Cache-Control', 'private, no-store');
        $search = $this->request->getGet('search', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $limit = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort = $this->sanitizeSortColumn(array_filter(salesHeaders(), static fn (array $column): bool => $column['sortable'] ?? true), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'sale_id');
        $order = $this->sanitizeSortOrder($this->request->getGet('order'));

        $filters = [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => $this->request->getGet('start_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'end_date'          => $this->request->getGet('end_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'selected_customer' => false,
            'only_creditcard'   => false,
            'only_debit'        => false,
            'only_bank_transfer'=> false,
            'only_wallet'       => false,
            'only_invoices'     => $this->config['invoice_enable'] && $this->request->getGet('only_invoices', FILTER_SANITIZE_NUMBER_INT),
            'is_valid_receipt'  => $this->sale->isValidReceipt($search)
        ];

        // Check if any filter is set in the multiselect dropdown
        $rawFilters = $this->request->getGet('filters', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? [];
        if ($pdf) {
            if (!is_array($rawFilters) || array_filter($rawFilters, static fn($value) => !is_string($value) ||
                $value === 'is_valid_receipt' || !in_array($value, ['only_cash', 'only_due', 'only_check', 'selected_customer', 'only_creditcard', 'only_debit', 'only_bank_transfer', 'only_wallet', 'only_invoices'], true))) {
                return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
            }
            foreach (['start_date','end_date'] as $key) {
                if (!is_string($filters[$key]) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/D', rawurldecode($filters[$key]))) {
                    return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
                }
            }
            if (rawurldecode($filters['start_date']) > rawurldecode($filters['end_date'])) return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
            $limit = FinancialPrint::LIMIT + 1;
            $offset = 0;
        }
        $requestFilters = $this->safeTableFilters($rawFilters, ['only_cash', 'only_due', 'only_check', 'selected_customer', 'only_creditcard', 'only_debit', 'only_bank_transfer', 'only_wallet', 'only_invoices']);
        if ($requestFilters === null) {
            return $this->response->setStatusCode(422)->setJSON(['error' => FinancialPrint::label('invalid')]);
        }
        $filters = array_merge($filters, $requestFilters);

        $sales = $this->sale->search($search, $filters, $limit, $offset, $sort, $order);
        $totalRows = $this->sale->get_found_rows($search, $filters);
        $payments = $this->sale->getPaymentsSummary($search, $filters);
        $paymentSummary = getSalesManagePaymentsSummary($payments);

        $salesRows = $sales->getResult();
        if ($pdf && ($totalRows > FinancialPrint::LIMIT || count($salesRows) > FinancialPrint::LIMIT)) {
            return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('limit')]);
        }
        $settlements = $this->dailySettlements($salesRows);
        $dataRows = [];
        foreach ($salesRows as $sale) {
            $dataRows[] = getSaleDataRow($sale, $settlements[$sale->sale_id]);
        }

        if ($pdf) {
            $headings = salesHeaders();
            if ($this->config['invoice_enable']) $headings[] = ['invoice_number'=>lang('Sales.invoice_number')];
            $total = getSaleDataLastRow($salesRows,$settlements);
            $summary = [[lang('DailySales.sale_total'),$total['amount_due']],[lang('DailySales.paid'),$total['paid_amount']],[lang('DailySales.remaining'),$total['remaining_amount']]];
            $paymentPairs=[];$net='0';
            foreach ($payments as $payment) {
                $paymentPairs[]=[FinancialPrint::plain($payment['payment_type']),to_currency($payment['payment_amount'])];
                $net=bcadd($net,(string)$payment['payment_amount'],4);
            }
            $paymentPairs[]=[lang('DailySales.period_payments'),to_currency($net)];
            try {
                return $this->response->setJSON(FinancialPrint::grid($this->config,lang('Sales.takings'),$headings,$dataRows,$summary,$paymentPairs,$filters,(string)$search,
                    ['only_cash'=>lang('Sales.cash_filter'),'only_due'=>lang('Sales.due_filter'),'only_check'=>lang('Sales.check_filter'),'only_creditcard'=>lang('Sales.credit_filter'),'only_debit'=>lang('Sales.debit'),'only_bank_transfer'=>lang('Sales.bank_transfer'),'only_wallet'=>lang('Sales.wallet'),'only_invoices'=>lang('Sales.invoice_filter'),'selected_customer'=>lang('Sales.selected_customer')],
                    ['amount_due','paid_amount','remaining_amount'],$this->request->getGet('columns'),lang('DailySales.balance_note')));
            } catch (\InvalidArgumentException|\OverflowException) {
                return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
            }
        }

        return $this->response->setJSON([
            'total' => $totalRows,
            'rows' => $dataRows,
            'page_summary' => $salesRows === [] ? null : getSaleDataLastRow($salesRows, $settlements),
            'payment_summary' => $paymentSummary,
        ]);
    }

    private function dailySettlements(array $sales): array
    {
        $saleIds = array_map(static fn (object $sale): int => (int) $sale->sale_id, $sales);
        $payments = $this->sale->dailySalePayments($saleIds);
        $balances = model(Customer_receivable::class)->balancesForSales($saleIds);
        $result = [];
        $scale = max(4, totals_decimals());

        foreach ($sales as $sale) {
            $payment = $payments[$sale->sale_id] ?? [];
            $balance = $balances[$sale->sale_id] ?? null;
            $paid = $payment['paid'] ?? '0';
            $originalDue = $balance['original_due'] ?? $payment['legacy_due'] ?? '0';
            $remaining = $balance['remaining'] ?? $originalDue;

            // The sale keeps its original type after collection or a debt-reducing return.
            $type = match (true) {
                (int) $sale->sale_type === SALE_TYPE_RETURN => 'return',
                bccomp($originalDue, '0', $scale) > 0 =>
                    bccomp($paid, $balance['collected'] ?? '0', $scale) > 0 ? 'credit_partial' : 'credit_full',
                (int) $sale->sale_type === SALE_TYPE_INVOICE => 'paid_invoice',
                default => 'sale',
            };
            $result[$sale->sale_id] = [
                'type' => $type,
                'paid' => $paid,
                'remaining' => $remaining,
                'methods' => $payment['methods'] ?? null,
            ];
        }

        return $result;
    }

    /**
     * Gets search suggestions for an item or item kit. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function getItemSearch(): ResponseInterface
    {
        $suggestions = [];
        $term        = $this->request->getGet('term');
        $term        = is_string($term) ? trim($term) : '';
        $receipt     = $search = $term !== '' ? $term : null;

        if ($this->sale_lib->get_mode() == 'return') {
            if (ctype_digit(trim($receipt))) {
                $receipt = 'POS ' . trim($receipt);
            }

            if ($this->sale->isValidReceipt($receipt)) {
                // If a valid receipt or invoice was found the search term will be replaced with a receipt number (POS #)
                $suggestions[] = $receipt;
            }
        }
        // The existing configured cost column is replaced by a currency-labelled
        // display reference, not by a different accounting price.
        $suggestions = array_merge($suggestions, $this->item->get_search_suggestions(
            $search ?? '',
            ['search_custom' => false, 'is_deleted' => false],
            true,
            includeCost: false,
        ));
        if ($this->sale_lib->get_mode() !== 'return') {
            $suggestions = model(ItemUnitProfile::class)->suggestions($suggestions, $search ?? '');
            if (SaleSourceCost::enabled($this->config) && $this->canDisplaySourceCost()) {
                $suggestions = (new SaleSourceCost())->suggestions($suggestions);
            }
        }
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        return $this->response->setJSON($suggestions);
    }

    private function canDisplaySourceCost(): bool
    {
        $actor = (int) $this->session->get('person_id');

        return $this->employee->has_module_grant('items', $actor)
            || $this->employee->has_module_grant('receivings', $actor)
            || $this->employee->has_grant('reports_sales', $actor);
    }

    public function suggest_search(): ResponseInterface
    {
        $search = $this->request->getPost('term') != ''
            ? $this->request->getPost('term')
            : null;

        $suggestions = $this->sale->get_search_suggestions($search);

        return $this->response->setJSON($suggestions);
    }

    /**
     * Set a given customer. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function postSelectCustomer(): ResponseInterface|string
    {
        $customer_id = (int)$this->request->getPost('customer', FILTER_SANITIZE_NUMBER_INT);
        if ($this->customer->exists($customer_id)) {
            $this->sale_lib->set_customer($customer_id);
            $discount = $this->customer->getInfo($customer_id)->discount;
            $discount_type = $this->customer->getInfo($customer_id)->discount_type;

            // Apply customer default discount to items that have 0 discount
            if ($discount != '') {
                $this->sale_lib->apply_customer_discount($discount, $discount_type);
            }
        }

        return $this->reload();
    }

    /**
     * Changes the sale mode in the register to carry out different types of sales
     *
     * @noinspection PhpUnused
     */
    public function postChangeMode(): ResponseInterface|string
    {
        $mode = $this->request->getPost('mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $this->sale_lib->set_mode($mode);

        if ($mode == 'sale') {
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
        } elseif ($mode == 'sale_quote') {
            $this->sale_lib->set_sale_type(SALE_TYPE_QUOTE);
        } elseif ($mode == 'sale_work_order') {
            $this->sale_lib->set_sale_type(SALE_TYPE_WORK_ORDER);
        } elseif ($mode == 'sale_invoice') {
            $this->sale_lib->set_sale_type(SALE_TYPE_INVOICE);
        } else {
            $this->sale_lib->set_sale_type(SALE_TYPE_RETURN);
        }

        if ($this->config['dinner_table_enable']) {
            $occupied_dinner_table = $this->request->getPost('dinner_table', FILTER_SANITIZE_NUMBER_INT);
            $released_dinner_table = $this->sale_lib->get_dinner_table();
            $occupied = $this->dinner_table->is_occupied($released_dinner_table);

            if ($occupied && ($occupied_dinner_table != $released_dinner_table)) {
                $this->dinner_table->swap_tables($released_dinner_table, $occupied_dinner_table);
            }

            $this->sale_lib->set_dinner_table($occupied_dinner_table);
        }

        $stock_location = $this->request->getPost('stock_location', FILTER_SANITIZE_NUMBER_INT);

        if (!$stock_location || $stock_location == $this->sale_lib->get_sale_location()) {
            //            $dinner_table = $this->request->getPost('dinner_table');
            //            $this->sale_lib->set_dinner_table($dinner_table);
        } elseif ($this->stock_location->is_allowed_location($stock_location, 'sales')) {
            $this->sale_lib->set_sale_location($stock_location);
        }

        $this->sale_lib->empty_payments();

        return $this->reload();
    }

    public function change_register_mode(int $sale_type): ResponseInterface|string
    {
        $mode = match ($sale_type) {
            SALE_TYPE_QUOTE => 'sale_quote',
            SALE_TYPE_WORK_ORDER => 'sale_work_order',
            SALE_TYPE_INVOICE => 'sale_invoice',
            SALE_TYPE_RETURN => 'return',
            default => 'sale' // SALE_TYPE_POS
        };

        $this->sale_lib->set_mode($mode);
        return $this->reload();
    }


    /**
     * Sets the sales comment. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetComment(): ResponseInterface
    {
        $this->sale_lib->set_comment($this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the invoice number. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetInvoiceNumber(): ResponseInterface|string
    {
        $this->sale_lib->set_invoice_number($this->request->getPost('sales_invoice_number', FILTER_SANITIZE_NUMBER_INT));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * @return ResponseInterface
     */
    public function postSetPaymentType(): ResponseInterface|string
    {
        $type = $this->request->getPost('selected_payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if (!is_string($type) || !SaleTenderPolicy::allowsPaymentType($this->config, $type)) {
            return $this->reload(['error' => lang('SalesCheckout.tender_unavailable')]);
        }
        $this->sale_lib->set_payment_type($type);
        return $this->reload();
    }

    /**
     * Sets PrintAfterSale flag. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSetPrintAfterSale(): ResponseInterface
    {
        $this->sale_lib->set_print_after_sale($this->request->getPost('sales_print_after_sale') != 'false');
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to include prices in the work order. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetPriceWorkOrders(): ResponseInterface
    {
        $price_work_orders = parse_decimals($this->request->getPost('price_work_orders'));
        $this->sale_lib->set_price_work_orders($price_work_orders);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to email receipt to the customer. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSetEmailReceipt(): ResponseInterface
    {
        $this->sale_lib->set_email_receipt($this->request->getPost('email_receipt', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Add a payment to the sale. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postAddPayment(): ResponseInterface|string
    {
        if ($this->pendingRetailPrices() !== []) {
            return $this->reload();
        }
        $data = [];
        $giftcard = model(Giftcard::class);
        $paymentType = $this->request->getPost('payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if (!is_string($paymentType) || $paymentType === '') {
            $data['error'] = lang('Sales.must_enter_numeric');

            return $this->reload($data);
        }

        if (!SaleTenderPolicy::allowsPaymentType($this->config, $paymentType)) {
            return $this->reload(['error' => lang('SalesCheckout.tender_unavailable')]);
        }

        if (
            $paymentType !== lang('Sales.giftcard')
            && $paymentType !== lang('Sales.rewards')
            && (str_contains($paymentType, lang('Sales.giftcard')) || str_contains($paymentType, lang('Sales.rewards')))
        ) {
            $data['error'] = lang('Sales.must_enter_numeric');

            return $this->reload($data);
        }

        $isReturnMode = $this->sale_lib->get_mode() === 'return';
        $amountTenderedRule = $isReturnMode ? 'trim|required|decimal_locale' : 'trim|required|decimal_locale|nonNegativeDecimal';

        if ($paymentType === lang('Sales.giftcard')) {
            $rules    = ['amount_tendered' => 'trim|required|integer'];
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric_giftcard')];
        } elseif (in_array($paymentType, get_reference_code_payment_types())) {
            $min      = (int)($this->config['payment_reference_code_min'] ?? 3);
            $max      = (int)($this->config['payment_reference_code_max'] ?? 20);
            $rules    = [
                'amount_tendered' => $amountTenderedRule,
                'reference_code'  => "trim|required|alpha_numeric|min_length[$min]|max_length[$max]",
            ];
            $messages = [
                'amount_tendered' => [
                    'required'           => lang('Sales.must_enter_numeric'),
                    'decimal_locale'     => lang('Sales.must_enter_numeric'),
                    'nonNegativeDecimal' => lang('Sales.negative_amount_tendered'),
                ],
                'reference_code'  => [
                    'required'      => lang('Sales.must_enter_reference_code'),
                    'alpha_numeric' => lang('Sales.reference_code_invalid_characters'),
                    'min_length'    => lang('Sales.reference_code_length_error'),
                    'max_length'    => lang('Sales.reference_code_length_error'),
                ],
            ];
        } else {
            $rules    = ['amount_tendered' => $amountTenderedRule];
            $messages = [
                'amount_tendered' => [
                    'required'           => lang('Sales.must_enter_numeric'),
                    'decimal_locale'     => lang('Sales.must_enter_numeric'),
                    'nonNegativeDecimal' => lang('Sales.negative_amount_tendered'),
                ],
            ];
        }

        if (!$this->validate($rules, $messages)) {
            $errors = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.must_enter_numeric');
        } else {
            if ($paymentType === lang('Sales.giftcard')) {
                // For giftcard payments, the register input amount_tendered becomes the giftcard number
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $giftcardNumber = $amountTendered;

                $payments = $this->sale_lib->getPayments();
                $paymentType = $paymentType . ':' . $giftcardNumber;
                $currentPaymentsWithGiftcard = isset($payments[$paymentType]) ? $payments[$paymentType]['payment_amount'] : 0;
                $currentGiftcardValue = $giftcard->get_giftcard_value($giftcardNumber);
                $currentGiftcardCustomer = $giftcard->get_giftcard_customer($giftcardNumber);
                $customerId = $this->sale_lib->get_customer();

                if (isset($currentGiftcardCustomer) && $currentGiftcardCustomer != $customerId && $currentGiftcardCustomer != null) {
                    $data['error'] = lang('Giftcards.cannot_use', [$giftcardNumber]);
                } elseif (($currentGiftcardValue - $currentPaymentsWithGiftcard) <= 0 && $this->sale_lib->get_mode() === 'sale') {
                    $data['error'] = lang('Giftcards.remaining_balance', [$giftcardNumber, $currentGiftcardValue]);
                } else {
                    $newGiftcardValue = $giftcard->get_giftcard_value($giftcardNumber) - $this->sale_lib->get_amount_due();
                    $newGiftcardValue = max($newGiftcardValue, 0);
                    $this->sale_lib->set_giftcard_remainder($newGiftcardValue);
                    $newGiftcardValue = to_currency($newGiftcardValue);
                    $data['warning'] = lang('Giftcards.remaining_balance', [$giftcardNumber, $newGiftcardValue]);
                    $amountTendered = min($this->sale_lib->get_amount_due(), $giftcard->get_giftcard_value($giftcardNumber));

                    $this->sale_lib->addPayment($paymentType, $amountTendered);
                }
            } elseif ($paymentType === lang('Sales.rewards')) {
                $customerId = $this->sale_lib->get_customer();
                $packageId = $this->customer->getInfo($customerId)->package_id;
                if (!empty($packageId)) {
                    $points = $this->customer->getInfo($customerId)->points;
                    $points = ($points == null ? 0 : $points);

                    $payments = $this->sale_lib->getPayments();
                    $currentPaymentsWithRewards = isset($payments[$paymentType]) ? $payments[$paymentType]['payment_amount'] : 0;
                    $curRewardsValue = $points;

                    if (($curRewardsValue - $currentPaymentsWithRewards) <= 0) {
                        $data['error'] = lang('Sales.rewards_remaining_balance') . to_currency($curRewardsValue);
                    } else {
                        $newRewardValue = $points - $this->sale_lib->get_amount_due();
                        $newRewardValue = max($newRewardValue, 0);
                        $this->sale_lib->set_rewards_remainder($newRewardValue);
                        $newRewardValue = str_replace('$', '\$', to_currency($newRewardValue));
                        $data['warning'] = lang('Sales.rewards_remaining_balance') . $newRewardValue;
                        $amountTendered = min($this->sale_lib->get_amount_due(), $points);

                        $this->sale_lib->addPayment($paymentType, $amountTendered);
                    }
                }
            } elseif ($paymentType === lang('Sales.cash')) {
                $amountDue = $this->sale_lib->get_total();
                $salesTotal = $this->sale_lib->get_total(false);
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $this->sale_lib->addPayment($paymentType, $amountTendered);
                $cashAdjustmentAmount = $amountDue - $salesTotal;
                if ($cashAdjustmentAmount <> 0) {
                    $this->session->set('cash_mode', CASH_MODE_TRUE);
                    $this->sale_lib->addPayment(lang('Sales.cash_adjustment'), $cashAdjustmentAmount, null, CASH_ADJUSTMENT_TRUE);
                }
            } else {
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $referenceCode = $this->request->getPost('reference_code');
                $this->sale_lib->addPayment($paymentType, $amountTendered, $referenceCode);
            }
        }

        return $this->reload($data);
    }

    /**
     * Multiple Payments. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postDeletePayment(string $payment_id): ResponseInterface|string
    {
        helper('url');

        $this->sale_lib->delete_payment(base64url_decode($payment_id));

        return $this->reload();
    }

    /**
     * Add an item to the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postAdd(): ResponseInterface|string
    {
        $data = [];

        $discount      = $this->config['default_sales_discount'];
        $discount_type = $this->config['default_sales_discount_type'];

        // Check if any discount is assigned to the selected customer
        $customer_id = $this->sale_lib->get_customer();
        if ($customer_id != NEW_ENTRY) {
            // Load the customer discount if any
            $customer_discount      = $this->customer->getInfo($customer_id)->discount;
            $customer_discount_type = $this->customer->getInfo($customer_id)->discount_type;
            if ($customer_discount != '') {
                $discount      = $customer_discount;
                $discount_type = $customer_discount_type;
            }
        }

        $rawItem                                  = $this->request->getPost('item', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $item_id_or_number_or_item_kit_or_receipt = is_string($rawItem) ? trim($rawItem) : '';
        $mode                                     = $this->sale_lib->get_mode();
        $unitSelection                            = null;
        if ($mode !== 'return' && is_string($item_id_or_number_or_item_kit_or_receipt)) {
            try {
                $unitSelection = model(ItemUnitProfile::class)->resolveSelection($item_id_or_number_or_item_kit_or_receipt);
                if ($unitSelection !== null && $this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
                    return $this->reload(['error' => lang('ItemUnits.barcode_conflict')]);
                }
            } catch (DomainException $error) {
                return $this->reload(['error' => lang('ItemUnits.' . $error->getMessage())]);
            }
        }
        if ($unitSelection) {
            $quantity                                 = '1';
            $price                                    = null;
            $item_id_or_number_or_item_kit_or_receipt = (string) $unitSelection['item_id'];
        } else {
            $this->token_lib->parse_barcode($quantity, $price, $item_id_or_number_or_item_kit_or_receipt);
        }
        $quantity = ($mode == 'return') ? -$quantity : $quantity;
        $item_location = $this->sale_lib->get_sale_location();

        if ($mode == 'return' && ctype_digit(trim($item_id_or_number_or_item_kit_or_receipt))) {
            $item_id_or_number_or_item_kit_or_receipt = 'POS ' . trim($item_id_or_number_or_item_kit_or_receipt);
        }

        if ($mode == 'return') {
            if (!$this->employee->has_grant('sales_delete', $this->session->get('person_id'))
                || !$this->sale->isValidReceipt($item_id_or_number_or_item_kit_or_receipt)) {
                return $this->reload(['error' => lang('LinkedReturn.receipt_required')]);
            }
            $originalId = (int) explode(' ', trim($item_id_or_number_or_item_kit_or_receipt))[1];
            if ($this->sale->getSaleStatus($originalId) !== COMPLETED
                || !in_array((int) $this->sale->get_sale_type($originalId), [SALE_TYPE_POS, SALE_TYPE_INVOICE], true)) {
                return $this->reload(['error' => lang('LinkedReturn.receipt_required')]);
            }

            foreach ($this->sale->getSaleItems($originalId)->getResultArray() as $originalLine) {
                if (!$this->stock_location->is_allowed_location((int) $originalLine['item_location'], 'sales')) {
                    return $this->reload(['error' => lang('Sales.not_authorized')]);
                }
            }
            $this->sale_lib->return_entire_sale('POS ' . $originalId);
        } elseif (!$unitSelection && $this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
            // Add kit item to order if one is assigned
            $pieces = explode(' ', $item_id_or_number_or_item_kit_or_receipt);

            $item_kit_id = (count($pieces) > 1) ? $pieces[1] : $item_id_or_number_or_item_kit_or_receipt;
            $item_kit_info = $this->item_kit->get_info($item_kit_id);
            $kit_item_id = $item_kit_info->kit_item_id;
            $kit_price_option = $item_kit_info->price_option;
            $kit_print_option = $item_kit_info->print_option; // 0-all, 1-priced, 2-kit-only

            if ($discount_type == $item_kit_info->kit_discount_type) {
                if ($item_kit_info->kit_discount > $discount) {
                    $discount = $item_kit_info->kit_discount;
                }
            } else {
                $discount = $item_kit_info->kit_discount;
                $discount_type = $item_kit_info->kit_discount_type;
            }

            $print_option = PRINT_ALL; // Always include in list of items on invoice

            if (!empty($kit_item_id)) {
                if (!$this->sale_lib->add_item($kit_item_id, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_KIT, $kit_price_option, $kit_print_option, $price)) {
                    $data['error'] = lang('Sales.unable_to_add_item');
                } else {
                    $data['warning'] = $this->sale_lib->out_of_stock($item_kit_id, $item_location);
                }
            }

            // Add item kit items to order
            $stock_warning = null;
            if (!$this->sale_lib->add_item_kit($item_id_or_number_or_item_kit_or_receipt, $item_location, $discount, $discount_type, $kit_price_option, $kit_print_option, $stock_warning)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } elseif ($stock_warning != null) {
                $data['warning'] = $stock_warning;
            }
        } else {
            if ((string) $item_id_or_number_or_item_kit_or_receipt === '' || !$this->sale_lib->add_item($item_id_or_number_or_item_kit_or_receipt, $item_location, $quantity, $discount, $discount_type, PRICE_MODE_STANDARD, null, null, $price, unitSnapshot: $unitSelection['snapshot'] ?? null)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } else {
                $data['warning'] = $this->sale_lib->out_of_stock($item_id_or_number_or_item_kit_or_receipt, $item_location);
            }
        }

        return $this->reload($data);
    }

    /**
     * Edit an item in the sale. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postEditItem(string $line): ResponseInterface|string
    {
        $data = [];

        // A linked return is allowed to change quantity only. Historical price,
        // discounts and serial number stay in the server cart even if the display
        // currency precision or a posted hidden input changes.
        if ($this->sale_lib->is_return_mode()) {
            $item = $this->sale_lib->get_cart()[$line] ?? null;
            if (!$item || !isset($item['return_original_line'])
                       || !$this->employee->has_grant('sales_delete', $this->session->get('person_id'))
                       || !$this->validate(['quantity' => 'trim|required|decimal_locale'])) {
                return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
            }
            $quantity = parse_decimals($this->request->getPost('quantity'), 3);
            if ($quantity === false || !is_numeric($quantity) || !is_finite((float) $quantity)
                                    || abs((float) $quantity) < 0.001 || abs((float) $quantity) > 999999999.999
                                    || abs((float) $quantity - round((float) $quantity, 3)) > 0.00000001) {
                return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
            }
            $quantity = number_format(-abs((float) $quantity), 3, '.', '');
            if (!$this->sale_lib->edit_item(
                $line,
                (string) $item['description'],
                (string) $item['serialnumber'],
                $quantity,
                (string) $item['discount'],
                (string) $item['discount_type'],
                (string) $item['price'],
                null,
            )) {
                return $this->reload(['error' => lang('ItemUnits.sale_unit_invalid')]);
            }
            $this->sale_lib->empty_payments();

            return $this->reload();
        }

        $rules = [
            'price'    => 'trim|required|decimal_locale|nonNegativeDecimal',
            'quantity' => 'trim|required|decimal_locale',
            'discount' => 'trim|permit_empty|decimal_locale|nonNegativeDecimal',
        ];

        $messages = [
            'price' => [
                'nonNegativeDecimal' => lang('Sales.negative_price_invalid'),
            ],
            'discount' => [
                'nonNegativeDecimal' => lang('Sales.negative_discount_invalid'),
            ],
        ];

        if ($this->validate($rules, $messages)) {
            $description  = $this->request->getPost('description', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $serialnumber = $this->request->getPost('serialnumber', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $price        = parse_decimals($this->request->getPost('price'));
            $hasMeasure   = isset($this->sale_lib->get_cart()[$line]['unit_snapshot']);
            $price        = $price !== false ? number_format((float) $price, $hasMeasure ? 2 : totals_decimals(), '.', '') : $price;
            $quantity     = parse_decimals($this->request->getPost('quantity'));
            if ($this->sale_lib->is_return_mode() && $quantity > 0) {
                $quantity = bcsub('0', (string) $quantity, 3);
            }
            $discount_type = $this->request->getPost('discount_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $discount      = $discount_type
                ? parse_quantity($this->request->getPost('discount'))
                : parse_decimals($this->request->getPost('discount'));
            $discount = $discount ?: 0;

            // Return mode legitimately uses negative quantities for refunds
            if ($this->sale_lib->get_mode() != 'return' && $quantity < 0) {
                $data['error'] = lang('Sales.negative_quantity_invalid');

                return $this->reload($data);
            }

            // Business logic: discount bounds depend on discount_type and item values
            if ($discount_type == PERCENT && $discount > 100) {
                $data['error'] = lang('Sales.discount_percent_exceeds_100');

                return $this->reload($data);
            }

            $precision = $hasMeasure ? max(2, totals_decimals()) : totals_decimals();
            if ($discount_type == FIXED && bccomp((string)$discount, bcmul((string)abs($quantity), (string)$price, $precision), $precision) > 0) {
                $data['error'] = lang('Sales.discount_exceeds_item_total');

                return $this->reload($data);
            }

            // sales_change_price grant is enforced server-side here; the UI-only "change_price" flag must not be trusted
            $current_price = $this->sale_lib->get_cart()[$line]['price'] ?? null;
            $employeeId    = $this->employee->get_logged_in_employee_info()->person_id;
            if ($current_price !== null && bccomp((string)$price, (string)$current_price, $precision) != 0 && !$this->employee->has_grant('sales_change_price', $employeeId)) {
                $data['error'] = lang('Sales.not_authorized');

                return $this->reload($data);
            }

            $item_location    = $this->request->getPost('location', FILTER_SANITIZE_NUMBER_INT);
            $discounted_total = $this->request->getPost('discounted_total') != ''
                ? parse_decimals($this->request->getPost('discounted_total') ?? '')
                : null;

            if ($discounted_total !== null) {
                $cartItem = $this->sale_lib->get_cart()[$line] ?? null;
                if (!$cartItem || (int) $cartItem['item_type'] !== ITEM_AMOUNT_ENTRY
                               || $discounted_total === false || !is_numeric($discounted_total)
                               || $discounted_total < 0 || $price <= 0) {
                    return $this->reload(['error' => lang('Sales.not_authorized')]);
                }
            }

            if (!$this->sale_lib->edit_item($line, $description, $serialnumber, $quantity, $discount, $discount_type, $price, $discounted_total)) {
                return $this->reload(['error' => lang('ItemUnits.sale_unit_invalid')]);
            }

            $this->sale_lib->empty_payments();

            $data['warning'] = $this->sale_lib->out_of_stock($this->sale_lib->get_item_id($line), $item_location);
        } else {
            $errors = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.error_editing_item');
        }

        return $this->reload($data);
    }

    /**
     * Deletes an item specified in the parameter from the shopping cart. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postDeleteItem(int $itemId): ResponseInterface|string
    {
        $this->sale_lib->delete_item($itemId);

        $this->sale_lib->empty_payments();

        return $this->reload();
    }

    /**
     * Remove the current customer from the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postRemoveCustomer(): ResponseInterface|string
    {
        $this->sale_lib->clear_giftcard_remainder();
        $this->sale_lib->clear_rewards_remainder();
        $this->sale_lib->delete_payment(lang('Sales.rewards'));
        $this->sale_lib->clear_invoice_number();
        $this->sale_lib->clear_quote_number();
        $this->sale_lib->remove_customer();

        return $this->reload();
    }

    private function stockShortfallMessage(?array $shortfall): string
    {
        if ($shortfall === null) {
            return lang('InventoryPolicy.stock_shortfall');
        }

        [$item, $location, $available, $required] = $shortfall;
        $locations = $this->stock_location->get_allowed_locations('sales');

        $message = lang('InventoryPolicy.stock_shortfall_detail', [$item, $locations[$location] ?? $location, $available, $required]);

        return isset($shortfall[4]) && bccomp($shortfall[4], '0', 3) < 0
            ? $message . ' ' . lang('InventoryScoped.floor', ['limit' => $shortfall[4]]) : $message;
    }

    /**
     * Complete and finalize a sale. Used in app/Views/sales/register.php
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postComplete(): ResponseInterface|string
    {
        $saleId = $this->sale_lib->get_sale_id();
        $data = [];
        $data['dinner_table'] = $this->sale_lib->get_dinner_table();

        $data['cart'] = $this->sale_lib->get_cart();

        $checkout = $this->request->getPost('checkout_intent');
        $checkoutAmount = $this->request->getPost('checkout_amount');
        $checkoutMethod = $this->request->getPost('checkout_method') ?? 'cash';
        $checkoutReview = $this->request->getPost('checkout_review');
        if ($this->sale_lib->is_return_mode() && $checkout !== null) {
            return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
        }
        if ($checkout !== null && (!in_array($checkout, ['pay', 'credit'], true)
            || !in_array($checkoutMethod, ['cash', 'bank', 'check'], true)
            || !is_string($checkoutAmount) || !is_string($checkoutReview)
            || strlen($checkoutAmount) > 60 || strlen($checkoutReview) !== 64)) {
            return $this->reload(['error' => lang('SalesCheckout.review_again')]);
        }
        $requestKey = $this->request->getPost('inventory_request_key');
        if ($checkout !== null && $requestKey === null) {
            return $this->reload(['error' => lang('SalesCheckout.review_again')]);
        }
        $employeeId = (int) $this->session->get('person_id');
        $returnKey = $this->request->getPost('return_request_key');
        if ($returnKey !== null && $data['cart'] !== [] && !$this->sale_lib->is_return_mode()) {
            // A retry from an older return tab must never finalize a new sale cart.
            return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
        }
        if ($returnKey !== null && $data['cart'] === []) {
            $prior = is_string($returnKey) ? $this->sale->getLinkedReturnReplay($returnKey, $employeeId) : null;
            $review = $this->request->getPost('return_review');
            $channel = $this->request->getPost('return_channel') ?? '';
            $reference = $this->request->getPost('return_reference') ?? '';
            if (!$this->employee->has_grant('sales_delete', $employeeId) || !$prior
                || !is_string($review) || strlen($review) !== 64 || !is_string($reference) || !hash_equals((string)$prior['review_hash'], $review)
                || $channel !== ($prior['refund_channel'] ?? '') || trim($reference) !== ($prior['refund_reference'] ?? '')
                || ($channel !== '' && $this->request->getPost('return_confirmed') !== '1')) {
                return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
            }
            $priorId = (int)$prior['return_sale_id'];
            foreach ($this->sale->getSaleItems($priorId)->getResultArray() as $line) {
                if (!$this->stock_location->is_allowed_location((int)$line['item_location'], 'sales')) {
                    return $this->reload(['error' => lang('Sales.not_authorized')]);
                }
            }
            $saved = $this->_load_sale_data($priorId);
            $saved['original_sale_id'] = (int)$prior['original_sale_id'];
            $this->sale_lib->clear_all();
            return $this->receiptView($saved);
        }
        $submittedReason = $this->request->getPost('stock_exception_reason');
        if ($submittedReason !== null && !is_string($submittedReason)) {
            return $this->reload(['error' => lang('InventoryScoped.invalid_reason')]);
        }
        $stockExceptionReason = is_string($submittedReason) ? trim($submittedReason) : '';
        if (mb_strlen($stockExceptionReason) > 240
            || ($stockExceptionReason !== '' && !$this->employee->has_grant(InventoryScopedPolicy::EXCEPTION_PERMISSION, $employeeId))) {
            return $this->reload(['error' => lang('InventoryScoped.invalid_reason')]);
        }
        // Preserve compatibility with receipts completed before scoped exceptions were introduced.
        $signature = [$this->request->getPost('receivable_due_date'), $this->request->getPost('plugin_data')];
        if ($stockExceptionReason !== '') {
            $signature[] = $stockExceptionReason;
        }
        if ($checkout !== null) {
            $signature[] = [$checkout, $checkoutMethod, $checkoutAmount, $checkoutReview];
        }
        $requestSignature = hash('sha256', serialize($signature));
        if ($requestKey !== null) {
            if (!is_string($requestKey) || !preg_match('/\A[0-9a-f]{32}\z/D', $requestKey)) {
                return $this->reload(['error' => lang('InventoryPolicy.request_invalid')]);
            }
            if ($data['cart'] === []) {
                $prior = $this->sale->getCompletedSaleByRequest($requestKey, $employeeId);
                if ($prior !== null) {
                    if (!hash_equals((string) $prior['inventory_request_signature'], $requestSignature)) {
                        return $this->reload(['error' => lang('InventoryPolicy.request_invalid')]);
                    }
                    $priorId = (int) $prior['sale_id'];
                    foreach ($this->sale->getSaleItems($priorId)->getResultArray() as $line) {
                        if (!$this->stock_location->is_allowed_location((int) $line['item_location'], 'sales')) {
                            return $this->reload(['error' => lang('Sales.not_authorized')]);
                        }
                    }

                    $saved = $this->_load_sale_data($priorId);
                    $this->sale_lib->clear_all();

                    if ($checkout !== null) {
                        return $this->registerReceipt($saved);
                    }
                    return $saved['invoice_number']
                        ? $this->documentView($saved, $saved['invoice_view'])
                        : $this->receiptView($saved);
                }
            } elseif (!hash_equals($this->inventoryRequestKey(), $requestKey)) {
                return $this->reload(['error' => lang('InventoryPolicy.request_invalid')]);
            }
        }

        foreach ($data['cart'] as $line) {
            if (!$this->stock_location->is_allowed_location((int) $line['item_location'], 'sales')) {
                return $this->reload(['error' => lang('Sales.not_authorized')]);
            }
        }

        if ($this->pendingRetailPrices() !== []) {
            return $this->reload();
        }

        if ($checkout !== null && ($data['cart'] === [] || $this->sale_lib->get_mode() !== 'sale')) {
            return $this->reload(['error' => lang('SalesCheckout.review_again')]);
        }

        $invoiceCheckout = $this->sale_lib->is_invoice_mode() || $checkout === 'credit';
        $data['include_hsn'] = (bool)$this->config['include_hsn'];
        $time = time();
        $data['transaction_time'] = to_datetime($time);
        $data['transaction_date'] = to_date($time);
        $data['show_stock_locations'] = $this->stock_location->showLocations('sales');
        $data['comments'] = $this->sale_lib->get_comment();
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $employeeInfo = $this->employee->getInfo($employeeId);
        $data['employee'] = $employeeInfo->first_name . ' ' . mb_substr($employeeInfo->last_name, 0, 1);

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ": " . $this->config['account_number'];
        }

        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ": " . $this->config['tax_id'];
        }

        $data['invoice_number_enabled'] = $invoiceCheckout;
        $data['cur_giftcard_value'] = $this->sale_lib->get_giftcard_remainder();
        $data['cur_rewards_value'] = $this->sale_lib->get_rewards_remainder();
        $data['print_after_sale'] = $this->session->get('sales_print_after_sale');
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();
        $customerId = $this->sale_lib->get_customer();
        $invoiceNumber = $this->sale_lib->get_invoice_number();
        $data["invoice_number"] = $invoiceNumber;
        $workOrderNumber = $this->sale_lib->get_work_order_number();
        $data["work_order_number"] = $workOrderNumber;
        $quoteNumber = $this->sale_lib->get_quote_number();
        $data["quote_number"] = $quoteNumber;
        $customerInfo = $this->_load_customer_data($customerId, $data);

        if ($customerInfo != null) {
            $data["customer_comments"] = $customerInfo->comments;
            $data['tax_id'] = $customerInfo->tax_id;
        }
        $returnPreview = null;
        if ($this->sale_lib->is_return_mode()) {
            $returnPreview = $this->historicalReturnReview($data['cart']);
            if ($returnPreview === null) return $this->reload(['error'=>lang('LinkedReturn.invalid_review')]);
            $taxDetails = $returnPreview['historical']['taxDetails'];
        } else {
            $taxDetails = $this->tax_lib->get_taxes($data['cart']);
        }
        $data['taxes'] = $taxDetails[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['payments'] = $this->sale_lib->getPayments();

        // Validate after the idempotent reprint path; turning off tenders cannot invalidate completed sales.
        if ($checkout !== null && !SaleTenderPolicy::enabled($this->config, $checkoutMethod)) {
            return $this->reload(['error' => lang('SalesCheckout.tender_unavailable')]);
        }
        foreach ($data['payments'] as $payment) {
            if (!SaleTenderPolicy::allowsPaymentType($this->config, $payment['payment_type'])) {
                return $this->reload(['error' => lang('SalesCheckout.tender_remove')]);
            }
        }

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($taxDetails[0]);
        if ($returnPreview !== null) $this->applyHistoricalReturn($data, $totals, $returnPreview);
        if ($checkout !== null) {
            $terms = $this->registerCheckoutTerms($totals, $data['payments']);
            $checkoutTotal = $checkoutMethod === 'cash' ? $terms['cash_total'] : $terms['total'];
            if (!hash_equals($terms['review'], $checkoutReview)) {
                return $this->reload(['error' => lang('SalesCheckout.review_again')]);
            }
            foreach ($data['payments'] as $payment) {
                if ($payment['payment_type'] === lang('Sales.due')) {
                    return $this->reload(['error' => lang('Receivables.due_tender_invalid')]);
                }
            }
            try {
                $entered = RegisterCheckout::tender($checkoutAmount, $terms['scale']);
                $settlement = RegisterCheckout::settle(
                    $entered, $terms['total'], $checkoutTotal, $terms['paid'],
                    $checkout === 'credit', $terms['scale']
                );
            } catch (\DomainException $e) {
                return $this->reload(['error' => lang($e->getMessage())]);
            }

            $cash = lang('Sales.cash');
            $tenderType = match ($checkoutMethod) {
                'bank' => lang('Sales.bank_transfer'),
                'check' => lang('Sales.check'),
                default => $cash,
            };
            $change = bcsub('0', $settlement['due'], $terms['scale']);
            if (($checkoutMethod !== 'cash' && bccomp($change, '0', $terms['scale']) > 0)
                || bccomp($change, bcadd($data['payments'][$cash]['payment_amount'] ?? '0',
                    $checkoutMethod === 'cash' ? $settlement['tender'] : '0'), $terms['scale']) > 0) {
                return $this->reload(['error' => lang('SalesCheckout.non_cash_overpayment')]);
            }

            // Keep uncommitted cash out of the session: stock or price conflicts must not add it again.
            $adjustment = lang('Sales.cash_adjustment');
            unset($data['payments'][$adjustment]);
            if (bccomp($settlement['tender'], '0', $terms['scale']) > 0) {
                $data['payments'][$tenderType] = $this->registerPayment(
                    $tenderType, bcadd($data['payments'][$tenderType]['payment_amount'] ?? '0', $settlement['tender']),
                    reference: $data['payments'][$tenderType]['reference_code'] ?? null
                );
            }
            if ($checkout === 'pay' && bccomp($checkoutTotal, $terms['total'], $terms['scale']) !== 0) {
                $data['payments'][$adjustment] = $this->registerPayment(
                    $adjustment, bcsub($checkoutTotal, $terms['total'], $terms['scale']), CASH_ADJUSTMENT_TRUE
                );
            }
            $totals['payment_total'] = $settlement['paid'];
            $totals['payments_cover_total'] = $checkout === 'pay';
            $totals['amount_due'] = $settlement['due'];
            $totals['cash_amount_due'] = $settlement['due'];
        }
        $data['subtotal'] = $totals['subtotal'];
        $data['total'] = $totals['total'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_rounding'] = $this->session->get('cash_rounding');
        $data['cash_mode'] = $this->session->get('cash_mode');
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];
        if ($checkout !== null) {
            $data['cash_mode'] = $checkoutMethod === 'cash' && $checkout === 'pay';
            $data['total'] = $checkout === 'credit' ? $terms['total'] : $checkoutTotal;
        }

        // Prevent negative total sales (fraud/theft vector) - returns can have negative totals for legitimate refunds
        if ($this->sale_lib->get_mode() != 'return' && bccomp($totals['total'], '0') < 0) {
            $data['error'] = lang('Sales.negative_total_invalid');
            return $this->reload($data);
        }

        $managedReturn = $this->sale_lib->is_return_mode();
        $returnTotal = null;
        if ($managedReturn) {
            $signedTotal = (string)$totals['total'];
            if (!$this->employee->has_grant('sales_delete', $employeeId)
                || $this->sale_lib->getReturnOriginalSaleId() <= 0
                || $this->sale_lib->getReturnRequestKey() === null
                || count($data['cart']) === 0
                || !preg_match('/\A-[0-9]{1,13}(?:\.[0-9]{1,2}0*|\.0+)?\z/D', $signedTotal)) {
                $data['error'] = lang('Sales.not_authorized');
                return $this->reload($data);
            }
            foreach ($data['cart'] as $returnLine) {
                if (!$this->stock_location->is_allowed_location((int)$returnLine['item_location'], 'sales')) {
                    return $this->reload(['error' => lang('Sales.not_authorized')]);
                }
            }
            if ($data['payments'] !== []) return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
            $returnTotal = bcsub('0', $signedTotal, 2);
            $postedReturnKey = $this->request->getPost('return_request_key');
            if (!is_string($postedReturnKey) || !hash_equals((string)$this->sale_lib->getReturnRequestKey(), $postedReturnKey)) {
                return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
            }
            $returnReview = $this->request->getPost('return_review');
            $returnChannel = $this->request->getPost('return_channel') ?? '';
            $returnReference = $this->request->getPost('return_reference') ?? '';
            if (!is_string($returnReview) || !is_string($returnChannel) || !is_string($returnReference)) {
                return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
            }
            // Hidden reference is empty for a cash refund; bank requires a real reference.
            $returnSettlement = ['review' => $returnReview, 'channel' => $returnChannel,
                'reference' => trim($returnReference), 'confirmed' => $this->request->getPost('return_confirmed') === '1'];
        }
        // A work order, like a quote, is a suspended estimate rather than a
        // completed sale; an unpriced work order cannot require payment.
        if (!$managedReturn && !$totals['payments_cover_total'] && !$invoiceCheckout
            && !$this->sale_lib->is_quote_mode() && !$this->sale_lib->is_work_order_mode()) {
            $data['error'] = lang('Sales.amount_due_not_covered');
            return $this->reload($data);
        }

        if ($this->sale_lib->get_mode() === 'return') {
            $error = $this->validateGiftcardCreditForReturn($data['payments'], $totals['total']);
            if ($error !== null) {
                $data['error'] = $error;
                return $this->reload($data);
            }
        }

        if ($data['cash_mode']) {
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['amount_due'] = $totals['amount_due'];
        }

        $receivableAmount = null;
        $receivableDueDate = null;
        if ($invoiceCheckout) {
            foreach ($data['payments'] as $payment) {
                if ($payment['payment_type'] === lang('Sales.due')) {
                    $data['error'] = lang('Receivables.due_tender_invalid');

                    return $this->reload($data);
                }
            }

            if (!$totals['payments_cover_total']) {
                if ($customerId <= 0 || $customerInfo === null || !$this->customer->exists($customerId) || !empty($customerInfo->deleted)) {
                    $data['error'] = lang('Receivables.customer_required');

                    return $this->reload($data);
                }
                try {
                    $receivableDueDate = ReceivableDueDate::parse($this->request->getPost('receivable_due_date'), date('Y-m-d'));
                } catch (\InvalidArgumentException) {
                    $data['error'] = lang('ReceivableAging.invalid_initial_date');

                    return $this->reload($data);
                }
                $receivableAmount = number_format(round((float) $data['amount_due'], min(2, totals_decimals()), PHP_ROUND_HALF_UP), 2, '.', '');
            }
        }

        $data['amount_change'] = $managedReturn ? 0 : $data['amount_due'] * -1;

        if ($data['amount_change'] > 0) {
            // Save cash refund to the cash payment transaction if found, if not then add as new Cash transaction

            if (array_key_exists(lang('Sales.cash'), $data['payments'])) {
                $data['payments'][lang('Sales.cash')]['cash_refund'] = $data['amount_change'];
            } else {
                $payment = [
                    lang('Sales.cash') => [
                        'payment_type'   => lang('Sales.cash'),
                        'payment_amount' => 0,
                        'cash_refund'    => $data['amount_change']
                    ]
                ];

                $data['payments'] += $payment;
            }
        }

        $data['print_price_info'] = true;
        $requestKey ??= $this->inventoryRequestKey();
        $stockShortfall = null;

        if ($invoiceCheckout) {
            $invoiceFormat = $this->config['sales_invoice_format'];

            // A preview number is not a reservation. The model allocates
            // the final number inside the same transaction as the invoice.
            $automaticInvoiceFormat = $invoiceNumber === null || $invoiceNumber === '' ? (string) $invoiceFormat : null;
            $data['invoice_number'] = $invoiceNumber;
            $data['sale_status']    = COMPLETED;
            $saleType               = SALE_TYPE_INVOICE;

            $invoiceType = $this->config['invoice_type'];
            if (!Sale_lib::isValidInvoiceType($invoiceType)) {
                $invoiceType = 'invoice';
            }
            $invoiceView = $invoiceType;

            $data['sale_id_num'] = $this->sale->save_value(
                $saleId,
                $data['sale_status'],
                $data['cart'],
                $customerId,
                $employeeId,
                $data['comments'],
                $invoiceNumber,
                $workOrderNumber,
                $quoteNumber,
                $saleType,
                $data['payments'],
                $data['dinner_table'],
                $taxDetails,
                $receivableAmount,
                receivableDueDate: $receivableDueDate,
                inventoryRequestKey: $requestKey,
                inventoryRequestSignature: $requestSignature,
                stockShortfall: $stockShortfall,
                stockExceptionReason: $stockExceptionReason,
                automaticInvoiceFormat: $automaticInvoiceFormat,
                issuedInvoiceNumber: $invoiceNumber,
            );
            $data['sale_id']        = 'POS ' . $data['sale_id_num'];
            $data['invoice_number'] = $invoiceNumber;

            $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);

            if ($data['sale_id_num'] === INVOICE_NUMBER_CONFLICT) {
                return $this->reload(['error' => lang('Sales.invoice_number_duplicate', [$invoiceNumber ?? $invoiceFormat])]);
            }
            if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                $data['error_message'] = lang('Sales.insufficient_giftcard_balance');

                return $this->reload($data);
            }
            if ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                $data['error_message'] = lang('Sales.insufficient_reward_points');

                return $this->reload($data);
            }
            if ($data['sale_id_num'] === CASH_DRAWER_SHIFT_REQUIRED) {
                return $this->reload(['error' => lang('CashDrawers.error_shift_required'), 'cash_shift_required' => true]);
            }
            if ($data['sale_id_num'] === RETAIL_PRICE_REVIEW_REQUIRED) {
                return $this->reload();
            }
            if ($data['sale_id_num'] === INSUFFICIENT_STOCK) {
                return $this->reload(['error' => $this->stockShortfallMessage($stockShortfall)]);
            }
            if ($data['sale_id_num'] === NEW_ENTRY) {
                $data['error_message'] = lang('Sales.transaction_failed');

                return $this->reload($data);
            }

            $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
            $pluginData      = decodePluginData($this->request->getPost('plugin_data'));
            triggerPluginEvent('sale_completed', $data['sale_id_num'], $saleType, $pluginData);

            $this->sale_lib->clear_all();

            return $checkout !== null ? $this->registerReceipt($data) : $this->documentView($data, $invoiceView);
        }
        if ($this->sale_lib->is_work_order_mode()) {

            if (!($data['price_work_orders'] == 1)) {
                $data['print_price_info'] = false;
            }

            $data['sales_work_order'] = lang('Sales.work_order');
            $data['work_order_number_label'] = lang('Sales.work_order_number');

            if ($workOrderNumber == null) {
                // Generate work order number
                $workOrderFormat = $this->config['work_order_format'];
                $workOrderNumber = $this->token_lib->render($workOrderFormat);
            }

            if ($saleId == NEW_ENTRY && $this->sale->check_work_order_number_exists($workOrderNumber)) {
                $data['error'] = lang('Sales.work_order_number_duplicate');
                return $this->reload($data);
            } else {
                $data['work_order_number'] = $workOrderNumber;
                $data['sale_status'] = SUSPENDED;
                $saleType = SALE_TYPE_WORK_ORDER;

                $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails);

                if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                    $data['error_message'] = lang('Sales.insufficient_giftcard_balance');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                    $data['error_message'] = lang('Sales.insufficient_reward_points');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] === CASH_DRAWER_SHIFT_REQUIRED) {
                    return $this->reload(['error' => lang('CashDrawers.error_shift_required'), 'cash_shift_required' => true]);
                } elseif ($data['sale_id_num'] === RETAIL_PRICE_REVIEW_REQUIRED) {
                    return $this->reload();
                } elseif ($data['sale_id_num'] === INSUFFICIENT_STOCK) {
                    return $this->reload(['error' => $this->stockShortfallMessage($stockShortfall)]);
                } elseif ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error_message'] = lang('Sales.transaction_failed');
                    return $this->reload($data);
                }

                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);

                $data['barcode'] = null;

                $this->sale_lib->clear_all();
                return $this->documentView($data, 'work_order');
            }
        } elseif ($this->sale_lib->is_quote_mode()) {
            $data['sales_quote'] = lang('Sales.quote');
            $data['quote_number_label'] = lang('Sales.quote_number');

            if ($quoteNumber == null) {
                // Generate quote number
                $quoteFormat = $this->config['sales_quote_format'];
                $quoteNumber = $this->token_lib->render($quoteFormat);
            }

            if ($saleId == NEW_ENTRY && $this->sale->check_quote_number_exists($quoteNumber)) {
                $data['error'] = lang('Sales.quote_number_duplicate');
                return $this->reload($data);
            } else {
                $data['quote_number'] = $quoteNumber;
                $data['sale_status'] = SUSPENDED;
                $saleType = SALE_TYPE_QUOTE;

                $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails);

                if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                    $data['error_message'] = lang('Sales.insufficient_giftcard_balance');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                    $data['error_message'] = lang('Sales.insufficient_reward_points');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] === CASH_DRAWER_SHIFT_REQUIRED) {
                    return $this->reload(['error' => lang('CashDrawers.error_shift_required'), 'cash_shift_required' => true]);
                } elseif ($data['sale_id_num'] === RETAIL_PRICE_REVIEW_REQUIRED) {
                    return $this->reload();
                } elseif ($data['sale_id_num'] === INSUFFICIENT_STOCK) {
                    return $this->reload(['error' => $this->stockShortfallMessage($stockShortfall)]);
                } elseif ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error_message'] = lang('Sales.transaction_failed');
                    return $this->reload($data);
                }

                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);
                $data['barcode'] = null;

                $this->sale_lib->clear_all();
                return $this->documentView($data, 'quote');
            }
        } else {
            // Save the data to the sales table
            $data['sale_status'] = COMPLETED;
            if ($this->sale_lib->is_return_mode()) {
                $saleType = SALE_TYPE_RETURN;
            } else {
                $saleType = SALE_TYPE_POS;
            }

            $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails, null,
                $managedReturn ? $this->sale_lib->getReturnOriginalSaleId() : null, $returnTotal,
                $managedReturn ? $this->sale_lib->getReturnRequestKey() : null, inventoryRequestKey: $managedReturn ? null : $requestKey, inventoryRequestSignature: $managedReturn ? null : $requestSignature, stockShortfall: $stockShortfall, stockExceptionReason: $stockExceptionReason, returnSettlement: $returnSettlement ?? null);

            $data['sale_id'] = 'POS ' . $data['sale_id_num'];

            $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);

            if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                $data['error_message'] = lang('Sales.insufficient_giftcard_balance');
                return $this->reload($data);
            } elseif ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                $data['error_message'] = lang('Sales.insufficient_reward_points');
                return $this->reload($data);
            } elseif ($data['sale_id_num'] === CASH_DRAWER_SHIFT_REQUIRED) {
                return $this->reload(['error' => lang('CashDrawers.error_shift_required'), 'cash_shift_required' => true]);
            } elseif ($data['sale_id_num'] === RETAIL_PRICE_REVIEW_REQUIRED) {
                return $this->reload();
            } elseif ($data['sale_id_num'] === LINKED_RETURN_REVIEW_REQUIRED) {
                return $this->reload(['error' => lang('LinkedReturn.invalid_review')]);
            } elseif ($data['sale_id_num'] === LINKED_RETURN_CASH_INSUFFICIENT) {
                return $this->reload(['error' => lang('LinkedReturn.insufficient_cash')]);
            } elseif ($data['sale_id_num'] === INSUFFICIENT_STOCK) {
                return $this->reload(['error' => $this->stockShortfallMessage($stockShortfall)]);
            } elseif ($data['sale_id_num'] == NEW_ENTRY) {
                $data['error_message'] = lang('Sales.transaction_failed');
                return $this->reload($data);
            } else {
                if ($managedReturn) {
                    $data['payments'] = $this->sale->getSalePayments($data['sale_id_num'])->getResultArray();
                    $data['original_sale_id'] = $this->sale_lib->getReturnOriginalSaleId();
                }
                $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);

                // Validate receipt template to prevent path traversal
                $receiptTemplate = $this->config['receipt_template'] ?? '';
                if (!Sale_lib::isValidReceiptTemplate($receiptTemplate)) {
                    $receiptTemplate = 'receipt_default';
                }
                $data['receipt_template_view'] = $receiptTemplate;

                $pluginData = decodePluginData($this->request->getPost('plugin_data'));
                if ($this->sale_lib->is_return_mode()) {
                    $originalSaleId = $this->sale_lib->getReturnOriginalSaleId();
                    triggerPluginEvent('return_completed', $data['sale_id_num'], $originalSaleId, $pluginData);
                } else {
                    triggerPluginEvent('sale_completed', $data['sale_id_num'], $saleType, $pluginData);
                }

                $this->sale_lib->clear_all();
                return $checkout !== null ? $this->registerReceipt($data) : $this->receiptView($data);
            }
        }
    }

    /** Server-only preview. Lock and recompute again in Sale::save_value. */
    private function historicalReturnReview(array $cart): ?array
    {
        if (!$this->employee->has_grant('sales_delete', $this->session->get('person_id'))) return null;
        foreach ($cart as $line) {
            if (!$this->stock_location->is_allowed_location((int)$line['item_location'], 'sales')) return null;
        }
        return Linked_sale_return::authorize(db_connect(), $this->sale_lib->getReturnOriginalSaleId(),
            $this->sale_lib->get_customer(), $cart, null, false);
    }

    private function applyHistoricalReturn(array &$data, array &$totals, array $review): void
    {
        $historical=$review['historical'];
        foreach ($data['cart'] as &$item) {
            $line=$review['lines'][$item['return_original_line']];
            $item['discounted_total']=bcsub('0',$line['net'],4);
            $item['total']=bcsub('0',$line['gross'],4);
            $item['taxed_flag']=bccomp(bcadd($line['included'],$line['excluded'],4),'0',4)>0
                ? lang('Sales.taxed_ind') : lang('Sales.nontaxed_ind');
        }
        unset($item);
        $totals['prediscount_subtotal']=bcsub('0',$historical['gross'],4);
        $totals['subtotal']=bcsub($historical['included'],$historical['net'],4);
        $totals['total']=bcsub('0',$historical['amount'],2);
        $totals['cash_total']=$totals['total'];
        $totals['amount_due']=$totals['cash_amount_due']=$totals['total'];
        $totals['tax_total']=bcsub('0',$historical['excluded'],4);
        $data['discount']=bcsub($historical['net'],$historical['gross'],4);
    }

    private function registerCheckoutTerms(array $totals, array $payments): array
    {
        $onlyCash = true;
        foreach ($payments as $payment) {
            if (!in_array($payment['payment_type'], [lang('Sales.cash'), lang('Sales.cash_adjustment')], true)) {
                $onlyCash = false;
            }
        }
        $scale = min(2, totals_decimals());
        // Apply the existing register rounding at display precision, not the price list rounding.
        $money = static fn ($value): string => number_format(round((float) $value, $scale, PHP_ROUND_HALF_UP), $scale, '.', '');
        $total = $money($totals['total']);
        $cashTotal = $money($onlyCash ? $totals['cash_total'] : $totals['total']);
        $paid = $money($totals['payment_total']);
        return [
            'total' => $total, 'cash_total' => $cashTotal, 'paid' => $paid, 'scale' => $scale,
            'review' => hash('sha256', serialize([
                $this->sale_lib->get_cart(), $this->sale_lib->get_customer(), $payments, $total, $cashTotal, $scale,
            ])),
        ];
    }

    private function registerPayment(string $type, string $amount, int $adjustment = CASH_ADJUSTMENT_FALSE, ?string $reference = null): array
    {
        return [
            'payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => 0,
            'cash_adjustment' => $adjustment, 'reference_code' => $reference,
        ];
    }

    private function registerReceipt(array $data): string
    {
        $data['compact_checkout'] = true;
        $data['receipt_template_view'] = 'receipt_58mm';
        return $this->receiptView($data);
    }

    /** Prepare the document from committed data, not from the receipt's HTML or a new sale request. */
    private function receiptView(array $data): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $data['nativeReceipt'] = null;
        $data['checkout_original_due'] = '0';
        if ((int) ($data['sale_status'] ?? -1) !== COMPLETED) {
            $data['receiptPrintError'] = ReceiptPrint::label('not_posted');
            return view('sales/receipt', $data);
        }
        try {
            $id = (int) $data['sale_id_num'];
            $data['receipt_is_return'] = (int) $this->sale->get_sale_type($id) === SALE_TYPE_RETURN;
            $settlement = $data['receipt_is_return'] ? $this->sale->getReceiptReturn($id) : null;
            $receivable = $data['receipt_is_return'] ? null : model(Customer_receivable::class)->dueDateDetails($id);
            $data['checkout_original_due'] = $receivable['original_due'] ?? '0';
            $tenders = $this->sale->getReceiptTenders($id);
            $data['nativeReceipt'] = ReceiptPrint::sale($data, $this->config, $tenders, $receivable, $settlement);
            $data['receipt_return_settlement'] = $settlement;
            if (!$data['receipt_is_return']) {
                // Keep the on-screen preview identical to the committed PDF on reprint.
                $financial = ReceiptPrint::saleSettlement($tenders, $receivable);
                $data['receipt_financial'] = $financial;
                $data['payments'] = $tenders;
                $data['amount_change'] = $financial['change'];
                $data['checkout_original_due'] = $financial['due'];
                if ($financial['documented']) {
                    $data['total'] = $financial['total'];
                }
            }
        } catch (\Throwable $error) {
            // A PDF presentation problem must never turn a committed sale into an apparent failed checkout.
            log_message('error', 'Native receipt preparation failed for sale {id}: {error}', [
                'id' => $data['sale_id_num'] ?? 0, 'error' => $error->getMessage(),
            ]);
        }
        return view('sales/receipt', $data);
    }

    /** A4 document from the authorized saved transaction, with no register mutation. */
    private function documentView(array $data, string $type): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $canonical = SaleDocumentPrint::type($type);
        $data['nativeDocument'] = null;
        try {
            $financial = null;
            if (in_array($canonical, ['invoice','tax_invoice'], true) && (int) ($data['sale_status'] ?? -1) === COMPLETED) {
                $id = (int) $data['sale_id_num'];
                $financial = ReceiptPrint::saleSettlement($this->sale->getReceiptTenders($id), model(Customer_receivable::class)->dueDateDetails($id));
            }
            $data['nativeDocument'] = SaleDocumentPrint::document($data, $this->config, $canonical, $financial);
        } catch (\Throwable $error) {
            log_message('error', 'Native sales document failed for sale {id}: {error}', [
                'id' => $data['sale_id_num'] ?? 0, 'error' => $error->getMessage(),
            ]);
        }
        // Customized views are not shipped with the application. Use the
        // corresponding built-in template if no local customized view exists.
        $view = $type !== $canonical && is_file(APPPATH . 'Views/sales/' . $type . '.php') ? $type : $canonical;
        return view('sales/' . $view, $data);
    }

    /**
     * Email PDF invoice to customer. Used in app/Views/sales/form.php, invoice.php, quote.php, tax_invoice.php and work_order.php
     *
     * @noinspection PhpUnused
     */
    public function postSendPdf(int $saleId, string $type = 'invoice'): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        if (!in_array($type, ['invoice','quote','work_order','receipt'], true) || !$this->sale->exists($saleId)) {
            return $this->response->setStatusCode(404)->setJSON(['success'=>false, 'message'=>lang('Sales.not_authorized')]);
        }
        $registerSession = $this->session->get();
        try {
            $saleData = $this->_load_sale_data($saleId);
        } finally {
            $this->session->remove(array_keys(array_diff_key($this->session->get(), $registerSession)));
            $this->session->set($registerSession);
        }

        $result = false;
        $message = lang('Sales.invoice_no_email');

        if (!empty($saleData['customer_email'])) {
            $to = $saleData['customer_email'];
            $number = (string) ($saleData[$type . "_number"] ?? "");
            $subject = lang('Sales.' . $type) . ' ' . $number;

            $text = $this->config['invoice_email_message'];
            $tokens = [
                new Token_invoice_sequence($number),
                new Token_invoice_count('POS ' . $saleData['sale_id']),
                new Token_customer((array)$saleData)
            ];
            $text = $this->token_lib->render($text, $tokens);
            $saleData['mimetype'] = $this->email_lib->getLogoMimeType();

            // Build img_tag for email views that need it (receipt_email.php)
            $saleData['img_tag'] = $this->email_lib->buildLogoImgTag();

            // Generate email attachment: invoice in PDF format
            $view = Services::renderer();
            $html = $view->setData($saleData)->render("sales/$type" . '_email', $saleData);

            // Load PDF helper
            helper(['dompdf', 'file']);
            // Keep each attachment isolated (concurrent requests must not
            // overwrite another customer's document), and remove private data
            // immediately after attempting delivery. Preserve the friendly name.
            $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pos-mail-' . bin2hex(random_bytes(16));
            if (mkdir($directory, 0700)) {
                $safeNumber = preg_replace('/[^\p{L}\p{N}._ -]/u', '-', $number) ?? '';
                $safeName = preg_replace('/[^\p{L}\p{N}._ -]/u', '-', lang('Sales.' . $type)) ?? 'document';
                $filename = $directory . DIRECTORY_SEPARATOR . $safeName . '-' . mb_substr($safeNumber, 0, 80) . '.pdf';
                try {
                    if (file_put_contents($filename, create_pdf($html)) !== false) {
                        $result = $this->email_lib->sendEmail($to, $subject, $text, $filename);
                    }
                } finally {
                    if (is_file($filename)) unlink($filename);
                    rmdir($directory);
                }
            }

            $message = lang($result ? "Sales." . $type . "_sent" : "Sales." . $type . "_unsent") . ' ' . $to;
        }

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $saleId]);
    }

    /**
     * Emails sales receipt to customer. Used in app/Views/sales/receipt.php
     *
     * @noinspection PhpUnused
     */
    public function postSendReceipt(int $saleId): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleData = $this->_load_sale_data($saleId);

        $result = false;
        $message = lang('Sales.receipt_no_email');

        if (!empty($saleData['customer_email'])) {
            $saleData['barcode'] = $this->barcode_lib->generate_receipt_barcode($saleData['sale_id']);
            $saleData['img_tag'] = $this->email_lib->buildLogoImgTag();

            $to = $saleData['customer_email'];
            $subject = lang('Sales.receipt');

            $view = Services::renderer();
            $text = $view->setData($saleData)->render('sales/receipt_email');

            $result = $this->email_lib->sendEmail($to, $subject, $text);

            $message = lang($result ? 'Sales.receipt_sent' : 'Sales.receipt_unsent') . ' ' . $to;
        }

        $this->sale_lib->clear_all();

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $saleId]);
    }

    private function _load_customer_data(int $customer_id, array &$data, bool $stats = false): array|string|stdClass|null
    {
        $customer_info = '';

        if ($customer_id != NEW_ENTRY) {
            $customer_info = $this->customer->getInfo($customer_id);
            $data['customer_id'] = $customer_id;

            if (!empty($customer_info->company_name)) {
                $data['customer'] = $customer_info->company_name;
            } else {
                $data['customer'] = $customer_info->first_name . ' ' . $customer_info->last_name;
            }

            $data['first_name'] = $customer_info->first_name;
            $data['last_name'] = $customer_info->last_name;
            $data['customer_email'] = $customer_info->email;
            $data['customer_address'] = $customer_info->address_1;

            if (!empty($customer_info->zip) || !empty($customer_info->city)) {
                $data['customer_location'] = $customer_info->zip . ' ' . $customer_info->city . "\n" . $customer_info->state;
            } else {
                $data['customer_location'] = '';
            }

            $data['customer_account_number'] = $customer_info->account_number;
            $data['customer_discount'] = $customer_info->discount;
            $data['customer_discount_type'] = $customer_info->discount_type;
            $package_id = $this->customer->getInfo($customer_id)->package_id;

            if ($package_id != null) {
                $package_name = $this->customer_rewards->get_name($package_id);
                $points = $this->customer->getInfo($customer_id)->points;
                $data['customer_rewards']['package_id'] = $package_id;
                $data['customer_rewards']['points'] = empty($points) ? 0 : $points;
                $data['customer_rewards']['package_name'] = $package_name;
            }

            if ($stats && $this->employee->has_grant('reports_sales', $this->session->get('person_id'))) {
                $cust_stats = $this->customer->get_stats($customer_id);
                $data['customer_total'] = empty($cust_stats) ? 0 : $cust_stats->total;
            }

            $data['customer_info'] = implode("\n", [
                $data['customer'],
                $data['customer_address'],
                $data['customer_location']
            ]);

            if ($data['customer_account_number']) {
                $data['customer_info'] .= "\n" . lang('Sales.account_number') . ": " . $data['customer_account_number'];
            }

            if ($customer_info->tax_id != '') {
                $data['customer_info'] .= "\n" . lang('Sales.tax_id') . ": " . $customer_info->tax_id;
            }
            $data['tax_id'] = $customer_info->tax_id;
        }

        return $customer_info;
    }

    private function _load_sale_data($saleId): array
    {
        $this->sale_lib->clear_all();
        $cash_rounding = $this->sale_lib->reset_cash_rounding();
        $data['cash_rounding'] = $cash_rounding;

        $sale_info = $this->sale->getInfo($saleId)->getRowArray();
        $this->sale_lib->copy_entire_sale($saleId);
        $data = [];
        $data['cart'] = $this->sale_lib->get_cart();
        $data['payments'] = $this->sale_lib->getPayments();
        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        $data['taxes'] = $this->sale->get_sales_taxes($saleId);
        foreach ($data['taxes'] as &$historicalTax) $historicalTax['tax_type'] = (string)$historicalTax['tax_type'];
        unset($historicalTax);
        $tax_details = [$data['taxes'], []];
        $taxedLines = db_connect()->table('sales_items_taxes')->select('line')
            ->where('sale_id', $saleId)->where('item_tax_amount !=',0)->get()->getResultArray();
        $taxedLines = array_column($taxedLines,'line');
        foreach ($data['cart'] as &$item) {
            $item['taxed_flag']=in_array((int)($item['stored_sale_line']??-1),array_map('intval',$taxedLines),true)
                ? lang('Sales.taxed_ind') : lang('Sales.nontaxed_ind');
        }
        unset($item);
        $data['discount'] = $this->sale_lib->get_discount();
        $data['transaction_time'] = to_datetime(strtotime($sale_info['sale_time']));
        $data['transaction_date'] = to_date(strtotime($sale_info['sale_time']));
        $data['show_stock_locations'] = $this->stock_location->showLocations('sales');

        $data['include_hsn'] = (bool)$this->config['include_hsn'];

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);
        $this->session->set('cash_adjustment_amount', $totals['cash_adjustment_amount']);
        $data['subtotal'] = $totals['subtotal'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_mode'] = $this->session->get('cash_mode');
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        if ($data['cash_mode'] && ($data['selected_payment_type'] === lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $employee_info = $this->employee->getInfo($this->sale_lib->get_employee());
        $data['employee'] = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);
        $this->_load_customer_data($this->sale_lib->get_customer(), $data);

        $data['sale_id_num'] = $saleId;
        $data['sale_id'] = 'POS ' . $saleId;
        $data['comments'] = $sale_info['comment'];
        $data['invoice_number'] = $sale_info['invoice_number'];
        $data['quote_number'] = $sale_info['quote_number'];
        $data['work_order_number'] = $this->sale_lib->get_work_order_number();
        $data['sale_type'] = (int) $sale_info['sale_type'];
        $data['sale_status'] = $sale_info['sale_status'];

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ": " . $this->config['account_number'];
        }
        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ": " . $this->config['tax_id'];
        }

        $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
        $data['print_after_sale'] = false;
        $data['price_work_orders'] = false;

        if ($this->sale_lib->get_mode() == 'sale_invoice') {
            $data['mode_label'] = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_quote') {
            $data['mode_label'] = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_work_order') {
            $data['mode_label'] = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'return') {
            $data['mode_label'] = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label'] = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        $invoice_type = $this->config['invoice_type'];
        if (!Sale_lib::isValidInvoiceType($invoice_type)) {
            $invoice_type = 'invoice';
        }
        $data['invoice_view'] = $invoice_type;

        // Validate receipt template to prevent path traversal
        $receipt_template = $this->config['receipt_template'] ?? '';
        if (!Sale_lib::isValidReceiptTemplate($receipt_template)) {
            $receipt_template = 'receipt_default';
        }
        $data['receipt_template_view'] = $receipt_template;

        return $data;
    }

    private function validateGiftcardCreditForReturn(array $payments, string $total): ?string
    {
        $precision = 0;
        foreach (array_merge([$total], array_column($payments, 'payment_amount')) as $amount) {
            $fraction = explode('.', (string) $amount, 2)[1] ?? '';
            $precision = max($precision, strlen($fraction));
        }

        $giftcardCredit = '0';
        foreach ($payments as $payment) {
            $splitPayment = explode(':', $payment['payment_type'], 2);
            if ($splitPayment[0] === lang('Sales.giftcard') && bccomp((string) $payment['payment_amount'], '0', $precision) < 0) {
                $giftcardCredit = bcsub($giftcardCredit, (string) $payment['payment_amount'], $precision);
            }
        }

        $returnTotal = bccomp($total, '0', $precision) < 0 ? bcmul($total, '-1', $precision) : $total;
        return bccomp($giftcardCredit, $returnTotal, $precision) > 0
            ? lang('Sales.giftcard_credit_exceeds_return')
            : null;
    }

    private function pendingRetailPrices(): array
    {
        return $this->sale_lib->is_return_mode() ? [] : \App\Models\FxRetail::changedCatalogLines(db_connect(), $this->sale_lib->get_cart());
    }

    private function reviewPricesHash(array $cart, array $changed): string
    {
        return hash('sha256', serialize([$cart, $changed, $this->inventoryRequestKey()]));
    }

    public function postReviewRetailPrices(): string|ResponseInterface
    {
        $cart = $this->sale_lib->get_cart();
        $changed = $this->pendingRetailPrices();
        $review = $this->request->getPost('review');
        if ($changed === [] || !is_string($review) || !hash_equals($this->reviewPricesHash($cart, $changed), $review)) {
            return $this->reload();
        }

        foreach ($changed as $index => $quote) {
            $line = &$cart[$index];
            if (!$this->stock_location->is_allowed_location((int) $line['item_location'], 'sales')) {
                return $this->reload(['error' => lang('Sales.not_authorized')]);
            }
            if ((int) $line['discount_type'] === FIXED
                && bccomp((string) $line['discount'], bcmul(ltrim((string) $line['quantity'], '-'), $quote['unit_price'], 10), 10) > 0) {
                return $this->reload(['error' => lang('Sales.discount_exceeds_item_total')]);
            }
            $line['price']               = $quote['unit_price'];
            $line['fx_catalog_price']    = $quote['base_catalog_price'] ?? $quote['unit_price'];
            $line['fx_catalog_revision'] = $quote['fx_retail_revision'];
            $line['total']               = $this->sale_lib->get_item_total($line['quantity'], $line['price'], $line['discount'], (int) $line['discount_type']);
            $line['discounted_total']    = $this->sale_lib->get_item_total($line['quantity'], $line['price'], $line['discount'], (int) $line['discount_type'], true);
            unset($line);
        }

        $this->sale_lib->set_cart($cart);
        $this->sale_lib->empty_payments();
        $this->sale_lib->clear_cash_flags();
        $this->sale_lib->clear_giftcard_remainder();
        $this->sale_lib->clear_rewards_remainder();
        $this->session->remove('inventory_sale_request_key');

        return $this->reload();
    }

    private function inventoryRequestKey(): string
    {
        $key = $this->session->get('inventory_sale_request_key');
        if (!is_string($key)) {
            $key = bin2hex(random_bytes(16));
            $this->session->set('inventory_sale_request_key', $key);
        }

        return $key;
    }

    private function reload(array $data = []): ResponseInterface|string
    {
        $data['inventory_request_key'] = $this->inventoryRequestKey();
        $data['can_stock_exception'] = $this->employee->has_grant(InventoryScopedPolicy::EXCEPTION_PERMISSION, (int) $this->session->get('person_id'));
        $saleId = $this->session->get('sale_id');

        if ($saleId == '') {
            $saleId = NEW_ENTRY;
            $this->session->set('sale_id', NEW_ENTRY);
        }
        $cash_rounding = $this->sale_lib->reset_cash_rounding();

        // cash_rounding indicates only that the site is configured for cash rounding
        $data['cash_rounding'] = $cash_rounding;

        $data['cart'] = $this->sale_lib->get_cart();
        $data['fx_price_changes'] = $this->pendingRetailPrices();
        if ($data['fx_price_changes'] !== []) {
            $data['fx_price_review'] = $this->reviewPricesHash($data['cart'], $data['fx_price_changes']);
        }
        $customer_info = $this->_load_customer_data($this->sale_lib->get_customer(), $data, true);

        $data['modes'] = $this->sale_lib->get_register_mode_options();
        $data['mode']  = $this->sale_lib->get_mode();
        if ($data['mode'] !== 'return' && SaleSourceCost::cartEnabled($this->config) && $this->canDisplaySourceCost()) {
            $data['source_cost_labels'] = (new SaleSourceCost())->cart($data['cart']);
        }

        $data['modes']['sale'] = lang('SalesCheckout.new_sale');
        if ($data['mode'] !== 'sale_invoice') {
            unset($data['modes']['sale_invoice']);
        }
        $data['selected_table'] = $this->sale_lib->get_dinner_table();
        $data['empty_tables'] = $this->sale_lib->get_empty_tables($data['selected_table']);
        $data['stock_locations'] = $this->stock_location->get_allowed_locations('sales');
        $data['stock_location'] = $this->sale_lib->get_sale_location();
        $data['tax_exclusive_subtotal'] = $this->sale_lib->get_subtotal(true, true);
        $returnPreview = $data['mode'] === 'return' && $data['cart'] !== []
            ? $this->historicalReturnReview($data['cart']) : null;
        $tax_details = $data['mode'] === 'return'
            ? ($returnPreview['historical']['taxDetails'] ?? [[],[]])
            : $this->tax_lib->get_taxes($data['cart']);
        $data['taxes'] = $tax_details[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['payments'] = $this->sale_lib->getPayments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);
        if ($returnPreview !== null) $this->applyHistoricalReturn($data, $totals, $returnPreview);

        if ($data['mode'] === 'sale' && $data['cart'] !== []) {
            $data['checkout_terms'] = $this->registerCheckoutTerms($totals, $data['payments']);
        }
        if ($data['mode'] === 'return' && $data['cart'] !== []) {
            $data['return_original_id'] = $this->sale_lib->getReturnOriginalSaleId();
            $data['return_request_key'] = $this->sale_lib->getReturnRequestKey();
            $data['return_review'] = $data['payments'] === [] ? $returnPreview : null;
        }
        $data['item_count'] = $totals['item_count'];
        $data['total_units'] = $totals['total_units'];
        $data['subtotal'] = $totals['subtotal'];
        $data['total'] = $totals['total'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];

        // cash_mode indicates whether this sale is going to be processed using cash_rounding
        $cash_mode = $this->session->get('cash_mode');
        $data['cash_mode'] = $cash_mode;
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['total_discount']       = $totals['total_discount'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        if ($data['cash_mode'] && ($data['selected_payment_type'] == lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $data['comment'] = $this->sale_lib->get_comment();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();

        if ($customer_info && $this->config['customer_reward_enable']) {
            $data['payment_options'] = $this->sale->get_payment_options(true, true);
        } else {
            $data['payment_options'] = $this->sale->get_payment_options();
        }

        $data['payment_options'] = SaleTenderPolicy::registerOptions($this->config, $data['payment_options']);
        if (!isset($data['payment_options'][$data['selected_payment_type']])) {
            $data['selected_payment_type'] = lang('Sales.cash');
        }
        $data['checkout_bank_enabled'] = SaleTenderPolicy::enabled($this->config, 'bank');
        $data['checkout_check_enabled'] = SaleTenderPolicy::enabled($this->config, 'check');
        $data['reference_code_payment_types'] = get_reference_code_payment_types();

        $data['items_module_allowed'] = $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);
        $data['change_price'] = $this->employee->has_grant('sales_change_price', $this->employee->get_logged_in_employee_info()->person_id);

        $temp_invoice_number = $this->sale_lib->get_invoice_number();
        $invoice_format = $this->config['sales_invoice_format'];

        if ($temp_invoice_number == null || $temp_invoice_number == '') {
            $temp_invoice_number = $this->token_lib->render($invoice_format, [], false);
        }

        $data['invoice_number'] = $temp_invoice_number;

        $data['print_after_sale'] = $this->sale_lib->is_print_after_sale();
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();

        $data['pos_mode'] = $data['mode'] == 'sale' || $data['mode'] == 'return';

        $data['quote_number'] = $this->sale_lib->get_quote_number();
        $data['work_order_number'] = $this->sale_lib->get_work_order_number();
        $data['keyboardShortcuts'] = $this->sale_lib->getKeyShortcuts();

    
        if ($this->sale_lib->get_mode() == 'sale_invoice') {
            $data['mode_label'] = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_quote') {
            $data['mode_label'] = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_work_order') {
            $data['mode_label'] = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'return') {
            $data['mode_label'] = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label'] = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        return view("sales/register", $data);
    }

    /**
     * Load the sales receipt for a sale. Used in app/Views/sales/form.php
     *
     * @return string
     * @noinspection PhpUnused
     */
    public function getReceipt(int $saleId): string|ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        if (!$this->sale->exists($saleId)) {
            return $this->response->setStatusCode(404);
        }

        // The historical loader uses the session-driven register as scratch
        // space. Its state must not replace an unrelated, unfinished sale.
        // Session::get() omits flash and temporary values.
        $registerSession = $this->session->get();
        try {
            $data = $this->_load_sale_data($saleId);
            $data['original_sale_id'] = $this->sale->getReturnOriginalId($saleId);
        } finally {
            $added = array_keys(array_diff_key($this->session->get(), $registerSession));
            $this->session->remove($added);
            $this->session->set($registerSession);
        }

        return $this->request->getGet('compact') === '1' && $data['original_sale_id'] === 0
            && (int) $data['sale_status'] === COMPLETED
            ? $this->registerReceipt($data) : $this->receiptView($data);
    }

    /**
     * Loads the sales invoice for a sale. Used in app/Views/sales/form.php
     *
     * @return string
     * @noinspection PhpUnused
     */
    public function getInvoice(int $saleId): string|ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        if (!$this->sale->exists($saleId)) {
            return $this->response->setStatusCode(404);
        }

        $registerSession = $this->session->get();
        try {
            $data = $this->_load_sale_data($saleId);
        } finally {
            $this->session->remove(array_keys(array_diff_key($this->session->get(), $registerSession)));
            $this->session->set($registerSession);
        }

        // Historical drafts must not be mislabeled as finalized invoices.
        // A historical work order has no persisted show-price preference, so
        // use the safe no-price view. Reprinting never enables draft deletion.
        $data['historicalDocument'] = true;
        $data['email_receipt'] = false;
        $data['print_after_sale'] = false;
        $data['sales_work_order'] = lang('Sales.work_order');
        $data['work_order_number_label'] = lang('Sales.work_order_number');
        $data['print_price_info'] = false;
        $type = match ($data['sale_type']) {
            SALE_TYPE_QUOTE => 'quote',
            SALE_TYPE_WORK_ORDER => 'work_order',
            default => $data['invoice_view'],
        };
        return $this->documentView($data, $type);
    }

    /** A register mutation must be authorized for every stock location of the document. */
    private function saleLocationsAllowed(int $saleId): bool
    {
        if (!$this->sale->exists($saleId)) {
            return false;
        }
        foreach ($this->sale->getSaleItems($saleId)->getResultArray() as $line) {
            if (!$this->stock_location->is_allowed_location((int) $line['item_location'], 'sales')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Edits an existing sale or work order. Used in app/Views/sales/form.php
     *
     * @return string
     * @throws ReflectionException
     */
    public function getEdit(int $saleId): string|ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        if (!$this->saleLocationsAllowed($saleId)) {
            return $this->response->setStatusCode(404);
        }

        if (model(Customer_receivable::class)->containsAny([$saleId])) {
            return redirect()->to(site_url('sales/invoice/' . $saleId));
        }

        $data = [];

        $saleInfo = $this->sale->getInfo($saleId)->getRowArray();
        $data['selected_customer_id'] = $saleInfo['customer_id'];
        $data['selected_customer_name'] = $saleInfo['customer_name'];
        $employeeInfo = $this->employee->getInfo($saleInfo['employee_id']);
        $data['selected_employee_id'] = $saleInfo['employee_id'];
        $data['selected_employee_name'] = $employeeInfo->first_name . ' ' . $employeeInfo->last_name;
        $db = db_connect();
        $data['is_customer_receivable'] = $db->tableExists('customer_receivables')
            && $db->table('customer_receivables')->where('sale_id', $saleId)->countAllResults() === 1;
        $data['sale_info'] = $saleInfo;
        $balanceDue = round($saleInfo['amount_due'] - $saleInfo['amount_tendered'] + $saleInfo['cash_refund'], totals_decimals(), PHP_ROUND_HALF_UP);

        if (!$this->sale_lib->reset_cash_rounding() && $balanceDue < 0) {
            $balanceDue = 0;
        }

        $data['payments'] = [];

        foreach ($this->sale->getSalePayments($saleId)->getResult() as $payment) {
            foreach (get_object_vars($payment) as $property => $value) {
                $payment->$property = $value;
            }
            $data['payments'][] = $payment;
        }

        $data['payment_type_new'] = PAYMENT_TYPE_UNASSIGNED;
        $data['payment_amount_new'] = $balanceDue;

        $data['balance_due'] = $balanceDue != 0;

        // Don't allow gift card to be a payment option in a sale transaction edit because it's a complex change
        $paymentOptions = $this->sale->get_payment_options(false);

        if ($this->sale_lib->reset_cash_rounding()) {
            $paymentOptions[lang('Sales.cash_adjustment')] = lang('Sales.cash_adjustment');
        }

        $data['payment_options'] = $paymentOptions;
        $data['reference_code_payment_types'] = get_reference_code_payment_types();

        // Set up a slightly modified list of payment types for new payment entry
        $paymentOptions["--"] = lang('Common.none_selected_text');

        $data['new_payment_options'] = SaleTenderPolicy::registerOptions($this->config, $paymentOptions);

        return view('sales/form', $data);
    }

    /**
     * @throws ReflectionException
     */
    public function postDelete(int $saleId = NEW_ENTRY, bool $updateInventory = true): ResponseInterface
    {
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $hasGrant = $this->employee->has_grant('sales_delete', $employeeId);

        if (!$hasGrant) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $saleIds = $saleId == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$saleId];

            if (!is_array($saleIds) || $saleIds === []) {
                return $this->response->setStatusCode(422);
            }
            foreach ($saleIds as $id) {
                if (!$this->saleLocationsAllowed((int) $id)) {
                    return $this->response->setStatusCode(404);
                }
            }

            if (model(Customer_receivable::class)->containsAny((array)$saleIds)) {
                return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('Receivables.use_ledger')]);
            }
            if ($this->sale->hasPostedSale((array) $saleIds)) {
                return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('InventoryScoped.sale_correction')]);
            }


            if ($this->sale->delete_list($saleIds, $employeeId, $updateInventory)) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Sales.successfully_deleted') . ' ' . count($saleIds) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $saleIds
                ]);
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_deleted')]);
            }
        }
    }

    public function restore(int $saleId = NEW_ENTRY, bool $updateInventory = true): ResponseInterface
    {
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $hasGrant = $this->employee->has_grant('sales_delete', $employeeId);

        if (!$hasGrant) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $saleIds = $saleId == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$saleId];

            if (model(Customer_receivable::class)->containsAny((array)$saleIds)) {
                return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('Receivables.use_ledger')]);
            }
            if ($this->sale->hasPostedSale((array) $saleIds)) {
                return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('InventoryScoped.sale_correction')]);
            }


            if ($this->sale->restore_list($saleIds, $employeeId, $updateInventory)) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Sales.successfully_restored') . ' ' . count($saleIds) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $saleIds
                ]);
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_restored')]);
            }
        }
    }

    /**
     * This saves the sale from the update sale view (sales/form).
     * It only updates the sales table and payments.
     * @throws ReflectionException
     */
    public function postSave(int $saleId = NEW_ENTRY): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        if (!$this->saleLocationsAllowed($saleId)) {
            return $this->response->setStatusCode(404);
        }

        if (model(Customer_receivable::class)->containsAny([$saleId])) {
            return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('Receivables.use_ledger')]);
        }

        $newdate = $this->request->getPost('date', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $submittedEmployeeId = $this->request->getPost('employee_id', FILTER_SANITIZE_NUMBER_INT);
        $originalTime = $this->sale->readOriginalTime($saleId);
        if ($originalTime === null) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => lang('InventoryScoped.sale_missing')]);
        }
        if ($newdate !== null && $newdate !== '') {
            $existingTime = strtotime($originalTime);
            if (!is_string($newdate) || $existingTime === false || to_datetime($existingTime) !== $newdate) {
                return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('InventoryScoped.sale_date_protected')]);
            }
        }

        $saleData = [
            'customer_id'    => $this->request->getPost('customer_id') != '' ? $this->request->getPost('customer_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'comment'        => $this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'invoice_number' => $this->request->getPost('invoice_number') != '' ? $this->request->getPost('invoice_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS) : null
        ];

        if ($this->employee->has_grant('employees', $employeeId)) {
            $saleData['employee_id'] = !empty($submittedEmployeeId) ? $submittedEmployeeId : null;
        }

        // Validate reference_code for the new payment if applicable
        $paymentTypeNewCheck = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $paymentAmountNewCheck = $this->request->getPost('payment_amount_new');
        if (is_string($paymentTypeNewCheck) && !empty($paymentAmountNewCheck)
            && !SaleTenderPolicy::allowsPaymentType($this->config, $paymentTypeNewCheck)) {
            return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('SalesCheckout.tender_unavailable')]);
        }
        if ($paymentTypeNewCheck != PAYMENT_TYPE_UNASSIGNED && !empty($paymentAmountNewCheck)
            && in_array($paymentTypeNewCheck, get_reference_code_payment_types())) {
            $min = (int)($this->config['payment_reference_code_min'] ?? 3);
            $max = (int)($this->config['payment_reference_code_max'] ?? 40);
            $rules = [
                'reference_code_new' => "trim|required|alpha_numeric|min_length[$min]|max_length[$max]",
            ];
            $messages = [
                'reference_code_new' => [
                    'required'      => lang('Sales.must_enter_reference_code'),
                    'alpha_numeric' => lang('Sales.reference_code_invalid_characters'),
                    'min_length'    => lang('Sales.reference_code_length_error'),
                    'max_length'    => lang('Sales.reference_code_length_error'),
                ],
            ];
            if (!$this->validate($rules, $messages)) {
                $errors = $this->validator->getErrors();
                return $this->response->setJSON(['success' => false, 'message' => reset($errors), 'id' => $saleId]);
            }
        }

        // In order to maintain tradition the only element that can change on prior payments is the payment type
        $amountTendered = 0;
        $numberOfPayments = $this->request->getPost('number_of_payments', FILTER_SANITIZE_NUMBER_INT);
        for ($i = 0; $i < $numberOfPayments; ++$i) {
            $isStoredPayment = false;
            $existingPayment = null;
            $paymentId = $this->request->getPost("payment_id_$i", FILTER_SANITIZE_NUMBER_INT);
            $paymentType = $this->request->getPost("payment_type_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $paymentAmount = parse_decimals($this->request->getPost("payment_amount_$i"));
            $refundType = $this->request->getPost("refund_type_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $cashRefund = parse_decimals($this->request->getPost("refund_amount_$i"));

            // Existing payments: amounts must come from the database, not the request.
            // The code comment above states only the payment type may change for past payments.
            if ($paymentId != NEW_ENTRY) {
                $existingPayment = db_connect()->table('sales_payments')
                    ->where('sale_id', $saleId)->where('payment_id', $paymentId)->get()->getRowArray();
                if ($existingPayment) {
                    $paymentAmount = $existingPayment['payment_amount'];
                    $cashRefund = $existingPayment['cash_refund'];
                    $isStoredPayment = true;
                }
            }

            $referenceCode = $this->request->getPost("reference_code_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null;

            $cashAdjustment = $paymentType == lang('Sales.cash_adjustment') ? CASH_ADJUSTMENT_TRUE : CASH_ADJUSTMENT_FALSE;

            if (!$cashAdjustment) {
                $amountTendered += $paymentAmount - $cashRefund;
            }

            // Non-cash positive refund amounts
            if (empty(strstr($refundType, lang('Sales.cash'))) && $cashRefund > 0 && !$isStoredPayment) {
                // Change it to be a new negative payment (a "non-cash refund")
                $paymentType = $refundType;
                $paymentAmount = $paymentAmount - $cashRefund;
                $cashRefund = 0.00;
            }

            if (is_string($paymentType) && $paymentType !== ($existingPayment['payment_type'] ?? null)
                && !SaleTenderPolicy::allowsPaymentType($this->config, $paymentType)) {
                return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('SalesCheckout.tender_unavailable')]);
            }

            $saleData['payments'][] = [
                'payment_id'      => $paymentId,
                'payment_type'    => $paymentType,
                'payment_amount'  => $paymentAmount,
                'cash_refund'     => $cashRefund,
                'cash_adjustment' => $cashAdjustment,
                'employee_id'     => $employeeId,
                'reference_code'  => $referenceCode,
            ];
        }

        $paymentId = NEW_ENTRY;
        $paymentAmountNew = $this->request->getPost('payment_amount_new');
        $paymentType = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $referenceCodeNew = $this->request->getPost('reference_code_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null;

        if ($paymentType != PAYMENT_TYPE_UNASSIGNED && !empty($paymentAmountNew)) {
            $paymentAmount = parse_decimals($paymentAmountNew);
            $cashRefund = 0;
            if ($paymentType == lang('Sales.cash_adjustment')) {
                $cashAdjustment = CASH_ADJUSTMENT_TRUE;
            } else {
                $cashAdjustment = CASH_ADJUSTMENT_FALSE;
                $amountTendered += $paymentAmount;
                $saleInfo = $this->sale->getInfo($saleId)->getRowArray();

                if ($amountTendered > $saleInfo['amount_due']) {
                    $cashRefund = $amountTendered - $saleInfo['amount_due'];
                }
            }

            $saleData['payments'][] = [
                'payment_id'      => $paymentId,
                'payment_type'    => $paymentType,
                'payment_amount'  => $paymentAmount,
                'cash_refund'     => $cashRefund,
                'cash_adjustment' => $cashAdjustment,
                'employee_id'     => $employeeId,
                'reference_code'  => $referenceCodeNew,
            ];
        }

        if ($this->sale->update($saleId, $saleData)) {
            return $this->response->setJSON(['success' => true, 'message' => lang('Sales.successfully_updated'), 'id' => $saleId]);
        } else {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_updated'), 'id' => $saleId]);
        }
    }

    /**
     * This is used to cancel a suspended pos sale, quote.
     * Completed sales (POS Sales or Invoiced Sales) can not be removed from the system
     * Work orders can be canceled but are not physically removed from the sales history.
     * Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postCancel(): ResponseInterface|string
    {
        $saleId = $this->sale_lib->get_sale_id();
        if ($saleId != NEW_ENTRY && $saleId != '') {
            if ($this->sale->getSaleStatus((int) $saleId) !== SUSPENDED || !$this->saleLocationsAllowed((int) $saleId)) {
                return $this->response->setStatusCode(409);
            }
            $sale_type = $this->sale_lib->getSaleType();

            if ($this->config['dinner_table_enable']) {
                $dinner_table = $this->sale_lib->get_dinner_table();
                $this->dinner_table->release($dinner_table);
            }

            if ($sale_type == SALE_TYPE_WORK_ORDER) {
                $this->sale->update_sale_status($saleId, CANCELED);
            } else {
                $this->sale->delete($saleId);
                $this->session->set('sale_id', NEW_ENTRY);
            }
        } else {
            $this->sale_lib->remove_temp_items();
        }

        $this->sale_lib->clear_all();
        return $this->reload();
    }

    /**
     * Discards the suspended sale. Used in app/Views/sales/quote.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postDiscardSuspendedSale(): ResponseInterface|string
    {
        $suspendedId = (int) $this->session->get('suspended_id');
        if ($suspendedId <= 0 || $this->sale->getSaleStatus($suspendedId) !== SUSPENDED
            || !$this->saleLocationsAllowed($suspendedId)) {
            return $this->response->setStatusCode(409);
        }
        $this->sale_lib->clear_all();
        $this->sale->delete_suspended_sale($suspendedId);
        return $this->reload();
    }

    /**
     * Suspend the current sale.
     * If the current sale is already suspended then update the existing suspended sale otherwise create
     * it as a new suspended sale. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postSuspend(): ResponseInterface|string
    {
        if ($this->sale_lib->is_return_mode()) {
            return $this->response->setStatusCode(409)->setBody(lang('Receivables.return_complete_only'));
        }
        $saleId = $this->sale_lib->get_sale_id();
        $dinner_table = $this->sale_lib->get_dinner_table();
        $cart = $this->sale_lib->get_cart();
        foreach ($cart as $line) {
            if (!$this->stock_location->is_allowed_location((int) $line['item_location'], 'sales')) {
                return $this->response->setStatusCode(403);
            }
        }
        if ($saleId != NEW_ENTRY && $saleId !== '' && $saleId !== null
            && ($this->sale->getSaleStatus((int) $saleId) !== SUSPENDED || !$this->saleLocationsAllowed((int) $saleId))) {
            return $this->response->setStatusCode(409);
        }
        $payments = $this->sale_lib->getPayments();
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $customer_id = $this->sale_lib->get_customer();
        $invoice_number = $this->sale_lib->get_invoice_number();
        $work_order_number = $this->sale_lib->get_work_order_number();
        $quote_number = $this->sale_lib->get_quote_number();
        $sale_type = $this->sale_lib->getSaleType();

        if ($sale_type == '') {
            $sale_type = SALE_TYPE_POS;
        }

        $comment = $this->sale_lib->get_comment();
        $sale_status = SUSPENDED;

        $data = [];
        $sales_taxes = [[], []];

        $saleIdNum = $this->sale->save_value($saleId, $sale_status, $cart, $customer_id, $employeeId, $comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $dinner_table, $sales_taxes);

        if ($saleIdNum === INSUFFICIENT_GIFTCARD_BALANCE) {
            $data['error'] = lang('Sales.insufficient_giftcard_balance');
        } elseif ($saleIdNum === INSUFFICIENT_REWARD_POINTS) {
            $data['error'] = lang('Sales.insufficient_reward_points');
        } elseif ($saleIdNum === NEW_ENTRY) {
            $data['error'] = lang('Sales.unsuccessfully_suspended_sale');
            $this->sale_lib->clear_all();
        } else {
            $data['success'] = lang('Sales.successfully_suspended_sale');
            $this->sale_lib->clear_all();
        }

        return $this->reload($data);
    }

    /**
     * List suspended sales
     */
    public function getSuspended(): string
    {
        $data = [];
        $customer_id = $this->sale_lib->get_customer();
        $actor = (int) $this->session->get('person_id');
        $canReadOthers = $this->employee->has_grant('reports_sales', $actor);
        $data['suspended_sales'] = array_values(array_filter($this->sale->get_all_suspended($customer_id),
            fn(array $sale): bool => ($canReadOthers || (int)$sale['employee_id'] === $actor)
                && $this->saleLocationsAllowed((int)$sale['sale_id'])));
        return view('sales/suspended', $data);
    }

    /**
     * Unsuspended sales are now left in the tables and are only removed
     * when they are intentionally cancelled. Used in app/Views/sales/suspended.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postUnsuspend(): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)
                ->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleId = $this->request->getPost('suspended_sale_id', FILTER_SANITIZE_NUMBER_INT);

        if ($saleId > 0 && $this->sale->getSaleStatus($saleId) == SUSPENDED) {
            if (!$this->saleLocationsAllowed((int) $saleId)) {
                return $this->response->setStatusCode(404);
            }
            $this->sale_lib->clear_all();
            $this->sale_lib->copy_entire_sale($saleId, true);
        }

        // Set current register mode to reflect that of unsuspended order type
        $this->change_register_mode($this->sale_lib->getSaleType());

        return $this->reload();
    }

    /**
     * Show Keyboard shortcut modal. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function getSalesKeyboardHelp(): string
    {
        return view('sales/help', [
            'keyboardShortcuts' => $this->sale_lib->getKeyShortcuts()
        ]);
    }

    /**
     * Check the validity of an invoice number. Used in app/Views/sales/form.php.
     *
     * @noinspection PhpUnused
     */
    public function postCheckInvoiceNumber(): ResponseInterface
    {
        $saleId = $this->request->getPost('sale_id', FILTER_SANITIZE_NUMBER_INT);
        $invoice_number = $this->request->getPost('invoice_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $exists = !empty($invoice_number) && $this->sale->check_invoice_number_exists($invoice_number, $saleId);
        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    public function get_filtered(array $cart): array
    {
        $filtered_cart = [];
        foreach ($cart as $id => $item) {
            if ($item['print_option'] == PRINT_ALL) // Always include
            {
                $filtered_cart[$id] = $item;
            } elseif ($item['print_option'] == PRINT_PRICED && $item['price'] != 0)  // Include only if the price is not zero
            {
                $filtered_cart[$id] = $item;
            }
            // print_option 2 is never included
        }

        return $filtered_cart;
    }

    /**
     * Update the item number in the register. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemNumber(): ResponseInterface
    {
        return $this->postChangeItemField('item_number', 'item_id', 'item_number');
    }

    /**
     * Change a given item name. Used in app/Views/sales/register.php.
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemName(): ResponseInterface
    {
        return $this->postChangeItemField('item_name', 'item_id', 'name');
    }

    /**
     * Update the given item description.  Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function postChangeItemDescription(): ResponseInterface
    {
        return $this->postChangeItemField('item_description', 'item_id', 'description');
    }

    /**
     * Change an item field (name, description, or item_number).
     * Allowed when the item's current type is ITEM_TEMP, or the user holds the items grant.
     */
    private function postChangeItemField(string $requestKey, string $idKey, string $cartField): ResponseInterface
    {
        $itemId = $this->request->getPost($idKey, FILTER_SANITIZE_NUMBER_INT);
        $fieldValue = $this->request->getPost($requestKey, FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $cart = $this->sale_lib->get_cart();
        $line = $this->search_cart_for_item_id($itemId, $cart);
        $itemInfo = $this->item->getInfo($itemId);
        $isTempItem = isset($itemInfo->item_type) && (int) $itemInfo->item_type === ITEM_TEMP;

        if (!($isTempItem && $line !== null) && !$this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        switch ($cartField) {
            case 'item_number':
                $this->item->update_item_number($itemId, $fieldValue);
                break;
            case 'name':
                $this->item->update_item_name($itemId, $fieldValue);
                break;
            case 'description':
                $this->item->update_item_description($itemId, $fieldValue);
                break;
        }

        if ($line !== null) {
            $cart[$line][$cartField] = $fieldValue;
        }
        $this->sale_lib->set_cart($cart);

        return $this->response->setJSON(['success' => true]);
    }

    public function search_cart_for_item_id(int $search_item_id, array $shopping_cart): int|string|null
    {
        foreach ($shopping_cart as $key => $val) {
            if ((string) $val['item_id'] === (string) $search_item_id) {
                return $key;
            }
        }

        return null;
    }
}
