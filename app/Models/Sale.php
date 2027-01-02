<?php

namespace App\Models;

use App\Libraries\ItemUnitMath;
use App\Libraries\Linked_sale_return;
use App\Libraries\Sale_lib;
use App\Libraries\SaleTenderPolicy;
use App\Libraries\Token_lib;
use App\Models\Tokens\Token_fixed;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use DomainException;
use ReflectionException;
use Throwable;

/**
 * Sale class
 */
class Sale extends Model
{
    protected $table = 'sales';
    protected $primaryKey = 'sale_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes = false;
    protected $allowedFields = [
        'sale_time',
        'customer_id',
        'employee_id',
        'comment',
        'quote_number',
        'sale_status',
        'invoice_number',
        'dinner_table_id',
        'work_order_number',
        'sale_type'
    ];

    public function __construct()
    {
        parent::__construct();
        helper('text');
    }

    /**
     * Get sale info
     */
    public function getInfo(int $saleId): ResultInterface
    {
        $config = config(OSPOS::class)->settings;
        $this->create_temp_table(['sale_id' => $saleId]);

        $decimals = totals_decimals();
        $sales_tax = 'IFNULL(SUM(sales_items_taxes.sales_tax), 0)';
        $cash_adjustment = 'IFNULL(MAX(payments.sale_cash_adjustment), 0)';
        $sale_price = 'COALESCE(sales_items.historical_return_net, CASE WHEN sales_items.discount_type = ' . PERCENT
            . " THEN sales_items.quantity_purchased * sales_items.item_unit_price - ROUND(sales_items.quantity_purchased * sales_items.item_unit_price * sales_items.discount / 100, $decimals) "
            . 'ELSE sales_items.quantity_purchased * (sales_items.item_unit_price - sales_items.discount) END)';

        $sale_total = "(ROUND(SUM(CASE WHEN sales_items.historical_return_net IS NULL THEN $sale_price ELSE 0 END), $decimals) + COALESCE(SUM(sales_items.historical_return_net),0)) + $sales_tax + $cash_adjustment";

        $sql = 'sales.sale_id AS sale_id,
                MAX(DATE(sales.sale_time)) AS sale_date,
                MAX(sales.sale_time) AS sale_time,
                MAX(sales.comment) AS comment,
                MAX(sales.sale_status) AS sale_status,
                MAX(sales.sale_type) AS sale_type,
                MAX(sales.invoice_number) AS invoice_number,
                MAX(sales.quote_number) AS quote_number,
                MAX(sales.employee_id) AS employee_id,
                MAX(sales.customer_id) AS customer_id,
                MAX(CONCAT(customer_p.first_name, " ", customer_p.last_name)) AS customer_name,
                MAX(customer_p.first_name) AS first_name,
                MAX(customer_p.last_name) AS last_name,
                MAX(customer_p.email) AS email,
                MAX(customer_p.comments) AS comments,
                MAX(IFnull(payments.sale_cash_adjustment, 0)) AS cash_adjustment,
                MAX(IFnull(payments.sale_cash_refund, 0)) AS cash_refund,
                ' . "
                $sale_total AS amount_due,
                MAX(IFnull(payments.sale_payment_amount, 0)) AS amount_tendered,
                (MAX(payments.sale_payment_amount)) - ($sale_total) AS change_due,
                " . '
                MAX(payments.payment_type) AS payment_type,
                MAX(payments.reference_code) AS reference_code';

        $builder = $this->db->table('sales_items AS sales_items');
        $builder->select($sql);

        $builder->join('sales AS sales', 'sales_items.sale_id = sales.sale_id', 'inner');
        $builder->join('people AS customer_p', 'sales.customer_id = customer_p.person_id', 'LEFT');
        $builder->join('customers AS customer', 'sales.customer_id = customer.person_id', 'LEFT');
        $builder->join('sales_payments_temp AS payments', 'sales.sale_id = payments.sale_id', 'LEFT OUTER');
        $builder->join(
            'sales_items_taxes_temp AS sales_items_taxes',
            'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line',
            'LEFT OUTER'
        );

        $builder->where('sales.sale_id', $saleId);

        $builder->groupBy('sales.sale_id, payments.reference_code');
        $builder->orderBy('sales.sale_time', 'asc');

        return $builder->get();
    }

    /**
     * Get number of rows for the takings (sales/manage) view
     */
    public function get_found_rows(?string $search, array $filters): int
    {
        return $this->search($search, $filters, 0, 0, 'sales.sale_time', 'desc', true);
    }

    /**
     * Get the sales data for the takings (sales/manage) view
     */
    public function search(?string $search, array $filters, ?int $rows = 0, ?int $limit_from = 0, ?string $sort = 'sales.sale_time', ?string $order = 'desc', ?bool $count_only = false)
    {
        // Set default values
        if ($rows == null) $rows = 0;
        if ($limit_from == null) $limit_from = 0;
        if ($sort == null) $sort = 'sales.sale_time';
        if ($order == null) $order = 'desc';
        if ($count_only == null) $count_only = false;

        $config = config(OSPOS::class)->settings;
        $db_prefix = $this->db->getPrefix();
        $decimals = totals_decimals();

        // Only non-suspended records
        $where = 'sales.sale_status = 0 AND ';
        $where .= empty($config['date_or_time_format'])
            ? 'DATE(' . $db_prefix . 'sales.sale_time) BETWEEN ' . $this->db->escape($filters['start_date']) . ' AND ' . $this->db->escape($filters['end_date'])
            : 'sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($filters['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($filters['end_date']));

        $this->create_temp_table_sales_payments_data($where);

        $sale_price = 'COALESCE(`sales_items`.`historical_return_net`, CASE WHEN `sales_items`.`discount_type` = ' . PERCENT
            . " THEN `sales_items`.`quantity_purchased` * `sales_items`.`item_unit_price` - ROUND(`sales_items`.`quantity_purchased` * `sales_items`.`item_unit_price` * `sales_items`.`discount` / 100, $decimals) "
            . 'ELSE `sales_items`.`quantity_purchased` * (`sales_items`.`item_unit_price` - `sales_items`.`discount`) END)';

        $sale_cost = 'SUM(`sales_items`.`item_cost_price` * `sales_items`.`quantity_purchased`)';

        $tax = 'IFNULL(SUM(`sales_items_taxes`.`tax`), 0)';
        $sales_tax = 'IFNULL(SUM(`sales_items_taxes`.`sales_tax`), 0)';
        $internal_tax = 'IFNULL(SUM(`sales_items_taxes`.`internal_tax`), 0)';
        $cash_adjustment = 'IFNULL(MAX(`payments`.`sale_cash_adjustment`), 0)';

        $sale_subtotal = "(ROUND(SUM(CASE WHEN sales_items.historical_return_net IS NULL THEN $sale_price ELSE 0 END), $decimals) + COALESCE(SUM(sales_items.historical_return_net),0)) - $internal_tax";
        $sale_total = "(ROUND(SUM(CASE WHEN sales_items.historical_return_net IS NULL THEN $sale_price ELSE 0 END), $decimals) + COALESCE(SUM(sales_items.historical_return_net),0)) + $sales_tax + $cash_adjustment";

        $this->create_temp_table_sales_items_taxes_data($where);

        $builder = $this->db->table('sales_items AS sales_items');

        // get_found_rows case
        if ($count_only) {
            $builder->select('COUNT(DISTINCT `' . $db_prefix . 'sales`.`sale_id`) AS count');
        } else {
            $builder->select([
                '`' . $db_prefix . 'sales`.`sale_id` AS sale_id',
                'MAX(DATE(`' . $db_prefix . 'sales`.`sale_time`)) AS sale_date',
                'MAX(`' . $db_prefix . 'sales`.`sale_time`) AS sale_time',
                'MAX(`' . $db_prefix . 'sales`.`invoice_number`) AS invoice_number',
                'MAX(`' . $db_prefix . 'sales`.`quote_number`) AS quote_number',
                'MAX(`' . $db_prefix . 'sales`.`sale_type`) AS sale_type',
                'SUM(COALESCE(`sales_items`.`base_quantity`,`sales_items`.`quantity_purchased`)) AS items_purchased',
                'MAX(CONCAT(`customer_p`.`first_name`, " ", `customer_p`.`last_name`)) AS customer_name',
                'MAX(`customer`.`company_name`) AS company_name',
                $sale_subtotal . ' AS subtotal',
                $tax . ' AS tax',
                $sale_total . ' AS total',
                $sale_cost . ' AS cost',
                '(' . $sale_total . ' - ' . $sale_cost . ') AS profit',
                $sale_total . ' AS amount_due',
                'MAX(`payments`.`sale_payment_amount`) AS amount_tendered',
                '(MAX(`payments`.`sale_payment_amount`)) - (' . $sale_total . ') AS change_due',
                'MAX(`payments`.`payment_type`) AS payment_type'
            ], false);
        }

        $builder->join('sales', '`sales_items`.`sale_id` = `' . $db_prefix . 'sales`.`sale_id`', 'inner');
        $builder->join('people AS customer_p', '`' . $db_prefix . 'sales`.`customer_id` = `customer_p`.`person_id`', 'LEFT');
        $builder->join('customers AS customer', '`' . $db_prefix . 'sales`.`customer_id` = `customer`.`person_id`', 'LEFT');
        $builder->join('sales_search_payments_temp AS payments', '`' . $db_prefix . 'sales`.`sale_id` = `payments`.`sale_id`', 'LEFT OUTER');
        $builder->join(
            'sales_items_taxes_temp AS sales_items_taxes',
            'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line',
            'LEFT OUTER'
        );

        $builder->where($where);

        $this->add_filters_to_query($search, $filters, $builder);

        // get_found_rows
        if ($count_only) {
            return $builder->get()->getRow()->count;
        }

        $builder->groupBy('sales.sale_id');

        // Order by sale time by default
        $builder->orderBy($sort, $order);

        if ($rows > 0) {
            $builder->limit($rows, $limit_from);
        }

        return $builder->get();
    }

    private function legacyDueTypes(): array
    {
        return array_values(array_unique([lang('Sales.due'), lang('Sales.due', [], 'en'), lang('Sales.due', [], 'ar-EG')]));
    }

    public function dailySalePayments(array $saleIds): array
    {
        if ($saleIds === []) {
            return [];
        }

        $legacyTypes = implode(', ', $this->db->escape($this->legacyDueTypes()));
        $isTender = "cash_adjustment = 0 AND payment_type NOT IN ($legacyTypes)";
        $rows = $this->db->table('sales_payments')
            ->select('sale_id', false)
            ->select("SUM(CASE WHEN $isTender THEN payment_amount - cash_refund ELSE 0 END) AS paid", false)
            ->select("SUM(CASE WHEN cash_adjustment = 0 AND payment_type IN ($legacyTypes) THEN payment_amount ELSE 0 END) AS legacy_due", false)
            ->select("GROUP_CONCAT(CASE WHEN $isTender THEN CONCAT(payment_type, ' ', payment_amount - cash_refund) END ORDER BY payment_id SEPARATOR ', ') AS methods", false)
            ->whereIn('sale_id', $saleIds)->groupBy('sale_id')->get()->getResultArray();

        return array_column($rows, null, 'sale_id');
    }

    private function filterCreditSales(BaseBuilder $builder): void
    {
        $builder->groupStart()
            ->whereIn('sales.sale_id', $this->db->table('customer_receivables')->select('sale_id'))
            ->orWhereIn('sales.sale_id', $this->db->table('sales_payments')->select('sale_id')
                ->whereIn('payment_type', $this->legacyDueTypes())->where('payment_amount >', 0))
            ->groupEnd();
    }

    /**
     * Get the payment summary for the takings (sales/manage) view
     */
    public function getPaymentsSummary(?string $search, array $filters): array
    {
        $config = config(OSPOS::class)->settings;

        // Get payment summary
        $builder = $this->db->table('sales AS sales');
        // Several invoice allocations can share one receipt within the same payment channel.
        $paymentTable = $this->db->protectIdentifiers('sales_payments', true);
        $count = $this->db->tableExists('customer_collection_receipts')
            && $this->db->fieldExists('parent_receipt_id', 'customer_collection_receipts')
            ? "COUNT(DISTINCT CASE WHEN receipt.receipt_id IS NULL THEN CONCAT('p', $paymentTable.payment_id)
                ELSE CONCAT('r', COALESCE(receipt.parent_receipt_id, receipt.receipt_id)) END)"
            : 'COUNT(payment_amount)';
        $builder->select("payment_type, $count AS count, SUM(payment_amount - cash_refund) AS payment_amount", false);
        $builder->join('sales_payments', 'sales_payments.sale_id = sales.sale_id');
        $builder->join('people AS customer_p', 'sales.customer_id = customer_p.person_id', 'LEFT');
        $builder->join('customers AS customer', 'sales.customer_id = customer.person_id', 'LEFT');

        $builder->where('sales_payments.cash_adjustment', 0)
            ->whereNotIn('sales_payments.payment_type', $this->legacyDueTypes());
        if ($filters['selected_customer']) {
            $builder->where('sales.customer_id', (new Sale_lib())->get_customer());
        }

        // Native sale tenders retain their sale-date attribution. A linked
        // collection is a receipt on the actual collection date.
        $paymentDate = 'sales.sale_time';
        if ($this->db->tableExists('customer_collection_receipts')) {
            $builder->join('customer_collection_receipts AS receipt', 'receipt.payment_id = sales_payments.payment_id', 'LEFT');
            $paymentDate = 'COALESCE(receipt.received_at, sales.sale_time)';
        }
        if (empty($config['date_or_time_format'])) {
            $builder->where('DATE(' . $paymentDate . ') BETWEEN ' . $this->db->escape($filters['start_date']) . ' AND ' . $this->db->escape($filters['end_date']));
        } else {
            $builder->where($paymentDate . ' BETWEEN ' . $this->db->escape(rawurldecode($filters['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($filters['end_date'])));
        }

        if (!empty($search)) {
            if ($filters['is_valid_receipt']) {
                $pieces = explode(' ', $search);
                $builder->where('sales.sale_id', $pieces[1]);
            } else {
                $builder->groupStart();
                $builder->like('customer_p.last_name', $search);    // Customer last name
                $builder->orLike('customer_p.first_name', $search);    // Customer first name
                $builder->orLike('CONCAT(customer_p.first_name, " ", customer_p.last_name)', $search);    // Customer first and last name
                $builder->orLike('customer.company_name', $search);    // Customer company name
                if (ctype_digit($search)) {
                    $builder->orWhere('sales.sale_id', $search);    // Sale ID
                }
                $builder->groupEnd();
            }
        }

        if ($filters['sale_type'] == 'sales') {
            $builder->where('sales.sale_status', COMPLETED)->whereIn('sales.sale_type', [SALE_TYPE_POS, SALE_TYPE_INVOICE]);
        } elseif ($filters['sale_type'] == 'quotes') {
            $builder->where('sales.sale_status = ' . SUSPENDED . ' AND sales.quote_number IS NOT NULL');
        } elseif ($filters['sale_type'] == 'returns') {
            $builder->where('sales.sale_status', COMPLETED)->where('sales.sale_type', SALE_TYPE_RETURN);
        } elseif ($filters['sale_type'] == 'all') {
            $builder->where('sales.sale_status = ' . COMPLETED);
        }

        if ($filters['only_invoices']) {
            $builder->where('invoice_number IS NOT NULL');
        }

        if ($filters['only_cash']) {
            $builder->like('payment_type', lang('Sales.cash'));
        }

        if ($filters['only_due']) {
            $this->filterCreditSales($builder);
        }

        if ($filters['only_check']) {
            $builder->like('payment_type', lang('Sales.check'));
        }

        if ($filters['only_creditcard']) {
            $builder->like('payment_type', lang('Sales.credit'));
        }

        if ($filters['only_debit']) {
            $builder->like('payment_type', lang('Sales.debit'));
        }

        if ($filters['only_bank_transfer']) {
            $builder->like('payment_type', lang('Sales.bank_transfer'));
        }

        if ($filters['only_wallet']) {
            $builder->like('payment_type', lang('Sales.wallet'));
        }

        $builder->groupBy('payment_type');

        $payments = $builder->get()->getResultArray();

        // Consider Gift Card as only one type of payment and do not show "Gift Card: 1, Gift Card: 2, etc." in the total
        $gift_card_count = 0;
        $gift_card_amount = 0;

        foreach ($payments as $key => $payment) {
            if (strstr($payment['payment_type'], lang('Sales.giftcard'))) {
                $gift_card_count  += $payment['count'];
                $gift_card_amount += $payment['payment_amount'];

                // Remove the "Gift Card: 1", "Gift Card: 2", etc. payment string
                unset($payments[$key]);
            }
        }

        if ($gift_card_count > 0) {
            $payments[] = ['payment_type' => lang('Sales.giftcard'), 'count' => $gift_card_count, 'payment_amount' => $gift_card_amount];
        }

        if (in_array($filters['sale_type'], ['all', 'sales'], true)
            && !$filters['is_valid_receipt'] && !$filters['only_invoices'] && !$filters['only_due']
            && !$filters['only_check'] && !$filters['only_creditcard'] && !$filters['only_debit']
            && !$filters['only_wallet']
            && is_string($filters['start_date']) && is_string($filters['end_date'])
            && $this->db->fieldExists('opening_id', 'customer_collection_receipts')) {
            $customerId      = $filters['selected_customer'] ? (int) (new Sale_lib())->get_customer() : null;
            $openingPayments = model(Customer_collection::class)->openingPayments(
                $filters['start_date'],
                $filters['end_date'],
                $search,
                customerId: $customerId,
            );

            foreach ($openingPayments as $payment) {
                $isBank = $payment['channel'] === 'bank';
                if (($filters['only_cash'] && $isBank) || ($filters['only_bank_transfer'] && !$isBank)) {
                    continue;
                }
                $payments[] = [
                    'payment_type' => ($payment['scope'] ?? '') === 'historical'
                        ? lang($payment['channel'] === 'bank' ? 'CollectionCorrections.historical_opening_bank' : 'CollectionCorrections.historical_opening_cash')
                        : lang($isBank ? 'Collections.opening_bank' : 'OpeningBalances.cash'),
                    'count' => $payment['count'],
                    'payment_amount' => $payment['amount'],
                ];
            }
        }

        return $payments;
    }

    /**
     * Gets total of rows
     */
    public function get_total_rows(): int
    {
        $builder = $this->db->table('sales');

        return $builder->countAllResults();
    }

    /**
     * Gets search suggestions
     */
    public function get_search_suggestions(?string $search, int $limit = 25): array
    {
        $suggestions = [];

        if (!$this->isValidReceipt($search)) {
            $builder = $this->db->table('sales');
            $builder->distinct()->select('first_name, last_name');
            $builder->join('people', 'people.person_id = sales.customer_id');
            $builder->like('last_name', $search);
            $builder->orLike('first_name', $search);
            $builder->orLike('CONCAT(first_name, " ", last_name)', $search);
            $builder->orLike('company_name', $search);
            $builder->orderBy('last_name', 'asc');

            foreach ($builder->get()->getResultArray() as $result) {
                $suggestions[] = ['label' => $result['first_name'] . ' ' . $result['last_name']];
            }
        } else {
            $suggestions[] = ['label' => $search];
        }

        return $suggestions;
    }

    /**
     * Gets total of invoice rows
     */
    public function get_invoice_count(): int
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number IS NOT NULL');

        return $builder->countAllResults();
    }

    /**
     * Gets sale by invoice number
     */
    public function get_sale_by_invoice_number(string $invoice_number): ResultInterface
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number', $invoice_number);

        return $builder->get();
    }

    public function get_invoice_number_for_year(string $year = '', int $start_from = 0): int
    {
        return $this->get_number_for_year('invoice_number', $year, $start_from);
    }

    public function get_quote_number_for_year(string $year = '', int $start_from = 0): int
    {
        return $this->get_number_for_year('quote_number', $year, $start_from);
    }

    /**
     * Gets invoice number by year
     */
    private function get_number_for_year(string $field, string $year = '', int $start_from = 0): int
    {
        $year = $year == '' ? date('Y') : $year;

        $builder = $this->db->table('sales');
        $builder->select('COUNT( 1 ) AS number_year');
        $builder->where('DATE_FORMAT(sale_time, "%Y" ) = ', $year);
        $builder->where("$field IS NOT NULL");
        $result = $builder->get()->getRowArray();

        return ($start_from + $result['number_year']);
    }

    /**
     * Checks if valid receipt
     */
    public function isValidReceipt(string|null &$receiptSaleId): bool
    {
        $config = config(OSPOS::class)->settings;

        if (!empty($receiptSaleId)) {
            // POS #
            $pieces = explode(' ', trim($receiptSaleId));

            if (count($pieces) == 2 && strtoupper($pieces[0]) === 'POS' && ctype_digit($pieces[1])) {
                return $this->exists((int)$pieces[1]);
            } elseif ($config['invoice_enable']) {
                $saleInfo = $this->get_sale_by_invoice_number($receiptSaleId);

                if ($saleInfo->getNumRows() > 0) {
                    $receiptSaleId = 'POS ' . $saleInfo->getRow()->sale_id;

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checks if sale exists
     */
    public function exists(int $saleId): bool
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        return $builder->get()->getNumRows() === 1;
    }

    /**
     * Update sale
     *
     * @param mixed|null $saleId
     * @param mixed|null $sale_data
     */
    public function update($saleId = null, $sale_data = null): bool
    {
        $this->db->transStart();
        if (array_key_exists('invoice_number', $sale_data) && !$this->lockInvoiceNumbering()) {
            $this->db->transRollback();

            return false;
        }
        if (!$this->lockMutableSale((int) $saleId)) {
            $this->db->transRollback();

            return false;
        }
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);
        $update_data = $sale_data;
        if (array_key_exists('sale_time', $update_data) && $this->readOriginalTime((int) $saleId) !== $update_data['sale_time']) {
            $this->db->transRollback();

            return false;
        }
        unset($update_data['payments'], $update_data['sale_time']);
        $success = $update_data === [] || $builder->update($update_data);

        // Touch payment only if update sale is successful and there is a payments object otherwise the result would be to delete all the payments associated to the sale
        if ($success && !empty($sale_data['payments'])) {
            $builder = $this->db->table('sales_payments');

            // Add new payments
            foreach ($sale_data['payments'] as $payment) {
                $payment_id = $payment['payment_id'];
                $payment_type = $payment['payment_type'];
                $payment_amount = $payment['payment_amount'];
                $cash_refund = $payment['cash_refund'];
                $cash_adjustment = $payment['cash_adjustment'];
                $employee_id = $payment['employee_id'];

                if ($payment_id == NEW_ENTRY && $payment_amount != 0) {
                    // Add a new payment transaction
                    $sales_payments_data = [
                        'sale_id'         => $saleId,
                        'payment_type'    => $payment_type,
                        'payment_amount'  => $payment_amount,
                        'cash_refund'     => $cash_refund,
                        'cash_adjustment' => $cash_adjustment,
                        'employee_id'     => $employee_id,
                        'reference_code'  => $payment['reference_code'] ?? '',
                    ];
                    $success = $builder->insert($sales_payments_data);
                } elseif ($payment_id != NEW_ENTRY) {
                    if ($payment_amount != 0) {
                        // Update existing payment transactions (payment_type only)
                        $sales_payments_data = [
                            'payment_type'    => $payment_type,
                            'payment_amount'  => $payment_amount,
                            'cash_refund'     => $cash_refund,
                            'cash_adjustment' => $cash_adjustment
                        ];

                        $builder->where('payment_id', $payment_id)->where('sale_id', $saleId);
                        $success = $builder->update($sales_payments_data);
                    } else {
                        // Remove existing payment transactions with a payment amount of zero
                        $success = $builder->delete(['payment_id' => $payment_id, 'sale_id' => $saleId]);
                    }
                }
            }
        }

        if (!$success) {
            $this->db->transRollback();

            return false;
        }

        return $this->db->transComplete();
    }

    /**
     * Save the sale information after the sales is complete but before the final document is printed
     * The sales_taxes variable needs to be initialized to an empty array before calling
     * @throws ReflectionException
     */
    public function save_value(
        int     $saleId,
        string  &$saleStatus,
        array   &$items,
        int     $customerId,
        int     $employeeId,
        string  $comment,
        ?string $invoiceNumber,
        ?string $workOrderNumber,
        ?string $quoteNumber,
        int     $saleType,
        ?array  $payments,
        ?int    $dinnerTableId,
        ?array  &$salesTaxes,
        ?string $receivableAmount = null,
        ?int    $returnOriginalSaleId = null,
        ?string $returnTotal = null,
        ?string $returnRequestKey = null,
        ?string $receivableDueDate = null,
        ?string $inventoryRequestKey = null,
        ?string $inventoryRequestSignature = null,
        ?array  &$stockShortfall = null,
        ?string $stockExceptionReason = null,
        ?array $returnSettlement = null,
        ?string $automaticInvoiceFormat = null,
        ?string &$issuedInvoiceNumber = null,
    ): int {
        $config = config(OSPOS::class)->settings;
        $attribute = model(Attribute::class);
        $customer = model(Customer::class);
        $inventory = model('Inventory');
        $item = model(Item::class);

        $itemQuantity = model(Item_quantity::class);

        if (count($items) == 0) {
            return -1;
        }

        $salesData = [
            'sale_time'         => date('Y-m-d H:i:s'),
            'customer_id'       => $customer->exists($customerId) ? $customerId : null,
            'employee_id'       => $employeeId,
            'comment'           => $comment,
            'sale_status'       => $saleStatus,
            'invoice_number'    => $invoiceNumber,
            'quote_number'      => $quoteNumber,
            'work_order_number' => $workOrderNumber,
            'dinner_table_id'   => $dinnerTableId,
            'sale_type'         => $saleType
        ];

        // Run these queries as a transaction, we want to make sure we do all or nothing
        if (!$this->db->transBegin()) {
            return NEW_ENTRY;
        }

        try {
            // Keep the number reservation and the financial movement in the
            // same transaction. Acquire the shared mutex before any snapshot
            // reads or customer, shift and inventory locks.
            if ($automaticInvoiceFormat !== null || ($invoiceNumber !== null && $invoiceNumber !== '')) {
                if (!$this->lockInvoiceNumbering()) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }
            }

            if ($receivableAmount !== null) {
                $customers = $this->db->protectIdentifiers($this->db->prefixTable('customers'));
                $row = $this->db->query("SELECT deleted FROM $customers WHERE person_id = ? FOR UPDATE",
                    [$customerId])->getRowArray();
                if (!$row || (int) $row['deleted'] !== 0) {
                    $this->db->transRollback();
                    return NEW_ENTRY;
                }
            }

            $cashDrawer = new CashDrawer($this->db);
            $cashShift = null;

            if ((int)$saleStatus === COMPLETED && $saleType !== SALE_TYPE_RETURN
                && FxRetail::changedCatalogLines($this->db, $items, true) !== []) {
                $this->db->transRollback();
                return RETAIL_PRICE_REVIEW_REQUIRED;
            }

            $linkedReturn = null;
            if ($saleType === SALE_TYPE_RETURN && $returnOriginalSaleId !== null) {
                if ($saleId !== NEW_ENTRY || (int)$saleStatus !== COMPLETED || $receivableAmount !== null
                    || $returnTotal === null || $returnRequestKey === null
                    || !preg_match('/\A[0-9a-f]{32}\z/D', $returnRequestKey)
                    || !model(Employee::class)->has_grant('sales_delete', $employeeId)) {
                    $this->db->transRollback();
                    return NEW_ENTRY;
                }
                $linkedReturn = \App\Libraries\Linked_sale_return::authorize($this->db,
                    $returnOriginalSaleId, $customerId, $items, $returnTotal);
                if (!$linkedReturn || $this->db->table('pos_linked_returns')->where('request_key',$returnRequestKey)->countAllResults() > 0) {
                    $this->db->transRollback();
                    return LINKED_RETURN_REVIEW_REQUIRED;
                }
                // Nothing from the posted amount, tender, or stale preview is trusted.
                // Locking authorize computed the exact debt reduction and cash/bank outflow.
                $channel = $returnSettlement['channel'] ?? '';
                $reference = $returnSettlement['reference'] ?? '';
                $review = $returnSettlement['review'] ?? '';
                $refund = $linkedReturn['refund_amount'];
                $debt = $linkedReturn['debt_amount'];
                $requiresRefund = bccomp($refund, '0', 2) > 0;
                if (!is_string($review) || !hash_equals($linkedReturn['review'], $review)
                    || !is_string($channel) || !is_string($reference)
                    || ($requiresRefund && ((!in_array($channel, ['cash', 'bank'], true))
                        || !\App\Libraries\SaleTenderPolicy::enabled($config, $channel)
                        || ($returnSettlement['confirmed'] ?? false) !== true
                        || ($channel === 'cash' && $reference !== '')
                        || ($channel === 'bank' && !preg_match('/\A[^\p{C}]{1,40}\z/u', $reference))))
                    || (!$requiresRefund && ($channel !== '' || $reference !== ''))) {
                    $this->db->transRollback();
                    return LINKED_RETURN_REVIEW_REQUIRED;
                }
                $linkedReturn['kind'] = $requiresRefund ? (bccomp($debt, '0', 2) > 0 ? 'mixed' : $channel . '_refund') : 'debt_credit';
                $linkedReturn['refund_channel'] = $requiresRefund ? $channel : null;
                $linkedReturn['refund_reference'] = $requiresRefund && $channel === 'bank' ? $reference : null;
                // Bank is a negative bank tender, not the legacy cash-change column.
                $payments = $requiresRefund ? [[
                    'payment_type' => lang($channel === 'bank' ? 'Sales.bank_transfer' : 'Sales.cash'),
                    'payment_amount' => $channel === 'bank' ? bcsub('0', $refund, 2) : '0.00',
                    'cash_refund' => $channel === 'cash' ? $refund : '0.00',
                    'cash_adjustment' => 0, 'reference_code' => $linkedReturn['refund_reference'],
                ]] : [];
                $salesTaxes = $linkedReturn['historical']['taxDetails'];
                foreach ($items as &$returnItem) {
                    $allocation = $linkedReturn['lines'][$returnItem['return_original_line']];
                    $returnItem['cost_price'] = $allocation['cost'];
                    $returnItem['historical_return_net'] = bcsub('0',$allocation['net'],4);
                }
                unset($returnItem);
            } elseif ($returnOriginalSaleId !== null || $returnTotal !== null || $returnRequestKey !== null) {
                $this->db->transRollback();
                return NEW_ENTRY;
            }

            if ((int) $saleStatus === COMPLETED) {
                try {
                    $cashShift = $cashDrawer->resolve($employeeId);
                } catch (DomainException $error) {
                    $this->db->transRollback();

                    return CASH_DRAWER_SHIFT_REQUIRED;
                }
            }

            if ($linkedReturn !== null && $cashShift !== null && $linkedReturn['refund_channel'] === 'cash'
                && bccomp($cashDrawer->totals($cashShift, true)['cash'], $linkedReturn['refund_amount'], 4) < 0) {
                $this->db->transRollback();
                return LINKED_RETURN_CASH_INSUFFICIENT;
            }

            if ($saleId != NEW_ENTRY) {
                if (!$this->lockSuspendedSale($saleId)) {
                    $this->db->transRollback();

                    return -1;
                }

                $this->clear_suspended_sale_detail($saleId);
            }

            // Receivings acquire exclusive catalogue locks in the same ID order.
            // Take shared locks up front to avoid crossing item and quantity lock order.
            $itemIds = array_unique(array_map('intval', array_column($items, 'item_id')));
            sort($itemIds, SORT_NUMERIC);
            foreach ($itemIds as $itemId) {
                if ($item->lockInventoryItem($itemId) === null) {
                    $this->db->transRollback();
                    return NEW_ENTRY;
                }
            }

            // The cart stores the chosen measure; the stock ledger is always base units.
            // Refuse stale catalogue unit settings before any financial/stock writes.
            foreach ($items as $line) {
                if (!isset($line['unit_snapshot'])) {
                    continue;
                }

                try {
                    ItemUnitMath::soldBase($line);
                    if ($saleType !== SALE_TYPE_RETURN) {
                        $profile = model(ItemUnitProfile::class)->forItem((int) $line['item_id'], true);
                        if (!$profile) {
                            throw new DomainException('stale_profile');
                        }
                        $current = ItemUnitProfile::snapshot($profile, $line['unit_snapshot']['key']);
                        $stored  = $line['unit_snapshot'];

                        foreach (['key', 'factor', 'base_code', 'revision', 'fixed_price', 'price_base'] as $key) {
                            if (($current[$key] ?? null) !== ($stored[$key] ?? null)) {
                                throw new DomainException('stale_profile');
                            }
                        }
                    }
                } catch (DomainException $error) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }
            }

            $balanceBefore  = [];
            $stockOverrides = [];
            $scopedPolicy   = model(InventoryScopedPolicy::class);
            if ((int) $saleStatus === COMPLETED && $saleType !== SALE_TYPE_RETURN) {
                $mode = model(Inventory_policy_change::class)->modeForSale();
                if ($mode === null || ($inventoryRequestKey !== null
                    && !preg_match('/\A[0-9a-f]{32}\z/D', $inventoryRequestKey))) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }
                $salesData['inventory_request_key'] = $inventoryRequestKey;
                $salesData['inventory_request_signature'] = $inventoryRequestSignature;
                if (!$this->evaluateStockForSale($items, $itemQuantity, $scopedPolicy, $mode, $employeeId,
                    $stockExceptionReason, $stockShortfall, $stockOverrides, $balanceBefore)) {
                    $this->db->transRollback();

                    return INSUFFICIENT_STOCK;
                }
            }

            // Defer consistent reads until after shift, catalogue and stock
            // locks. MariaDB can reject later locking reads if an early
            // snapshot was taken while a concurrent cash sale was writing.
            if ($automaticInvoiceFormat !== null || ($invoiceNumber !== null && $invoiceNumber !== '')) {
                if ($automaticInvoiceFormat !== null) {
                    $invoiceNumber = $this->allocateInvoiceNumber($automaticInvoiceFormat, $saleId);
                }
                if ($invoiceNumber === null || $this->check_invoice_number_exists($invoiceNumber, $saleId === NEW_ENTRY ? '' : (string) $saleId)) {
                    $this->db->transRollback();

                    return $saleType === SALE_TYPE_INVOICE ? INVOICE_NUMBER_CONFLICT : NEW_ENTRY;
                }
                $salesData['invoice_number'] = $invoiceNumber;
            }

            $builder = $this->db->table('sales');
            if ($saleId == NEW_ENTRY) {
                if (!$builder->insert($salesData)) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }
                $saleId = $this->db->insertID();
            } else {
                $builder->where('sale_id', $saleId);
                if (!$builder->update($salesData)) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }
            }

            if ($receivableAmount !== null) {
                $valid = $saleType === SALE_TYPE_INVOICE
                    && (int) $saleStatus === COMPLETED
                    && $salesData['customer_id'] !== null
                    && preg_match('/^\d{1,13}\.\d{2}$/D', $receivableAmount) === 1
                    && bccomp($receivableAmount, '0.00', 2) > 0;
                if (!$valid || !$this->db->table('customer_receivables')->insert([
                    'sale_id' => $saleId,
                    'customer_id' => $customerId,
                    'employee_id' => $employeeId,
                    'original_due' => $receivableAmount,
                    'opened_at' => $salesData['sale_time'],
                    'due_date' => $receivableDueDate,
                ])) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }
            }

            $totalAmount = 0;
            $totalAmountUsed = 0;

            foreach ($payments as $paymentId => $payment) {
                $splitPayment = explode(':', $payment['payment_type'], 2);
                $paymentPrefix = $splitPayment[0];

                if ($paymentPrefix === lang('Sales.giftcard')) {
                    if (! $this->applyGiftcardPayment(
                        $splitPayment[1] ?? null,
                        (float) $payment['payment_amount'],
                        $saleType,
                        $saleStatus
                    )) {
                        $this->db->transRollback();

                        return INSUFFICIENT_GIFTCARD_BALANCE;
                    }
                } elseif ($paymentPrefix === lang('Sales.rewards')) {
                    if (! $customer->adjustRewardPoints($customerId, -(float) $payment['payment_amount'])) {
                        $this->db->transRollback();

                        return INSUFFICIENT_REWARD_POINTS;
                    }

                    $totalAmountUsed = floatval($totalAmountUsed) + floatval($payment['payment_amount']);
                }

                $salesPaymentsData = [
                    'sale_id'         => $saleId,
                    'payment_type'    => $payment['payment_type'],
                    'payment_amount'  => $payment['payment_amount'],
                    'cash_refund'     => $payment['cash_refund'],
                    'cash_adjustment' => $payment['cash_adjustment'],
                    'employee_id'     => $employeeId,
                    'reference_code'  => $payment['reference_code'] ?? '',
                ];

                $builder = $this->db->table('sales_payments');
                $builder->insert($salesPaymentsData);

                $totalAmount = floatval($totalAmount) + floatval($payment['payment_amount']) - floatval($payment['cash_refund']);
            }

            if ($linkedReturn === null) {
                $this->save_customer_rewards($customerId, $saleId, $totalAmount, $totalAmountUsed);
            }

            $customer = $customer->getInfo($customerId);

            foreach ($stockOverrides as $override) {
                if (!$scopedPolicy->saveException($saleId, $employeeId, (string) $stockExceptionReason, $override)) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }
            }

            foreach ($items as $line => $itemData) {
                $curItemInfo = $item->getInfo($itemData['item_id']);

                if ($itemData['price'] == 0.00) {
                    $itemData['discount'] = 0.00;
                }

                $salesItemsData = [
                    'sale_id'             => $saleId,
                    'item_id'             => $itemData['item_id'],
                    'line'                => $itemData['line'],
                    'description'         => character_limiter($itemData['description'], 255),
                    'serialnumber'        => character_limiter($itemData['serialnumber'], 30),
                    'quantity_purchased'  => $itemData['quantity'],
                    'discount'            => $itemData['discount'],
                    'discount_type'       => $itemData['discount_type'],
                    'item_cost_price'     => $itemData['cost_price'],
                    'item_unit_price'     => $itemData['price'],
                    'fx_catalog_exempt'   => (int) ($itemData['fx_skip_catalog'] ?? false),
                    'fx_catalog_price'    => $itemData['fx_catalog_price'] ?? null,
                    'fx_catalog_revision' => $itemData['fx_catalog_revision'] ?? null,
                    'item_location'       => $itemData['item_location'],
                    'print_option'        => $itemData['print_option'],
                ];

                $baseQuantity = ItemUnitMath::soldBase($itemData);
                $snapshot     = $itemData['unit_snapshot'] ?? null;
                if ($snapshot !== null) {
                    $salesItemsData += ItemUnitProfile::snapshotColumns($snapshot) + [
                        'unit_factor'   => $snapshot['factor'], 'unit_fixed_price' => $snapshot['fixed_price'],
                        'base_quantity' => $baseQuantity, 'base_cost_price' => $itemData['base_cost_price'],
                    ];
                }
                if ($linkedReturn !== null) {
                    $salesItemsData['historical_return_net'] = $itemData['historical_return_net'];
                }
                $builder = $this->db->table('sales_items');
                if (!$builder->insert($salesItemsData)) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }

                if (($snapshot['price_base'] ?? null) !== null && !$this->db->table('pos_sale_unit_price_anchors')->insert([
                    'sale_id'         => $saleId, 'item_id' => $itemData['item_id'], 'line' => $itemData['line'],
                    'unit_price_base' => $snapshot['price_base'],
                ])) {
                    $this->db->transRollback();

                    return NEW_ENTRY;
                }

                if ($curItemInfo->stock_type == HAS_STOCK && $saleStatus == COMPLETED) {
                    // Update stock quantity if item type is a standard stock item and the sale is a standard sale
                    if (!$itemQuantity->changeQuantity(
                        $itemData['item_id'],
                        $itemData['item_location'],
                        bcsub('0', $baseQuantity, 3),
                    )) {
                        $this->db->transRollback();

                        return INSUFFICIENT_STOCK;
                    }

                    $soldId       = (int) $itemData['item_id'];
                    $soldLocation = (int) $itemData['item_location'];
                    $soldQuantity = $baseQuantity;
                    if ($saleType !== SALE_TYPE_RETURN && bccomp($soldQuantity, '0', 3) > 0) {
                        $before = $balanceBefore[$soldId][$soldLocation];
                        if (!model(Inventory_costing::class)->recordDeficit(
                            $saleId,
                            (int) $itemData['line'],
                            $soldId,
                            $soldLocation,
                            $soldQuantity,
                            (string) ($itemData['base_cost_price'] ?? $itemData['cost_price']),
                            $before,
                        )) {
                            $this->db->transRollback();

                            return NEW_ENTRY;
                        }
                        $balanceBefore[$soldId][$soldLocation] = bcsub($before, $soldQuantity, 3);
                    }

                    // If an items was deleted but later returned it's restored with this rule
                    if ($itemData['quantity'] < 0) {
                        $item->undelete($itemData['item_id']);
                    }

                    // Inventory Count Details
                    $saleRemarks = 'POS ' . $saleId;
                    $invData     = [
                        'trans_date'      => date('Y-m-d H:i:s'),
                        'trans_items'     => $itemData['item_id'],
                        'trans_user'      => $employeeId,
                        'trans_location'  => $itemData['item_location'],
                        'trans_comment'   => $saleRemarks,
                        'trans_inventory' => bcsub('0', $baseQuantity, 3),
                    ];

                    if ($inventory->insert($invData, false) === false) {
                        $this->db->transRollback();

                        return NEW_ENTRY;
                    }
                }

                $attribute->copy_attribute_links($itemData['item_id'], 'sale_id', $saleId);
            }

            if ($linkedReturn !== null || $customerId == NEW_ENTRY || $customer->taxable) {
                $this->save_sales_tax($saleId, $salesTaxes[0]);
                $this->save_sales_items_taxes($saleId, $salesTaxes[1]);
            }

            if ($config['dinner_table_enable']) {
                $dinnerTable = model(Dinner_table::class);
                if ($saleStatus == COMPLETED) {
                    $dinnerTable->release($dinnerTableId);
                } else {
                    $dinnerTable->occupy($dinnerTableId);
                }
            }

            if ($linkedReturn !== null) {
                $header = array_intersect_key($linkedReturn, array_flip([
                    'original_sale_id', 'original_line', 'returned_quantity', 'amount', 'kind', 'refund_channel', 'refund_reference', 'historical_scale',
                ])) + ['return_sale_id' => $saleId, 'request_key' => $returnRequestKey, 'review_hash' => $linkedReturn['review']];
                if (!$this->db->table('pos_linked_returns')->insert($header)
                    || (bccomp($linkedReturn['debt_amount'], '0', 2) > 0 && !$this->db->table('customer_return_credits')->insert([
                        'return_sale_id' => $saleId, 'original_sale_id' => $returnOriginalSaleId, 'amount' => $linkedReturn['debt_amount'],
                    ]))) {
                    $this->db->transRollback();
                    return NEW_ENTRY;
                }
                foreach ($linkedReturn['lines'] as $returnLine) {
                    $returnLine = array_intersect_key($returnLine,array_flip(['original_line','returned_quantity']));
                    if (!$this->db->table('pos_linked_return_lines')->insert($returnLine + ['return_sale_id' => $saleId])) {
                        $this->db->transRollback();
                        return NEW_ENTRY;
                    }
                }
            }
            if ($cashShift !== null) {
                $cashDrawer->recordSale($cashShift, $employeeId, (int) $saleId, $payments ?? [], $receivableAmount,
                    $saleType === SALE_TYPE_RETURN);
                if ($linkedReturn !== null && bccomp($linkedReturn['debt_amount'], '0', 2) > 0) {
                    $cashDrawer->record($cashShift, $employeeId, 'return', 'debt',
                        bcsub('0', $linkedReturn['debt_amount'], 4), (int) $saleId);
                }
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                $this->db->transRollback();

                return NEW_ENTRY;
            }

            $issuedInvoiceNumber = $salesData['invoice_number'];

            return $saleId;
        } catch (\Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }

    /**
     * Serialize invoice writers using an existing, uniquely keyed setting.
     * The InnoDB row lock is released by commit or rollback, even on errors.
     */
    private function lockInvoiceNumbering(): bool
    {
        $table = $this->db->protectIdentifiers($this->db->prefixTable('app_config'));
        $query = $this->db->query("SELECT `key` FROM {$table} WHERE `key` = ? FOR UPDATE", ['sales_invoice_format']);

        return $query !== false && $query->getNumRows() === 1;
    }

    /**
     * The numbering mutex is held from before any transaction reads.
     * Count-based formats retain their existing meaning,
     * but skip occupied values (e.g. manually assigned numbers).
     */
    private function allocateInvoiceNumber(string $format, int $saleId): ?string
    {
        $renderer = new Token_lib();
        $fields   = $renderer->scan($format);
        $count    = isset($fields['CO']) ? $this->get_invoice_count() : null;
        $year     = isset($fields['YCO']) ? $this->get_invoice_number_for_year() : null;
        $sequence = null;
        if (isset($fields['ISEQ'])) {
            $table = $this->db->protectIdentifiers($this->db->prefixTable('app_config'));
            $query = $this->db->query("SELECT value FROM {$table} WHERE `key` = ? FOR UPDATE", ['last_used_invoice_number']);
            $row   = $query === false ? null : $query->getRowArray();
            if ($row === null) {
                return null;
            }
            $sequence = (int) $row['value'] + 1;
        }

        // An invalid constant format cannot be repaired by repeatedly rendering
        // it. Never mutate an explicitly entered invoice number.
        $attempts = $count !== null || $year !== null || $sequence !== null ? 1000 : 1;

        for ($offset = 0; $offset < $attempts; $offset++) {
            $tokens = [];
            if ($count !== null) {
                $tokens[] = new Token_fixed('CO', (string) ($count + $offset));
            }
            if ($year !== null) {
                $tokens[] = new Token_fixed('YCO', (string) ($year + $offset));
            }
            if ($sequence !== null) {
                $tokens[] = new Token_fixed('ISEQ', (string) ($sequence + $offset));
            }
            $candidate = $renderer->render($format, $tokens, false);
            if ($candidate === '' || mb_strlen($candidate) > 32) {
                return null;
            }
            if ($this->check_invoice_number_exists($candidate, $saleId === NEW_ENTRY ? '' : (string) $saleId)) {
                continue;
            }
            if ($sequence !== null && !$this->db->table('app_config')->where('key', 'last_used_invoice_number')->update(['value' => (string) ($sequence + $offset)])) {
                return null;
            }

            return $candidate;
        }

        return null;
    }

    private function evaluateStockForSale(
        array $items,
        Item_quantity $quantities,
        InventoryScopedPolicy $policies,
        string $globalMode,
        int $employeeId,
        ?string $reason,
        ?array &$shortfall,
        array &$overrides,
        array &$balances
    ): bool {
        $demand = [];
        $details = [];
        foreach ($items as $line) {
            $itemId = (int) $line['item_id'];
            $location = (int) $line['item_location'];
            $quantity = ItemUnitMath::soldBase($line);
            if (!isset($details[$itemId])) {
                // Current catalogue reads are protected by the shared item locks already held.
                $query = $this->db->table('items')->select('name, category, stock_type')->where('item_id', $itemId);
                $result = $this->db->query($query->getCompiledSelect() . ' LOCK IN SHARE MODE');
                $details[$itemId] = $result === false ? null : $result->getRowArray();
                if ($details[$itemId] === null) {
                    return false;
                }
            }
            if ((int) $details[$itemId]['stock_type'] !== HAS_STOCK) {
                continue;
            }
            if (bccomp($quantity, '0', 3) < 0) {
                return false;
            }
            if (bccomp($quantity, '0', 3) > 0) {
                $demand[$itemId][$location] = bcadd($demand[$itemId][$location] ?? '0', $quantity, 3);
            }
        }

        ksort($demand, SORT_NUMERIC);
        foreach ($demand as $itemId => $locations) {
            $rule = $policies->resolve($itemId, (string) $details[$itemId]['category'], $globalMode, true);
            $floor = InventoryScopedPolicy::floor($rule);
            ksort($locations, SORT_NUMERIC);
            foreach ($locations as $location => $required) {
                $available = $quantities->lockForSale($itemId, $location);
                if ($available === null) {
                    return false;
                }
                $balances[$itemId][$location] = $available;
                if ($floor === null || bccomp(bcsub($available, $required, 3), $floor, 3) >= 0) {
                    continue;
                }
                $shortfall = [$details[$itemId]['name'], $location, $available, $required, $floor];
                if ($reason === null || trim($reason) === '' || mb_strlen($reason) > 240 || !$policies->mayOverride($employeeId, $location)) {
                    return false;
                }

                $overrides[] = [
                    'item_id' => $itemId, 'location_id' => $location, 'mode' => $rule['mode'],
                    'policy_source' => $rule['source'], 'available' => $available, 'required' => $required, 'floor' => $floor,
                ];
            }
        }

        return true;
    }

    public function getCompletedSaleByRequest(string $key, int $employeeId): ?array
    {
        $sale = $this->builder()->select('sale_id, inventory_request_signature')->getWhere([
            'inventory_request_key' => $key,
            'employee_id' => $employeeId,
            'sale_status' => COMPLETED,
        ])->getRowArray();

        return $sale;
    }

    /**
     * Lock the sale until the current transaction ends.
     */
    private function lockSuspendedSale(int $saleId): bool
    {
        $query = $this->db->query(
            'SELECT sale_status FROM ' . $this->db->prefixTable('sales') . ' WHERE sale_id = ? FOR UPDATE',
            [$saleId]
        );

        if ($query === false) {
            return false;
        }

        $sale = $query->getRow();

        return $sale !== null && (int) $sale->sale_status === SUSPENDED;
    }

    private function applyGiftcardPayment(?string $giftcardNumber, float $amount, int $saleType, string $saleStatus): bool
    {
        $isReturnCredit = $saleType === SALE_TYPE_RETURN && $amount < 0;

        if ($isReturnCredit && $saleStatus != COMPLETED) {
            return true;
        }

        if (empty($giftcardNumber)) {
            return false;
        }

        $giftcard = model(Giftcard::class);

        if ($isReturnCredit) {
            return $giftcard->incrementGiftcardValue($giftcardNumber, abs($amount));
        }

        return $giftcard->decrementGiftcardValue($giftcardNumber, $amount);
    }

    /**
     * Saves sale tax
     */
    public function save_sales_tax(int $saleId, array $sales_taxes): void
    {
        $builder = $this->db->table('sales_taxes');

        foreach ($sales_taxes as $line => $sales_tax) {
            $sales_tax['sale_id'] = $saleId;
            $builder->insert($sales_tax);
        }
    }

    /**
     * Apply customer sales tax if the customer sales tax is enabled
     * The original tax is still supported if the user configures it,
     * but it won't make sense unless it's used exclusively for the purpose
     * of VAT tax which becomes a price component.  VAT taxes must still be reported
     * as a separate tax entry on the invoice.
     */
    public function save_sales_items_taxes(int $saleId, array $sales_item_taxes): void
    {
        $builder = $this->db->table('sales_items_taxes');

        foreach ($sales_item_taxes as $line => $tax_item) {
            $sales_items_taxes = [
                'sale_id'           => $saleId,
                'item_id'           => $tax_item['item_id'],
                'line'              => $tax_item['line'],
                'name'              => $tax_item['name'],
                'percent'           => $tax_item['percent'],
                'tax_type'          => $tax_item['tax_type'],
                'rounding_code'     => $tax_item['rounding_code'],
                'cascade_sequence'  => $tax_item['cascade_sequence'],
                'item_tax_amount'   => $tax_item['item_tax_amount'],
                'sales_tax_code_id' => $tax_item['sales_tax_code_id'],
                'tax_category_id'   => $tax_item['tax_category_id'],
                'jurisdiction_id'   => $tax_item['jurisdiction_id']
            ];

            $builder->insert($sales_items_taxes);
        }
    }

    /**
     * Return the taxes that were charged
     */
    public function get_sales_taxes(int $saleId): array
    {
        $builder = $this->db->table('sales_taxes');
        $builder->where('sale_id', $saleId);
        $builder->orderBy('print_sequence', 'asc');

        $query = $builder->get();

        return $query->getResultArray();
    }

    /**
     * Return the taxes applied to a sale for a particular item
     */
    public function get_sales_item_taxes(int $saleId, int $item_id): array
    {
        $builder = $this->db->table('sales_items_taxes');
        $builder->select('item_id, name, percent');
        $builder->where('sale_id', $saleId);
        $builder->where('item_id', $item_id);

        // Return an array of taxes for an item
        return $builder->get()->getResultArray();
    }

    /**
     * Deletes list of sales
     * @throws ReflectionException
     */
    public function delete_list(array $sale_ids, int $employee_id, bool $update_inventory = true): bool
    {
        $ids = array_values(array_unique(array_map('intval', $sale_ids)));
        if ($ids === [] || !$this->db->transBegin()) {
            return false;
        }
        sort($ids, SORT_NUMERIC);
        try {
            foreach ($ids as $id) {
                if (!$this->lockMutableSale($id) || $this->hasPostedSale([$id])) {
                    $this->db->transRollback();
                    return false;
                }
            }
            foreach ($ids as $id) {
                $this->update_sale_status($id, CANCELED);
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                $this->db->transRollback();
                return false;
            }

            return true;
        } catch (\Throwable $error) {
            $this->db->transRollback();
            log_message('error', 'Cannot cancel draft sale: {message}', ['message' => $error->getMessage()]);

            return false;
        }
    }

    /**
     * Restores list of sales
     */
    public function restore_list(array $sale_ids, int $employee_id, bool $update_inventory = true): bool
    {
        $this->db->transStart();
        sort($sale_ids, SORT_NUMERIC);
        foreach ($sale_ids as $saleId) {
            if (!$this->lockMutableSale((int) $saleId) || $this->hasPostedSale([$saleId])) {
                $this->db->transRollback();
                return false;
            }
            $this->update_sale_status($saleId, SUSPENDED);
        }

        return $this->db->transComplete();
    }

    /**
     * Delete sale.  Hard deletes are not supported for sales transactions.
     * When a sale is "deleted" it is simply changed to a status of canceled.
     * Only unposted drafts can be canceled; posted sales require linked returns.
     * @throws ReflectionException
     */
    /** Stored settlement, never infer a cash refund from a negative cart total. */
    public function getReceiptReturn(int $saleId): ?array
    {
        return $this->db->table('pos_linked_returns AS r')
            ->select('r.original_sale_id, r.kind, r.amount, r.refund_channel, r.refund_reference, COALESCE(c.amount, 0.00) AS debt_amount, r.amount - COALESCE(c.amount, 0.00) AS refund_amount', false)
            ->join('customer_return_credits AS c', 'c.return_sale_id = r.return_sale_id', 'left')
            ->where('r.return_sale_id', $saleId)->get()->getRowArray();
    }

    public function getLinkedReturnReplay(string $key, int $employeeId): ?array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $key)) return null;
        return $this->db->table('pos_linked_returns AS r')->select('r.*')
            ->join('sales AS s', 's.sale_id = r.return_sale_id')
            ->where('r.request_key', $key)->where('s.employee_id', $employeeId)
            ->where('s.sale_type', SALE_TYPE_RETURN)->where('s.sale_status', COMPLETED)->get()->getRowArray();
    }

    /** Original tenders only: later debt collection is a separate receipt. */
    public function getReceiptTenders(int $saleId): array
    {
        return $this->db->table('sales_payments AS p')->select('p.*')
            ->join('customer_collection_receipts AS c', 'c.payment_id = p.payment_id', 'left')
            ->where('p.sale_id', $saleId)->where('c.receipt_id', null)
            ->orderBy('p.payment_id')->get()->getResultArray();
    }

    public function getReturnOriginalId(int $saleId): int
    {
        return (int)($this->db->table('pos_linked_returns')->select('original_sale_id')
            ->where('return_sale_id', $saleId)->get()->getRowArray()['original_sale_id'] ?? 0);
    }

    public function hasLinkedReturn(int $saleId): bool
    {
        return $this->db->tableExists('pos_linked_returns') &&
            $this->db->table('pos_linked_returns')->groupStart()->where('original_sale_id',$saleId)
                ->orWhere('return_sale_id',$saleId)->groupEnd()->countAllResults() > 0;
    }

    public function readOriginalTime(int $saleId): ?string
    {
        $row = $this->builder()->select('sale_time')->where('sale_id', $saleId)->get()->getRowArray();

        return $row['sale_time'] ?? null;
    }

    public function hasPostedSale(array $saleIds): bool
    {
        if ($saleIds === []) {
            return false;
        }

        $ids = array_values(array_filter(array_map('intval', $saleIds), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return false;
        }
        if ($this->builder()->whereIn('sale_id', $ids)->where('sale_status', COMPLETED)->countAllResults() > 0) {
            return true;
        }

        // Legacy cancellations can still have an original stock movement. They cannot be
        // reopened as reusable drafts after a new immutable receipt has been introduced.
        $labels = [];
        foreach ($ids as $id) {
            $labels[] = 'POS ' . $id;
            $labels[] = 'Deleting sale ' . $id;
        }

        return $this->db->table('inventory')->whereIn('trans_comment', $labels)->countAllResults() > 0;
    }

    private function lockMutableSale(int $saleId): bool
    {
        $sales = $this->db->protectIdentifiers('sales', true);
        if (!$this->db->query("SELECT sale_id FROM $sales WHERE sale_id = ? FOR UPDATE", [$saleId])->getRowArray()) {
            return false;
        }

        return !(new CashDrawer($this->db))->wasRecorded($saleId)
            && !$this->hasLinkedReturn($saleId)
            && (!$this->db->tableExists('inventory_deficit_sales') || !model(Inventory_costing::class)->hasDeficitSale($saleId))
            && (!$this->db->tableExists('customer_receivables') || !model(Customer_receivable::class)->containsAny([$saleId]));
    }

    public function delete($saleId = null, bool $purge = false, bool $update_inventory = true, $employee_id = null): bool
    {
        return $this->delete_list([(int) $saleId], (int) $employee_id, $update_inventory);
    }

    /**
     * Gets sale item
     */
    public function getSaleItems(int $saleId): ResultInterface
    {
        $builder = $this->db->table('sales_items');
        $builder->where('sale_id', $saleId);

        return $builder->get();
    }

    /**
     * Used by the invoice and receipt programs
     */
    public function get_sale_items_ordered(int $saleId): ResultInterface
    {
        $config = config(OSPOS::class)->settings;
        $item = model(Item::class);

        $builder = $this->db->table('sales_items AS sales_items');
        $builder->select('
            sales_items.sale_id,
            sales_items.item_id,
            sales_items.description,
            serialnumber,
            sales_items.line,
            quantity_purchased,
            unit_label, unit_key, unit_base_code, unit_revision, unit_factor, unit_fixed_price, unit_anchor.unit_price_base, base_quantity, base_cost_price,
            item_cost_price,
            item_unit_price,
            historical_return_net,
            fx_catalog_exempt,
            fx_catalog_price,
            fx_catalog_revision,
            discount,
            discount_type,
            item_location,
            print_option,
            ' . $item->get_item_name('name') . ',
            category,
            item_type,
            stock_type');
        $builder->join('items AS items', 'sales_items.item_id = items.item_id');
        $builder->join('pos_sale_unit_price_anchors unit_anchor', 'unit_anchor.sale_id = sales_items.sale_id AND unit_anchor.item_id = sales_items.item_id AND unit_anchor.line = sales_items.line', 'left');
        $builder->where('sales_items.sale_id', $saleId);

        // Entry sequence (this will render kits in the expected sequence)
        if ($config['line_sequence'] == '0') {
            $builder->orderBy('sales_items.line', 'asc');
        }
        // Group by Stock Type (nonstock first - type 1, stock next - type 0)
        elseif ($config['line_sequence'] == '1') {
            $builder->orderBy('stock_type', 'desc');
            $builder->orderBy('sales_items.description', 'asc');
            $builder->orderBy('items.name', 'asc');
            $builder->orderBy('items.qty_per_pack', 'asc');
        }
        // Group by Item Category
        elseif ($config['line_sequence'] == '2') {
            $builder->orderBy('category', 'asc');
            $builder->orderBy('sales_items.description', 'asc');
            $builder->orderBy('items.name', 'asc');
            $builder->orderBy('items.qty_per_pack', 'asc');
        }
        // Group by entry sequence in descending sequence (the Standard)
        else {
            $builder->orderBy('sales_items.line', 'desc');
        }

        return $builder->get();
    }

    /**
     * Gets sale payments
     */
    public function getSalePayments(int $saleId): ResultInterface
    {
        $builder = $this->db->table('sales_payments');
        $builder->where('sale_id', $saleId);

        return $builder->get();
    }

    /**
     * Gets sale payment options
     */
    public function get_payment_options(bool $giftcard = true, bool $reward_points = true): array
    {
        $payments = get_payment_options();

        if ($giftcard) {
            $payments[lang('Sales.giftcard')] = lang('Sales.giftcard');
        }

        if ($reward_points) {
            $payments[lang('Sales.rewards')] = lang('Sales.rewards');
        }
        $sale_lib = new Sale_lib();
        if ($sale_lib->get_mode() == 'sale_work_order') {
            $payments[lang('Sales.cash_deposit')] = lang('Sales.cash_deposit');
            $payments[lang('Sales.credit_deposit')] = lang('Sales.credit_deposit');
        }

        return $payments;
    }

    /**
     * Gets sale customer name
     */
    public function get_customer(int $saleId): object
    {
        $customer = model(Customer::class);

        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        return $customer->getInfo($builder->get()->getRow()->customer_id);
    }

    /**
     * Gets sale employee name
     */
    public function get_employee(int $saleId): object
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        $employee = model(Employee::class);

        return $employee->getInfo($builder->get()->getRow()->employee_id);
    }

    /**
     * Checks if quote number exists
     */
    public function check_quote_number_exists(string $quote_number, string $saleId = ''): bool
    {
        $builder = $this->db->table('sales');
        $builder->where('quote_number', $quote_number);

        if (!empty($saleId)) {
            $builder->where('sale_id !=', $saleId);
        }

        return ($builder->get()->getNumRows() == 1);
    }

    /**
     * Checks if invoice number exists
     */
    public function check_invoice_number_exists(string $invoice_number, string $saleId = ''): bool
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number', $invoice_number);

        if (!empty($saleId)) {
            $builder->where('sale_id !=', $saleId);
        }

        return ($builder->get()->getNumRows() == 1);
    }

    /**
     * Checks if work order number exists
     */
    public function check_work_order_number_exists(string $workOrderNumber, string $saleId = ''): bool
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number', $workOrderNumber);
        if (!empty($saleId)) {
            $builder->where('sale_id !=', $saleId);
        }

        return ($builder->get()->getNumRows() == 1);
    }

    /**
     * Gets Giftcard value
     */
    public function get_giftcard_value(string $giftcardNumber): float
    {
        $giftcard = model(Giftcard::class);

        if (!$giftcard->exists($giftcard->getGiftcardId($giftcardNumber))) {
            return 0;
        }

        $builder = $this->db->table('giftcards');
        $builder->where('giftcard_number', $giftcardNumber);

        return $builder->get()->getRow()->value;
    }

    /**
     * Creates sales temporary dimensional table
     * We create a temp table that allows us to do easy report/sales queries
     */
    public function create_temp_table(array $inputs): void
    {
        $config = config(OSPOS::class)->settings;

        if (empty($inputs['sale_id'])) {
            if (empty($config['date_or_time_format'])) {
                $where = 'DATE(sales.sale_time) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date']);
            } else {
                $where = 'sales.sale_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date']));
            }
        } else {
            $where = 'sales.sale_id = ' . $this->db->escape($inputs['sale_id']);
        }

        $decimals = totals_decimals();

        $sale_price = 'COALESCE(sales_items.historical_return_net, CASE WHEN sales_items.discount_type = ' . PERCENT
            . " THEN sales_items.quantity_purchased * sales_items.item_unit_price - ROUND(sales_items.quantity_purchased * sales_items.item_unit_price * sales_items.discount / 100, $decimals) "
            . 'ELSE sales_items.quantity_purchased * (sales_items.item_unit_price - sales_items.discount) END)';

        $sale_cost = 'SUM(sales_items.item_cost_price * sales_items.quantity_purchased)';

        $tax = 'IFNULL(SUM(sales_items_taxes.tax), 0)';
        $sales_tax = 'IFNULL(SUM(sales_items_taxes.sales_tax), 0)';
        $internal_tax = 'IFNULL(SUM(sales_items_taxes.internal_tax), 0)';
        $cash_adjustment = 'IFNULL(SUM(payments.sale_cash_adjustment), 0)';

        $sale_subtotal = "(ROUND(SUM(CASE WHEN sales_items.historical_return_net IS NULL THEN $sale_price ELSE 0 END), $decimals) + COALESCE(SUM(sales_items.historical_return_net),0)) - $internal_tax + $cash_adjustment";
        $sale_total = "(ROUND(SUM(CASE WHEN sales_items.historical_return_net IS NULL THEN $sale_price ELSE 0 END), $decimals) + COALESCE(SUM(sales_items.historical_return_net),0)) + $sales_tax + $cash_adjustment";

        // Create a temporary table to contain all the sum of taxes per sale item
        $sql = 'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_items_taxes_temp') .
            ' (INDEX(sale_id), INDEX(item_id)) ENGINE=MEMORY
            (
                SELECT sales_items_taxes.sale_id AS sale_id,
                    sales_items_taxes.item_id AS item_id,
                    sales_items_taxes.line AS line,
                    SUM(CASE WHEN sales_items.historical_return_net IS NOT NULL THEN sales_items_taxes.item_tax_amount ELSE ROUND(sales_items_taxes.item_tax_amount, ' . $decimals . ') END) AS tax,
                    SUM(CASE WHEN sales_items_taxes.tax_type = 0 THEN CASE WHEN sales_items.historical_return_net IS NOT NULL THEN sales_items_taxes.item_tax_amount ELSE ROUND(sales_items_taxes.item_tax_amount, ' . $decimals . ') END ELSE 0 END) AS internal_tax,
                    SUM(CASE WHEN sales_items_taxes.tax_type = 1 THEN CASE WHEN sales_items.historical_return_net IS NOT NULL THEN sales_items_taxes.item_tax_amount ELSE ROUND(sales_items_taxes.item_tax_amount, ' . $decimals . ') END ELSE 0 END) AS sales_tax
                FROM ' . $this->db->prefixTable('sales_items_taxes') . ' AS sales_items_taxes
                INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales
                    ON sales.sale_id = sales_items_taxes.sale_id
                INNER JOIN ' . $this->db->prefixTable('sales_items') . ' AS sales_items
                    ON sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.line = sales_items_taxes.line
                WHERE ' . $where . '
                GROUP BY sales_items_taxes.sale_id, sales_items_taxes.item_id, sales_items_taxes.line
            )';

        $this->db->query($sql);

        // Create a temporary table to contain all the payment types and amount
        $sql = 'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_payments_temp') .
            ' (PRIMARY KEY(sale_id), INDEX(sale_id))
            (
                SELECT payments.sale_id AS sale_id,
                    SUM(CASE WHEN payments.cash_adjustment = 0 THEN payments.payment_amount ELSE 0 END) AS sale_payment_amount,
                    SUM(CASE WHEN payments.cash_adjustment = 1 THEN payments.payment_amount ELSE 0 END) AS sale_cash_adjustment,
                    SUM(payments.cash_refund) AS sale_cash_refund,
                    GROUP_CONCAT(CONCAT(payments.payment_type, " ", (payments.payment_amount - payments.cash_refund)) SEPARATOR ", ") AS payment_type,
                    GROUP_CONCAT(NULLIF(payments.reference_code, "") SEPARATOR ", ") AS reference_code
                FROM ' . $this->db->prefixTable('sales_payments') . ' AS payments
                INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales
                    ON sales.sale_id = payments.sale_id
                WHERE ' . $where . '
                GROUP BY payments.sale_id
            )';

        $this->db->query($sql);
        $item = model(Item::class);
        $sql = 'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('sales_items_temp') .
            ' (INDEX(sale_date), INDEX(sale_time), INDEX(sale_id))
            (
                SELECT
                    MAX(DATE(sales.sale_time)) AS sale_date,
                    MAX(sales.sale_time) AS sale_time,
                    sales.sale_id AS sale_id,
                    MAX(sales.sale_status) AS sale_status,
                    MAX(sales.sale_type) AS sale_type,
                    MAX(sales.comment) AS comment,
                    MAX(sales.invoice_number) AS invoice_number,
                    MAX(sales.quote_number) AS quote_number,
                    MAX(sales.customer_id) AS customer_id,
                    MAX(CONCAT(customer_p.first_name, " ", customer_p.last_name)) AS customer_name,
                    MAX(customer_p.first_name) AS customer_first_name,
                    MAX(customer_p.last_name) AS customer_last_name,
                    MAX(customer_p.email) AS customer_email,
                    MAX(customer_p.comments) AS customer_comments,
                    MAX(customer.company_name) AS customer_company_name,
                    MAX(sales.employee_id) AS employee_id,
                    MAX(CONCAT(employee.first_name, " ", employee.last_name)) AS employee_name,
                    items.item_id AS item_id,
                    MAX(' . $item->get_item_name() . ') AS name,
                    MAX(items.item_number) AS item_number,
                    MAX(items.category) AS category,
                    MAX(items.supplier_id) AS supplier_id,
                    MAX(sales_items.quantity_purchased) AS quantity_purchased,
                    MAX(sales_items.item_cost_price) AS item_cost_price,
                    MAX(sales_items.item_unit_price) AS item_unit_price,
                    MAX(sales_items.discount) AS discount,
                    sales_items.discount_type AS discount_type,
                    sales_items.line AS line,
                    MAX(sales_items.serialnumber) AS serialnumber,
                    MAX(sales_items.item_location) AS item_location,
                    MAX(sales_items.description) AS description,
                    MAX(payments.payment_type) AS payment_type,
                    MAX(payments.sale_payment_amount) AS sale_payment_amount,
                    ' . "
                    $sale_subtotal AS subtotal,
                    $tax AS tax,
                    $sale_total AS total,
                    $sale_cost AS cost,
                    ($sale_subtotal - $sale_cost) AS profit
                    " . '
                FROM ' . $this->db->prefixTable('sales_items') . ' AS sales_items
                INNER JOIN ' . $this->db->prefixTable('sales') . ' AS sales
                    ON sales_items.sale_id = sales.sale_id
                INNER JOIN ' . $this->db->prefixTable('items') . ' AS items
                    ON sales_items.item_id = items.item_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('sales_payments_temp') . ' AS payments
                    ON sales_items.sale_id = payments.sale_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('suppliers') . ' AS supplier
                    ON items.supplier_id = supplier.person_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('people') . ' AS customer_p
                    ON sales.customer_id = customer_p.person_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('customers') . ' AS customer
                    ON sales.customer_id = customer.person_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('people') . ' AS employee
                    ON sales.employee_id = employee.person_id
                LEFT OUTER JOIN ' . $this->db->prefixTable('sales_items_taxes_temp') . ' AS sales_items_taxes
                    ON sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.item_id = sales_items_taxes.item_id AND sales_items.line = sales_items_taxes.line
                WHERE ' . $where . '
                GROUP BY sales.sale_id, items.item_id, sales_items.line, sales_items.discount_type
            )';

        $this->db->query($sql);
    }

    /**
     * Retrieves all sales that are in a suspended state
     */
    public function get_all_suspended(?int $customer_id = null): array
    {
        if ($customer_id == NEW_ENTRY) {
            $query = $this->db->query("SELECT sale_id, case when sale_type = '" . SALE_TYPE_QUOTE . "' THEN quote_number WHEN sale_type = '" . SALE_TYPE_WORK_ORDER . "' THEN work_order_number else sale_id end as doc_id, sale_id as suspended_sale_id, sale_status, sale_time, dinner_table_id, customer_id, employee_id, comment FROM "
                . $this->db->prefixTable('sales') . ' where sale_status = ' . SUSPENDED);
        } else {
            $query = $this->db->query("SELECT sale_id, case when sale_type = '" . SALE_TYPE_QUOTE . "' THEN quote_number WHEN sale_type = '" . SALE_TYPE_WORK_ORDER . "' THEN work_order_number else sale_id end as doc_id, sale_status, sale_time, dinner_table_id, customer_id, employee_id, comment FROM "
                . $this->db->prefixTable('sales') . ' where sale_status = ' . SUSPENDED . ' AND customer_id = ' . $customer_id);
        }

        return $query ? $query->getResultArray() : [];
    }

    /**
     * Gets the dinner table for the selected sale
     */
    public function get_dinner_table(int $saleId)
    {
        if ($saleId == NEW_ENTRY) {
            return null;
        }

        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        return $builder->get()->getRow()->dinner_table_id;
    }

    /**
     * Gets the sale type for the selected sale
     */
    public function get_sale_type(int $saleId)
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        return $builder->get()->getRow()->sale_type;
    }

    /**
     * Gets the sale status for the selected sale
     */
    public function getSaleStatus(int $saleId): ?int
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        $row = $builder->get()->getRow();

        return $row === null ? null : $row->sale_status;
    }

    public function update_sale_status(int $saleId, int $sale_status): void
    {
        $builder = $this->db->table('sales');

        $builder->where('sale_id', $saleId);
        $builder->update(['sale_status' => $sale_status]);
    }

    /**
     * Gets the quote_number for the selected sale
     */
    public function get_quote_number(int $saleId): ?string
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        $row = $builder->get()->getRow();

        if ($row != null) {
            return $row->quote_number;
        }

        return null;
    }

    /**
     * Gets the work order number for the selected sale
     */
    public function get_work_order_number(int $saleId): ?string
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        $row = $builder->get()->getRow();

        if ($row != null) {
            return $row->work_order_number;
        }

        return null;
    }

    /**
     * Gets the quote_number for the selected sale
     */
    public function get_comment(int $saleId): ?string
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);

        $row = $builder->get()->getRow();

        if ($row != null) {
            return $row->comment;
        }

        return null;
    }

    /**
     * Gets total of suspended invoices rows
     */
    public function get_suspended_invoice_count(): int
    {
        $builder = $this->db->table('sales');
        $builder->where('invoice_number IS NOT NULL');
        $builder->where('sale_status', SUSPENDED);

        return $builder->countAllResults();
    }

    /**
     * Removes a selected sale from the sales table.
     * This function should only be called for suspended sales that are being restored to the current cart
     */
    public function delete_suspended_sale(int $saleId): bool
    {
        // Run these queries as a transaction, we want to make sure we do all or nothing
        $this->db->transStart();
        $config = config(OSPOS::class)->settings;

        if ($config['dinner_table_enable']) {
            $dinnerTable = model(Dinner_table::class);
            $dinnerTableId = $this->get_dinner_table($saleId);
            $dinnerTable->release($dinnerTableId);
        }

        $this->update_sale_status($saleId, CANCELED);

        $this->db->transComplete();

        return $this->db->transStatus();
    }

    /**
     * This clears the sales detail for a given sale_id before the detail is re-saved.
     * This allows us to reuse the same sale_id
     */
    public function clear_suspended_sale_detail(int $saleId): bool
    {
        $this->db->transStart();
        $config = config(OSPOS::class)->settings;

        if ($config['dinner_table_enable']) {
            $dinnerTable = model(Dinner_table::class);
            $dinnerTableId = $this->get_dinner_table($saleId);
            $dinnerTable->release($dinnerTableId);
        }

        $builder = $this->db->table('sales_payments');
        $builder->delete(['sale_id' => $saleId]);

        $builder = $this->db->table('sales_items_taxes');
        $builder->delete(['sale_id' => $saleId]);

        $builder = $this->db->table('sales_items');
        $builder->delete(['sale_id' => $saleId]);

        $builder = $this->db->table('sales_taxes');
        $builder->delete(['sale_id' => $saleId]);

        $this->db->transComplete();

        return $this->db->transStatus();
    }

    /**
     * Gets suspended sale info
     */
    public function get_suspended_sale_info(int $saleId): ResultInterface
    {
        $builder = $this->db->table('sales');
        $builder->where('sale_id', $saleId);
        $builder->join('people', 'people.person_id = sales.customer_id', 'LEFT');
        $builder->where('sale_status', SUSPENDED);

        return $builder->get();
    }

    private function save_customer_rewards(int $customer_id, int $saleId, float $total_amount, float $total_amount_used): void
    {
        $config = config(OSPOS::class)->settings;

        if (!empty($customer_id) && $config['customer_reward_enable']) {
            $customer = model(Customer::class);
            $customerRewards = model(Customer_rewards::class);
            $rewards = model(Rewards::class);

            $packageId = $customer->getInfo($customer_id)->package_id;

            if (! empty($packageId)) {
                $pointsPercent     = $customerRewards->get_points_percent($packageId);
                $pointsPercent     = ($pointsPercent === null ? 0 : $pointsPercent);
                $totalAmountEarned = ($total_amount * $pointsPercent / 100);

                $customer->adjustRewardPoints($customer_id, $totalAmountEarned);

                $rewardsData = ['sale_id' => $saleId, 'earned' => $totalAmountEarned, 'used' => $total_amount_used];

                $rewards->save_value($rewardsData);
            }
        }
    }

    /**
     * Creates a temporary table to store the sales_payments data
     */
    private function create_temp_table_sales_payments_data(string $where): void
    {
        $builder = $this->db->table('sales_payments AS payments');
        $builder->select([
            'payments.sale_id',
            'SUM(CASE WHEN `payments`.`cash_adjustment` = 0 THEN `payments`.`payment_amount` ELSE 0 END) AS sale_payment_amount',
            'SUM(CASE WHEN `payments`.`cash_adjustment` = 1 THEN `payments`.`payment_amount` ELSE 0 END) AS sale_cash_adjustment',
            'SUM(`payments`.`cash_refund`) AS sale_cash_refund',
            'GROUP_CONCAT(CONCAT(`payments`.`payment_type`, " ", (`payments`.`payment_amount` - `payments`.`cash_refund`)) SEPARATOR ", ") AS payment_type',
            'GROUP_CONCAT(NULLIF(`payments`.`reference_code`, "") SEPARATOR ", ") AS reference_code'
        ]);
        $builder->join('sales', 'sales.sale_id = payments.sale_id', 'inner');
        $builder->where($where);
        $builder->groupBy('payments.sale_id');

        $subQuery = $builder->getCompiledSelect();
        log_message('error', $subQuery);

        $this->db->query('CREATE TEMPORARY TABLE IF NOT EXISTS '
            . $this->db->prefixTable('sales_search_payments_temp')
            . ' (PRIMARY KEY(`sale_id`), INDEX(`sale_id`)) AS (' . $subQuery . ')');
    }

    /**
     * Temporary table to store the sales_items_taxes data
     */
    private function create_temp_table_sales_items_taxes_data(string $where): void
    {

        $builder = $this->db->table('sales_items_taxes AS sales_items_taxes');
        $builder->select([
            'sales_items_taxes.sale_id AS sale_id',
            'sales_items_taxes.item_id AS item_id',
            'sales_items_taxes.line AS line',
            'SUM(sales_items_taxes.item_tax_amount) AS tax',
            'SUM(CASE WHEN sales_items_taxes.tax_type = 0 THEN sales_items_taxes.item_tax_amount ELSE 0 END) AS internal_tax',
            'SUM(CASE WHEN sales_items_taxes.tax_type = 1 THEN sales_items_taxes.item_tax_amount ELSE 0 END) AS sales_tax'
        ]);
        $builder->join('sales', 'sales.sale_id = sales_items_taxes.sale_id', 'inner');
        $builder->join('sales_items', 'sales_items.sale_id = sales_items_taxes.sale_id AND sales_items.line = sales_items_taxes.line', 'inner');
        $builder->where($where);
        $builder->groupBy(['sale_id', 'item_id', 'line']);
        $subQuery = $builder->getCompiledSelect();

        $this->db->query('CREATE TEMPORARY TABLE IF NOT EXISTS '
            . $this->db->prefixTable('sales_items_taxes_temp')
            . ' (INDEX(sale_id), INDEX(item_id)) ENGINE=MEMORY AS (' . $subQuery . ')');
    }

    /**
     * @param string $search
     */
    private function add_filters_to_query(?string $search, array $filters, BaseBuilder $builder): void
    {
        if (!empty($search)) {
            if ($filters['is_valid_receipt']) {
                $pieces = explode(' ', $search);
                $builder->where('sales.sale_id', $pieces[1]);
            } else {
                $builder->groupStart();
                // Customer last name
                $builder->like('customer_p.last_name', $search);
                // Customer first name
                $builder->orLike('customer_p.first_name', $search);
                // Customer first and last name
                $builder->orLike('CONCAT(customer_p.first_name, " ", customer_p.last_name)', $search);
                // Customer company name
                $builder->orLike('customer.company_name', $search);
                if (ctype_digit($search)) {
                    $builder->orWhere('sales.sale_id', $search);    // Sale ID
                }
                $builder->groupEnd();
            }
        }

        if ($filters['location_id'] != 'all') {
            $builder->where('sales_items.item_location', $filters['location_id']);
        }

        if ($filters['selected_customer'] != false) {
            $sale_lib = new Sale_lib();
            $builder->where('sales.customer_id', $sale_lib->get_customer());
        }


        if ($filters['only_invoices']) {
            $builder->where('sales.invoice_number IS NOT NULL');
        }

        if ($filters['only_cash']) {
            $builder->like('payments.payment_type', lang('Sales.cash'));
        }

        if ($filters['only_creditcard']) {
            $builder->like('payments.payment_type', lang('Sales.credit'));
        }

        if ($filters['only_debit']) {
            $builder->like('payments.payment_type', lang('Sales.debit'));
        }

        if ($filters['only_due']) {
            $this->filterCreditSales($builder);
        }

        if ($filters['only_check']) {
            $builder->like('payments.payment_type', lang('Sales.check'));
        }

        if ($filters['only_bank_transfer']) {
            $builder->like('payments.payment_type', lang('Sales.bank_transfer'));
        }

        if ($filters['only_wallet']) {
            $builder->like('payments.payment_type', lang('Sales.wallet'));
        }
    }
}
