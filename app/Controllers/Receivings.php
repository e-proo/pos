<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\FxRetailMath;
use App\Libraries\PurchaseFx;
use App\Libraries\PurchaseInvoiceInput;
use App\Libraries\PurchasePrint;
use App\Libraries\Receiving_lib;
use App\Libraries\Token_lib;
use App\Models\FxRetail;
use App\Models\Inventory;
use App\Models\Inventory_control;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\ItemUnitProfile;
use App\Models\PurchaseCurrencyInvoice;
use App\Models\PurchaseFxRate;
use App\Models\Receiving;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use ReflectionException;
use Throwable;

class Receivings extends Secure_Controller
{
    private Receiving_lib $receiving_lib;
    private Token_lib $token_lib;
    private Barcode_lib $barcode_lib;
    private Inventory $inventory;
    private Item $item;
    private Item_kit $item_kit;
    private Receiving $receiving;
    private Stock_location $stock_location;
    private Supplier $supplier;
    private array $config;

    public function __construct()
    {
        parent::__construct('receivings');

        $this->receiving_lib = new Receiving_lib();
        $this->token_lib = new Token_lib();
        $this->barcode_lib = new Barcode_lib();

        $this->inventory = model(Inventory::class);
        $this->item_kit = model(Item_kit::class);
        $this->item = model(Item::class);
        $this->receiving = model(Receiving::class);
        $this->stock_location = model(Stock_location::class);
        $this->supplier = model(Supplier::class);
        $this->config = config(OSPOS::class)->settings;
    }

    public function getIndex(): string
    {
        return $this->_reload();
    }

    /**
     * Returns search suggestions for an item. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function getItemSearch(): ResponseInterface
    {
        $search      = $this->request->getGet('term');
        $suggestions = $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true);
        $suggestions = model(ItemUnitProfile::class)->suggestions($suggestions, (string) $search);
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        return $this->response->setJSON($suggestions);
    }

    /**
     * Gets search suggestions for a stock item. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function getStockItemSearch(): ResponseInterface
    {
        $search      = $this->request->getGet('term');
        $suggestions = $this->item->get_stock_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true);
        $suggestions = model(ItemUnitProfile::class)->suggestions($suggestions, (string) $search);
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        return $this->response->setJSON($suggestions);
    }

    /**
     * Set supplier if it exists in the database. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postSelectSupplier(): string
    {
        $supplier_id = $this->request->getPost('supplier', FILTER_SANITIZE_NUMBER_INT);
        if ($this->supplier->exists($supplier_id)) {
            $this->receiving_lib->set_supplier($supplier_id);
        }

        return $this->_reload();
    }

    /**
     * Change receiving mode for current receiving. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postChangeMode(): string
    {
        $stockDestination = $this->request->getPost('stock_destination', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $stockSource = $this->request->getPost('stock_source', FILTER_SANITIZE_NUMBER_INT);

        if ((!$stockSource || $stockSource == $this->receiving_lib->get_stock_source()) &&
            (!$stockDestination || $stockDestination == $this->receiving_lib->get_stock_destination())
        ) {
            $this->receiving_lib->clear_reference();
            $mode = $this->request->getPost('mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $this->receiving_lib->set_mode($mode);
        } elseif ($this->stock_location->is_allowed_location($stockSource, 'receivings') &&
            ($stockDestination === null ||
                $this->stock_location->is_allowed_location((int) $stockDestination, 'receivings'))
        ) {
            $this->receiving_lib->set_stock_source($stockSource);
            $this->receiving_lib->set_stock_destination($stockDestination);
        }

        return $this->_reload();
    }

    /**
     * Sets receiving comment. Used in app/Views/receivings/receiving.php
     * @noinspection PhpUnused
     */
    public function postSetComment(): ResponseInterface
    {
        $this->receiving_lib->set_comment($this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the print after sale flag for the receiving. Used in app/Views/receivings/receiving.php
     * @noinspection PhpUnused
     */
    public function postSetPrintAfterSale(): ResponseInterface
    {
        $this->receiving_lib->set_print_after_sale(in_array($this->request->getPost('recv_print_after_sale'), ['true', '1', 1, true], true));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the reference number for the receiving.  Used in app/Views/receivings/receiving.php
     * @noinspection PhpUnused
     */
    public function postSetReference(): ResponseInterface
    {
        $this->receiving_lib->set_reference($this->request->getPost('recv_reference', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Add an item to the receiving. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postAdd(): string
    {
        $data = [];

        $mode                                     = $this->receiving_lib->get_mode();
        $item_id_or_number_or_item_kit_or_receipt = $this->request->getPost('item', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $unitSelection                            = null;
        if (is_string($item_id_or_number_or_item_kit_or_receipt)) {
            try {
                $unitSelection = model(ItemUnitProfile::class)->resolveSelection($item_id_or_number_or_item_kit_or_receipt);
                if ($unitSelection && $this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
                    return $this->_reload(['error' => lang('ItemUnits.barcode_conflict')]);
                }
            } catch (DomainException $error) {
                return $this->_reload(['error' => lang('ItemUnits.' . $error->getMessage())]);
            }
        }
        if ($unitSelection) {
            $quantity                                 = 1;
            $item_id_or_number_or_item_kit_or_receipt = (string) $unitSelection['item_id'];
        } else {
            $this->token_lib->parse_barcode($quantity, $price, $item_id_or_number_or_item_kit_or_receipt);
        }
        $quantity = ($mode == 'receive' || $mode == 'requisition') ? $quantity : -$quantity;
        $item_location = $this->receiving_lib->get_stock_source();
        $discount      = $this->config['default_receivings_discount'];
        $discountType  = $this->config['default_receivings_discount_type'];

        if ($mode == 'return' && $this->receiving->is_valid_receipt($item_id_or_number_or_item_kit_or_receipt)) {
            $this->receiving_lib->return_entire_receiving($item_id_or_number_or_item_kit_or_receipt);
        } elseif (!$unitSelection && $this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
            $this->receiving_lib->add_item_kit($item_id_or_number_or_item_kit_or_receipt, $item_location, $discount, $discountType);
        } elseif (!$this->receiving_lib->add_item($item_id_or_number_or_item_kit_or_receipt, $quantity, $item_location, $discount, $discountType, unitSnapshot: $unitSelection['snapshot'] ?? null)) {
            $data['error'] = lang('Receivings.unable_to_add_item');
        }

        return $this->_reload($data);
    }

    /**
     * Edit line item in current receiving. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postEditItem(int|string|null $itemId): string
    {
        $data = [];

        $validationRule = [
            'price'    => 'trim|required|decimal_locale',
            'quantity' => 'trim|required|decimal_locale',
            'discount' => 'trim|permit_empty|decimal_locale',
        ];

        $price                = parse_decimals($this->request->getPost('price'));
        $quantity             = parse_decimals($this->request->getPost('quantity'), 3);
        $rawReceivingQuantity = parse_quantity($this->request->getPost('receiving_quantity'));

        $description  = $this->request->getPost('description', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $serialNumber = $this->request->getPost('serialnumber', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? '';
        $discountType = $this->request->getPost('discount_type', FILTER_SANITIZE_NUMBER_INT);
        $discount     = $discountType
            ? parse_quantity(filter_var($this->request->getPost('discount'), FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION))
            : parse_decimals(filter_var($this->request->getPost('discount'), FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION));

        $receivingQuantity = filter_var($rawReceivingQuantity, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);

        if ($this->validate($validationRule)) {
            if (!$this->receiving_lib->edit_item($itemId, $description, $serialNumber, $quantity, $discount, $discountType, $price, $receivingQuantity)) {
                $data['error'] = lang('ItemUnits.sale_unit_invalid');
            }
        } else {
            $data['error'] = lang('Receivings.error_editing_item');
        }

        return $this->_reload($data);
    }

    /**
     * Edit a receiving. Used in app/Controllers/Receivings.php
     * @return string
     * @noinspection PhpUnused
     */
    public function getEdit($receiving_id): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_receivings', $personId)) {
            return redirect()->to('no_access/receivings/reports_receivings');
        }

        if (!$this->receiving->exists((int)$receiving_id)) {
            return $this->response->setStatusCode(404);
        }
        foreach ($this->receiving->get_receiving_items((int)$receiving_id)->getResultArray() as $line) {
            if (!$this->stock_location->is_allowed_location((int)$line['item_location'], 'receivings')) {
                return $this->response->setStatusCode(403);
            }
        }

        $data = [];

        $data['suppliers'] = ['' => 'No Supplier'];
        foreach ($this->supplier->get_all()->getResult() as $supplier) {
            $data['suppliers'][$supplier->person_id] = $supplier->first_name . ' ' . $supplier->last_name;
        }

        $receiving_info = $this->receiving->get_info($receiving_id)->getRowArray();

        $current_employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $can_assign_employee = $this->employee->has_grant('employees', $current_employee_id);

        $data['employees'] = [];
        if ($can_assign_employee) {
            foreach ($this->employee->get_all()->getResult() as $employee) {
                $data['employees'][$employee->person_id] = $employee->first_name . ' ' . $employee->last_name;
            }
        } else {
            $stored_employee_id = $receiving_info['employee_id'];
            $stored_employee = $this->employee->getInfo($stored_employee_id);
            $data['employees'][$stored_employee_id] = $stored_employee->first_name . ' ' . $stored_employee->last_name;
        }

        $data['selected_supplier_name'] = !empty($receiving_info['supplier_id']) ? $receiving_info['company_name'] : '';
        $data['selected_supplier_id'] = $receiving_info['supplier_id'];
        $data['receiving_info'] = $receiving_info;
        $data['can_assign_employee'] = $can_assign_employee;

        return view('receivings/form', $data);
    }

    /**
     * Deletes an item from the current receiving. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postDeleteItem($item_number): string
    {
        $this->receiving_lib->delete_item($item_number);

        return $this->_reload();
    }

    /**
     * @throws ReflectionException
     */
    public function postDelete(int $receiving_id = -1, bool $update_inventory = true): ResponseInterface
    {
        $personId = (int) $this->session->get('person_id');
        if (!$this->employee->isAdmin($personId) || !$this->employee->has_grant('reports_receivings', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Receivings.not_authorized')]);
        }
        $reason = Inventory_control::parseReason($this->request->getPost('reason'));
        $id = $receiving_id > 0 ? $receiving_id : filter_var($this->request->getPost('receiving_id'), FILTER_VALIDATE_INT);
        if (!$update_inventory || $reason === null || $id === false || $id < 1) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => lang('InventoryControl.input')]);
        }
        $reverse = $this->receiving->reverse($id, $personId, $reason, $this->stock_location->get_allowed_locations('receivings'));
        return $this->controlResponse($reverse === null ? 409 : 200, ['reversal_id' => $reverse]);
    }

    public function getStockControl(): ResponseInterface|string
    {
        $actor = (int) $this->session->get('person_id');
        if (!$this->employee->isAdmin($actor)) {
            return $this->response->setStatusCode(403);
        }
        return view('receivings/stock_control', [
            'locations' => $this->stock_location->get_allowed_locations('receivings'),
            'window' => model(Inventory_control::class)->window(),
        ]);
    }

    public function postStockWindow(): ResponseInterface
    {
        $actor = (int) $this->session->get('person_id');
        if (!$this->employee->isAdmin($actor)) {
            return $this->response->setStatusCode(403);
        }
        $reason = Inventory_control::parseReason($this->request->getPost('reason'));
        $date = Inventory_control::parseDate($this->request->getPost('effective_date'));
        $kind = $this->request->getPost('kind');
        if ($reason === null || $date === null || !is_string($kind)) {
            return $this->controlResponse(422);
        }
        try {
            model(Inventory_control::class)->configureWindow($kind, $date, $actor, $reason);
            return $this->controlResponse(200);
        } catch (DomainException) {
            return $this->controlResponse(409);
        } catch (Throwable $error) {
            log_message('error', $error->getMessage());
            return $this->controlResponse(500);
        }
    }

    public function getStockAsOf(): ResponseInterface
    {
        $actor = (int) $this->session->get('person_id');
        $item = filter_var($this->request->getGet('item_id'), FILTER_VALIDATE_INT);
        $location = filter_var($this->request->getGet('location_id'), FILTER_VALIDATE_INT);
        $date = Inventory_control::parseDate($this->request->getGet('as_of'));
        if (!$this->employee->isAdmin($actor) || $location === false || $location < 1
            || !$this->stock_location->is_allowed_location($location, 'receivings')) {
            return $this->response->setStatusCode(403);
        }
        if ($date === null || $date > date('Y-m-d') || $item === false || $item < 1) {
            return $this->controlResponse(422);
        }
        return $this->controlResponse(200, $this->inventory->stockAsOf($item, $location, $date));
    }

    private function controlResponse(int $status, array $data = []): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setJSON($data + [
            'success' => $status === 200,
            'message' => lang('InventoryControl.' . ($status === 200 ? 'ok' : ($status === 422 ? 'input' : 'blocked'))),
        ]);
    }

    /**
     * Removes a supplier from a receiving. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postRemoveSupplier(): string
    {
        $this->receiving_lib->clear_reference();
        $this->receiving_lib->remove_supplier();

        return $this->_reload();
    }

    /**
     * Complete and finalize receiving.  Used in app/Views/receivings/receiving.php
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postComplete(): string
    {
        $key = $this->requestedCompletionKey();
        if ($key === null || $this->receiving_lib->get_mode() === 'requisition') {
            return $this->_reload(['error' => lang('Receivings.transaction_failed')]);
        }

        $rawDate = $this->request->getPost('effective_date');
        $rawReason = $this->request->getPost('historical_reason');
        $date = ($rawDate === null || $rawDate === '') ? null : Inventory_control::parseDate($rawDate);
        $reason = Inventory_control::parseReason($rawReason);
        if ($date === null && (($rawDate !== null && $rawDate !== '') || ($rawReason !== null && $rawReason !== ''))) {
            return $this->_reload(['error' => lang('InventoryControl.input')]);
        }
        if ($date !== null && (!$this->employee->isAdmin((int) $this->session->get('person_id'))
            || $this->receiving_lib->get_mode() !== 'receive' || $reason === null)) {
            return $this->_reload(['error' => lang('InventoryControl.blocked')]);
        }

        try {
            $invoice = $this->submittedPurchaseInvoice();
            return $this->completeReceiving($key, effectiveDate: $date, reason: $reason, submittedInvoice: $invoice);
        } catch (DomainException|InvalidArgumentException $error) {
            $this->response->setStatusCode(match ($error->getMessage()) {
                'forbidden' => 403,
                'reference_conflict', 'preview_stale' => 409,
                default => 422,
            });

            return $this->_reload(['error' => lang('PurchaseFx.' . match ($error->getMessage()) {
                'purchase_rate_missing' => 'missing',
                'reference_conflict' => 'invoice_conflict',
                'preview_stale' => 'preview_stale',
                'forbidden' => 'invoice_forbidden',
                default => 'invoice_invalid',
            })]);
        }
    }

    public function postPurchasePreview(): ResponseInterface
    {
        $response = $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $submitted = $this->submittedPurchaseInvoice(preview: true);
            $key = $this->requestedCompletionKey();
            $cart = $this->receiving_lib->get_cart();
            $supplierId = $this->receiving_lib->get_supplier();
            if ($submitted === null || $submitted['currency'] === 'YER' || $key === null
                || $this->session->get('receiving_request_key') !== $key
                || $this->receiving_lib->get_mode() !== 'receive') {
                throw new DomainException('invalid');
            }
            foreach ($cart as $item) {
                if (!$this->stock_location->is_allowed_location((int) $item['item_location'], 'receivings')) {
                    throw new DomainException('forbidden');
                }
            }
            $partial = $this->request->getPost('purchase_partial') === '1';
            if ($partial && !$submitted['inline']) {
                throw new DomainException('invalid');
            }
            $data = ['cart' => $partial
                ? array_filter($cart, static fn (array $item): bool => isset($submitted['fields'][(int) $item['line']]))
                : $cart];
            $invoice = $this->buildPurchaseInvoice($submitted, $data, $partial);
            $comparison = $this->purchaseComparison($invoice);

            return $response->setJSON([
                'fingerprint' => $partial ? '' : $this->purchasePreviewFingerprint($key, $supplierId, $invoice, $comparison),
                'currency' => $submitted['currency'],
                'rate' => FxRetailMath::visible($invoice['quote']['yer_per_unit']),
                'date' => $submitted['date'],
                'original_total' => FxRetailMath::visible($invoice['total']),
                'total' => FxRetailMath::visible($data['total']),
                'lines' => $comparison,
            ]);
        } catch (DomainException|InvalidArgumentException $error) {
            $code = $error->getMessage();

            return $response->setStatusCode($code === 'forbidden' ? 403 : 422)->setJSON([
                'message' => lang('PurchaseFx.' . match ($code) {
                    'forbidden' => 'invoice_forbidden',
                    'purchase_rate_missing' => 'preview_missing_rate',
                    default => 'preview_check',
                }),
            ]);
        }
    }

    private function purchasePreviewFingerprint(string $key, int $supplierId, array $invoice, array $comparison): string
    {
        return hash('sha256', serialize([$key, $supplierId, $invoice['currency'], $invoice['date'],
            $invoice['quote'], $invoice['lines'], $comparison]));
    }

    private function purchaseComparison(array $invoice): array
    {
        $ids = array_values(array_unique(array_column($invoice['lines'], 'item_id')));
        $db = db_connect();
        $canReprice = $this->employee->isAdmin((int) $this->session->get('person_id'));
        $catalogue = $db->table('items i')->select('i.item_id,i.cost_price,i.unit_price,i.qty_per_pack,i.pack_name');
        if ($canReprice) {
            $catalogue->select('s.margin_kind,s.margin_target,s.source_unit_label,s.source_unit_qty')
                ->join('fx_retail_sources s', 's.item_id = i.item_id', 'left');
        }
        $items = array_column($catalogue->where('i.deleted', 0)->whereIn('i.item_id', $ids)->get()->getResultArray(), null, 'item_id');
        $settings = $canReprice ? model(FxRetail::class)->settings() : null;
        $result = [];
        foreach ($invoice['lines'] as $index => $line) {
            $item = $items[$line['item_id']] ?? null;
            if ($item === null) {
                throw new DomainException('invalid');
            }
            $new = $line['historical_yer_unit_cost'];
            $delta = bcsub($new, $item['cost_price'], 4);
            $pack = (string) $item['qty_per_pack'];
            $retailCost = bcmul($new, $pack, 4);
            $suggested = null;
            if (!empty($settings['enabled']) && in_array($item['margin_kind'], ['fixed', 'percentage'], true)
                && $item['source_unit_label'] === (string) $item['pack_name'] && bccomp($item['source_unit_qty'], $pack, 3) === 0) {
                try {
                    $source = bcadd(bcdiv(bcmul($line['original_line_total'], $pack, 12), $line['base_quantity'], 12), '0.000000005', 8);
                    $calculation = FxRetailMath::calculate($invoice['currency'], $source, $invoice['quote']['yer_per_unit'],
                        $item['margin_kind'], $item['margin_target'], (int) $settings['rounding_step']);
                    $suggested = $calculation['nearest_eligible'] ? $calculation['nearest'] : $calculation['safe'];
                } catch (InvalidArgumentException) {
                    // A non-suggestible line does not prevent recording a valid purchase.
                }
            }
            $result[] = [
                'line'          => $index,
                'old'           => FxRetailMath::visible($item['cost_price']),
                'new'           => FxRetailMath::visible($new),
                'new_display'   => FxRetailMath::visible(bcmul($new, $line['original_measure_factor'] ?? '1', 8)),
                'delta'         => (bccomp($delta, '0', 4) > 0 ? '+' : '') . FxRetailMath::visible($delta),
                'base_quantity' => FxRetailMath::visible($line['base_quantity']),
                'line_total'    => FxRetailMath::visible($line['historical_yer_total']),
                'retail'        => FxRetailMath::visible($item['unit_price']),
                'retail_cost'   => FxRetailMath::visible($retailCost),
                'pack'          => FxRetailMath::visible($pack),
                'below_cost'    => bccomp($item['unit_price'], $retailCost, 4) < 0,
                'suggested'     => $suggested,
            ];
        }

        return $result;
    }

    private function submittedPurchaseInvoice(bool $preview = false): ?array
    {
        $currency = $this->request->getPost('purchase_currency');
        if ($currency === null || $currency === '') {
            return null;
        }
        if (!$this->canManagePurchaseInvoice() || !$this->employee->has_grant('receivings', (int) $this->session->get('person_id'))) {
            throw new DomainException('forbidden');
        }
        $invoiceDate = $this->request->getPost('purchase_invoice_date');
        $reference = $preview ? '' : $this->request->getPost('purchase_invoice_reference');
        if (!is_string($currency) || !is_string($invoiceDate) || !is_string($reference)) {
            throw new DomainException('invalid');
        }
        $now = new DateTimeImmutable();
        $date = PurchaseInvoiceInput::date($invoiceDate, $now->getTimezone(), $now);
        $fields = PurchaseInvoiceInput::cartFields(
            $this->request->getPost('purchase_unit_price'), $this->request->getPost('purchase_discount'),
            $this->request->getPost('purchase_discount_type'), $this->request->getPost('purchase_charges'),
        );
        $currency = PurchaseFx::currency($currency);
        $reference = $preview ? '' : PurchaseInvoiceInput::reference($reference);

        $inline = $this->request->getPost('purchase_inline') === '1';
        $referenceCosts = [];
        if (!$preview && $inline && $currency !== 'YER') {
            $candidates = $this->request->getPost('purchase_reference_cost') ?? [];
            if (!is_array($candidates) || array_diff_key($candidates, $fields) !== []) {
                throw new DomainException('invalid');
            }
            foreach ($candidates as $line => $value) {
                if ($value === '') {
                    continue;
                }
                if (!$this->employee->isAdmin((int) $this->session->get('person_id'))
                    || !$this->employee->has_grant('items', (int) $this->session->get('person_id'))) {
                    throw new DomainException('forbidden');
                }
                $referenceCosts[$line] = PurchaseInvoiceInput::amount($value);
            }
        }

        return [
            'reference'       => $reference,
            'inline'          => $inline,
            'reference_costs' => $referenceCosts,
            'date_object'     => $date,
            'date'            => $invoiceDate,
            'currency'        => $currency,
            'request_hash'    => hash('sha256', serialize($inline ? [$currency, $invoiceDate, $reference, $fields, $referenceCosts] : [$currency, $invoiceDate, $reference, $fields])),
            'fields'          => $fields,
        ];
    }

    private function buildPurchaseInvoice(array $submitted, array &$data, bool $partial = false): array
    {
        $now            = new DateTimeImmutable();
        $quote          = model(PurchaseFxRate::class)->snapshot($submitted['currency'], PurchaseInvoiceInput::quoteTime($submitted['date_object'], $now), $now);
        $invoiceLines   = [];
        $catalogueCosts = [];
        $total          = '0.0000';

        foreach ($data['cart'] as &$item) {
            $line   = (int) $item['line'];
            $fields = $submitted['fields'][$line] ?? null;
            if ($fields === null || isset($invoiceLines[$line])) {
                throw new DomainException('invalid');
            }
            $quantity    = number_format((float) $item['quantity'], 3, '.', '');
            $factor      = number_format((float) $item['receiving_quantity'], 3, '.', '');
            $raw         = bcmul($quantity, bccomp($factor, '0', 3) === 0 ? '1' : $factor, 6);
            $base        = bcadd($raw, '0.0005', 3);
            $invoiceLine = PurchaseInvoiceInput::buildLine(
                $base,
                $fields['price'],
                $fields['discount'],
                $fields['type'],
                $fields['charges'],
                $quote,
                isset($item['unit_snapshot']) ? $quantity : null,
                isset($item['unit_snapshot']) ? $factor : null,
            );
            $invoiceLines[$line] = [
                'item_id'     => (int) $item['item_id'],
                'location_id' => (int) $item['item_location'],
            ] + $invoiceLine;
            if (isset($submitted['reference_costs'][$line])) {
                $id      = (int) $item['item_id'];
                $claimed = $submitted['reference_costs'][$line];
                if ($claimed !== $invoiceLine['historical_yer_unit_cost']
                    || (isset($catalogueCosts[$id]) && $catalogueCosts[$id] !== $claimed)) {
                    throw new DomainException('preview_stale');
                }
                $catalogueCosts[$id] = $claimed;
            }
            $item['price'] = $invoiceLine['historical_yer_unit_cost'];
            if (isset($item['unit_snapshot'])) {
                $item['pack_price'] = null;
            }
            $item['total']         = $invoiceLine['historical_yer_total'];
            $item['discount']      = '0';
            $item['discount_type'] = FIXED;
            $total                 = bcadd($total, $invoiceLine['original_line_total'], 4);
        }
        unset($item);
        if ($invoiceLines === [] || count($invoiceLines) !== count($submitted['fields']) || (!$partial && bccomp($total, '0', 4) <= 0)) {
            throw new DomainException('invalid');
        }
        $data['reference'] = $submitted['reference'];
        $data['total'] = PurchaseFx::toYer($total, $submitted['currency'], $quote['yer_per_unit']);
        // Purchase recording is not a cash disbursement or a supplier payment.
        $data['payment_type'] = '';
        unset($data['amount_tendered'], $data['amount_change']);

        return $submitted + ['quote' => $quote, 'lines' => $invoiceLines, 'total' => $total, 'catalogue_costs' => $catalogueCosts];
    }

    private function canManagePurchaseInvoice(): bool
    {
        $actor = (int) $this->session->get('person_id');

        return $this->employee->isAdmin($actor) || $this->employee->has_grant(PurchaseFxRate::PERMISSION, $actor);
    }

    private function requestedCompletionKey(): ?string
    {
        $key = $this->request->getPost('receiving_request_key');

        return is_string($key) && preg_match('/^[a-f0-9]{32}$/D', $key) === 1 ? $key : null;
    }

    private function replayReceiving(string $key, int $employeeId, ?string $effectiveDate = null, ?string $reason = null, ?array $submittedInvoice = null): ?string
    {
        // Do not overwrite a newer draft while rendering an older receipt.
        if ($this->receiving_lib->get_cart() !== []
            && $this->session->get('receiving_request_key') !== $key) {
            return null;
        }

        $receivingId = $this->receiving->findCompletion($key, $employeeId);
        if ($receivingId === null) {
            return null;
        }
        $header = $this->receiving->get_info($receivingId)->getRowArray();
        if ($header === null || $header['effective_date'] !== $effectiveDate || $header['control_reason'] !== $reason) {
            return null;
        }
        foreach ($this->receiving->get_receiving_items($receivingId)->getResultArray() as $item) {
            if (!$this->stock_location->is_allowed_location((int) $item['item_location'], 'receivings')) {
                return null;
            }
        }

        $invoice = model(PurchaseCurrencyInvoice::class)->forReceiving($receivingId);
        if ((($invoice === null) !== ($submittedInvoice === null))
            || ($invoice !== null && !hash_equals($invoice['request_hash'], $submittedInvoice['request_hash']))) {
            throw new DomainException('reference_conflict');
        }

        return $this->renderReceivingReceipt($receivingId);
    }

    private function completeReceiving(string $key, bool $updateAverage = true, ?string $effectiveDate = null, ?string $reason = null, ?array $submittedInvoice = null): string
    {
        $employeeId = (int) $this->employee->get_logged_in_employee_info()->person_id;
        $replay = $this->replayReceiving($key, $employeeId, $effectiveDate, $reason, $submittedInvoice);
        if ($replay !== null) {
            return $replay;
        }
        if ($this->session->get('receiving_request_key') !== $key) {
            return $this->_reload(['error' => lang('Receivings.transaction_failed')]);
        }

        $data = [];

        $data['cart'] = $this->receiving_lib->get_cart();
        $data['total'] = $this->receiving_lib->get_total();
        $data['transaction_time'] = to_datetime(time());
        $data['mode'] = $this->receiving_lib->get_mode();
        $data['comment'] = $this->receiving_lib->get_comment();
        $data['effective_date'] = $effectiveDate;
        $data['control_reason'] = $reason;
        $data['reference'] = $this->receiving_lib->get_reference();
        $data['payment_type'] = $this->request->getPost('payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $data['show_stock_locations'] = $this->stock_location->showLocations('receivings');
        $data['stock_location'] = $this->receiving_lib->get_stock_source();
        if ($submittedInvoice === null && $this->request->getPost('amount_tendered') != null) {
            $data['amount_tendered'] = parse_decimals($this->request->getPost('amount_tendered'));
            $data['amount_change'] = to_currency($data['amount_tendered'] - $data['total']);
        }

        $employee_info = $this->employee->getInfo($employeeId);
        $data['employee'] = $employee_info->first_name . ' ' . $employee_info->last_name;

        $supplier_id = $this->receiving_lib->get_supplier();
        if ($supplier_id != -1) {
            $supplier_info = $this->supplier->getInfo($supplier_id);
            $data['supplier'] = $supplier_info->company_name;
            $data['first_name'] = $supplier_info->first_name;
            $data['last_name'] = $supplier_info->last_name;
            $data['supplier_email'] = $supplier_info->email;
            $data['supplier_address'] = $supplier_info->address_1;
            if (!empty($supplier_info->zip) or !empty($supplier_info->city)) {
                $data['supplier_location'] = $supplier_info->zip . ' ' . $supplier_info->city;
            } else {
                $data['supplier_location'] = '';
            }
        }

        foreach ($data['cart'] as $item) {
            if (!$this->stock_location->is_allowed_location((int) $item['item_location'], 'receivings')) {
                return $this->_reload(['error' => lang('Receivings.transaction_failed')]);
            }
        }

        $purchaseInvoice = null;
        if ($submittedInvoice !== null) {
            if ($data['mode'] !== 'receive' || $supplier_id <= 0
                || (int) ($supplier_info->person_id ?? 0) !== $supplier_id || (int) ($supplier_info->deleted ?? 1) !== 0) {
                throw new DomainException('invalid');
            }
            if ($effectiveDate !== null && $submittedInvoice['reference_costs'] !== []) {
                throw new DomainException('invalid');
            }
            $purchaseInvoice = $this->buildPurchaseInvoice($submittedInvoice, $data);
            $fingerprint = $this->request->getPost('purchase_preview_fingerprint');
            // Existing non-UI integrations can still post without requesting a preview.
            if ($submittedInvoice['currency'] !== 'YER' && ($submittedInvoice['inline'] || $fingerprint !== null)
                && (!is_string($fingerprint) || !hash_equals(
                    $this->purchasePreviewFingerprint($key, $supplier_id, $purchaseInvoice, $this->purchaseComparison($purchaseInvoice)),
                    $fingerprint
                ))) {
                throw new DomainException('preview_stale');
            }
        }

        $receivingId = $this->receiving->save_value($data['cart'], $supplier_id, $employeeId, $data['comment'], $data['reference'], $data['payment_type'], requestKey: $key, updateAverage: $updateAverage, stockMode: $data['mode'], effectiveDate: $effectiveDate, reason: $reason, purchaseInvoice: $purchaseInvoice);
        if ($receivingId === NEW_ENTRY) {
            return $this->replayReceiving($key, $employeeId, $effectiveDate, $reason, $submittedInvoice)
                ?? $this->_reload(['error' => lang('Receivings.transaction_failed')]);
        }

        $data['receiving_id'] = 'RECV ' . $receivingId;
        $data += $this->purchaseReceiptData($receivingId);
        $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['receiving_id']);
        $pluginData = decodePluginData($this->request->getPost('plugin_data'));
        triggerPluginEvent('receiving_completed', $receivingId, $data['mode'], $pluginData);
        $data['print_after_sale'] = $this->receiving_lib->is_print_after_sale();

        $view = $this->receiptView($data);
        $this->receiving_lib->clear_all();

        return $view;
    }

    /**
     * Complete a receiving requisition. Used in app/Views/receivings/receiving.php.
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postRequisitionComplete(): string
    {
        $key = $this->requestedCompletionKey();
        if ($key === null) {
            return $this->_reload(['error' => lang('Receivings.transaction_failed')]);
        }
        try {
            $replay = $this->replayReceiving($key, (int) $this->employee->get_logged_in_employee_info()->person_id);
        } catch (DomainException) {
            return $this->_reload(['error' => lang('Receivings.transaction_failed')]);
        }
        if ($replay !== null) {
            return $replay;
        }

        if ($this->receiving_lib->get_mode() !== 'requisition'
            || $this->session->get('receiving_request_key') !== $key) {
            return $this->_reload(['error' => lang('Receivings.transaction_failed')]);
        }
        $source = $this->receiving_lib->get_stock_source();
        $destination = $this->receiving_lib->get_stock_destination();
        if ($source !== null && $destination !== null && $source !== (int) $destination
            && $this->stock_location->is_allowed_location($source, 'receivings')
            && $this->stock_location->is_allowed_location((int) $destination, 'receivings')) {
            $originalCart = $this->receiving_lib->get_cart();
            $legs = [];
            foreach ($originalCart as $item) {
                foreach ([(int) $destination => 1, $source => -1] as $locationId => $sign) {
                    $lineId = count($legs) + 1;
                    $leg = $item;
                    $leg['line'] = $lineId;
                    $leg['item_location'] = $locationId;
                    $leg['stock_name'] = $this->stock_location->getLocationName($locationId);
                    $leg['quantity'] = $sign * (float) $item['quantity'];
                    $leg['total'] = $this->receiving_lib->get_item_total(
                        $leg['quantity'], (float) $leg['price'], (float) $leg['discount'],
                        (int) $leg['discount_type'], (float) $leg['receiving_quantity']
                    );
                    $legs[$lineId] = $leg;
                }
            }
            $this->receiving_lib->set_cart($legs);

            $view = $this->completeReceiving($key, updateAverage: false);
            if ($this->session->get('receiving_request_key') === $key) {
                // Failed requisition; retain the original draft, not the expanded two legs.
                $this->receiving_lib->set_cart($originalCart);

                return $this->_reload(['error' => lang('Receivings.transaction_failed')]);
            }

            return $view;
        } else {
            $data['error'] = lang('Receivings.error_requisition');

            return $this->_reload($data);
        }
    }

    /**
     * Gets the receipt for a receiving. Used in app/Views/receivings/form.php
     *
     * @return string
     * @noinspection PhpUnused
     */
    public function getReceipt($receiving_id): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_receivings', $personId)) {
            return redirect()->to('no_access/receivings/reports_receivings');
        }

        foreach ($this->receiving->get_receiving_items((int) $receiving_id)->getResultArray() as $line) {
            if (!$this->stock_location->is_allowed_location((int) $line['item_location'], 'receivings')) {
                return $this->response->setStatusCode(403);
            }
        }
        $registerSession = $this->session->get();
        try {
            return $this->renderReceivingReceipt((int) $receiving_id);
        } finally {
            $this->session->remove(array_keys(array_diff_key($this->session->get(), $registerSession)));
            $this->session->set($registerSession);
        }
    }

    private function renderReceivingReceipt(int $receiving_id): string
    {
        $receiving_info = $this->receiving->get_info($receiving_id)->getRowArray();
        if ($receiving_info === null) {
            return $this->_reload(['error' => lang('Receivings.transaction_failed')]);
        }
        $this->receiving_lib->copy_entire_receiving($receiving_id);
        $data['cart'] = $this->receiving_lib->get_cart();
        $data['total'] = $this->receiving_lib->get_total();
        $data['mode'] = 'receive';
        $data['transaction_time'] = to_datetime(strtotime($receiving_info['receiving_time']));
        $data['show_stock_locations'] = $this->stock_location->showLocations('receivings');
        $data['payment_type'] = $receiving_info['payment_type'];
        $data['reference'] = $receiving_info['reference'];
        $data['receiving_id'] = 'RECV ' . $receiving_id;
        $data['effective_date'] = $receiving_info['effective_date'] ?? null;
        $data['control_reason'] = $receiving_info['control_reason'] ?? null;
        $data['reverses_receiving_id'] = $receiving_info['reverses_receiving_id'] ?? null;
        $data += $this->purchaseReceiptData((int) ($data['reverses_receiving_id'] ?? $receiving_id));
        if ($data['purchaseInvoice'] !== null && $data['reverses_receiving_id'] === null) {
            $data['total'] = $data['purchaseInvoice']['historical_yer_total'];
        }
        $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['receiving_id']);
        $employee_info = $this->employee->getInfo($receiving_info['employee_id']);
        $data['employee'] = $employee_info->first_name . ' ' . $employee_info->last_name;

        $supplier_id = $this->receiving_lib->get_supplier();
        if ($supplier_id != -1) {
            $supplier_info = $this->supplier->getInfo($supplier_id);
            $data['supplier'] = $supplier_info->company_name;
            $data['first_name'] = $supplier_info->first_name;
            $data['last_name'] = $supplier_info->last_name;
            $data['supplier_email'] = $supplier_info->email;
            $data['supplier_address'] = $supplier_info->address_1;
            if (!empty($supplier_info->zip) or !empty($supplier_info->city)) {
                $data['supplier_location'] = $supplier_info->zip . ' ' . $supplier_info->city;
            } else {
                $data['supplier_location'] = '';
            }
        }

        $data['print_after_sale'] = false;

        $view = $this->receiptView($data);

        $this->receiving_lib->clear_all();

        return $view;
    }

    private function receiptView(array $data): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $data['nativeReceipt'] = null;
        try {
            if (!empty($data['purchaseInvoice'])) {
                $lines = model(PurchaseCurrencyInvoice::class)->printLines((int) $data['purchaseInvoice']['invoice_id']);
                foreach ($lines as $line) {
                    if (!$this->stock_location->is_allowed_location((int) $line['location_id'], 'receivings')) {
                        throw new DomainException('forbidden');
                    }
                }
                $data['purchaseInvoicePrintLines'] = $lines;
            }
            $data['nativeReceipt'] = PurchasePrint::receiving($data, $this->config);
        } catch (Throwable $e) {
            log_message('error', 'Receiving PDF preparation failed: {reason}', ['reason' => $e->getMessage()]);
        }
        return view('receivings/receipt', $data);
    }

    private function purchaseReceiptData(int $id): array
    {
        $model = model(PurchaseCurrencyInvoice::class);
        $invoice = $model->forReceiving($id);

        return [
            'purchaseInvoice' => $invoice,
            'purchaseInvoiceLines' => $invoice === null ? [] : $model->lines((int) $invoice['invoice_id']),
            'canReviewRetail' => $this->employee->isAdmin((int) $this->session->get('person_id'))
                && $invoice !== null && $invoice['status'] === 'posted' && $invoice['currency_code'] !== 'YER',
        ];
    }

    private function _reload(array $data = []): string
    {
        $data['cart'] = $this->receiving_lib->get_cart();
        $key = $this->session->get('receiving_request_key');
        if ($data['cart'] !== [] && !is_string($key)) {
            $key = bin2hex(random_bytes(16));
            $this->session->set('receiving_request_key', $key);
        }
        $data['receiving_request_key'] = $key ?? '';
        if (!empty($data['error']) && $key !== null && $this->requestedCompletionKey() === $key) {
            $data['receivingDraft'] = $this->request->getPost([
                'purchase_currency', 'purchase_invoice_reference', 'purchase_invoice_date',
                'purchase_unit_price', 'purchase_discount', 'purchase_discount_type', 'purchase_charges', 'purchase_reference_cost',
                'payment_type', 'amount_tendered', 'comment', 'recv_reference',
            ]);
        }
        $data['can_control_inventory']  = $this->employee->isAdmin((int) $this->session->get('person_id'));
        $data['can_manage_purchase_fx'] = $this->canManagePurchaseInvoice();
        $data['modes']                  = ['receive' => lang('Receivings.receiving'), 'return' => lang('Receivings.return')];
        $data['mode']                   = $this->receiving_lib->get_mode();
        $data['stock_locations']        = $this->stock_location->get_allowed_locations('receivings');
        $data['show_stock_locations']   = count($data['stock_locations']) > 1;
        if ($data['show_stock_locations']) {
            $data['modes']['requisition'] = lang('Receivings.requisition');
            $data['stock_source']         = $this->receiving_lib->get_stock_source();
            $data['stock_destination']    = $this->receiving_lib->get_stock_destination();
        }

        $data['total']                = $this->receiving_lib->get_total();
        $data['items_module_allowed'] = $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);
        $data['comment']              = $this->receiving_lib->get_comment();
        $data['reference']            = $this->receiving_lib->get_reference();
        $data['payment_options']      = $this->receiving->get_payment_options();

        $supplier_id         = $this->receiving_lib->get_supplier();
        $data['supplier_id'] = $supplier_id;
        if ($data['mode'] === 'receive' && $data['can_manage_purchase_fx'] && $data['cart'] !== []) {
            $data['purchasePriceDefaults'] = model(PurchaseCurrencyInvoice::class)->lastUnitPrices(
                (int) $supplier_id,
                array_unique(array_map('intval', array_column($data['cart'], 'item_id'))),
            );
            $measuredIds                     = array_unique(array_map('intval', array_column(array_filter($data['cart'], static fn ($row) => isset($row['unit_snapshot'])), 'item_id')));
            $data['purchaseMeasureDefaults'] = model(PurchaseCurrencyInvoice::class)->lastUnitPrices((int) $supplier_id, $measuredIds, true);
        }

        if ($supplier_id != -1) {
            $supplier_info            = $this->supplier->getInfo($supplier_id);
            $data['supplier']         = $supplier_info->company_name;
            $data['first_name']       = $supplier_info->first_name;
            $data['last_name']        = $supplier_info->last_name;
            $data['supplier_email']   = $supplier_info->email;
            $data['supplier_address'] = $supplier_info->address_1;
            if (!empty($supplier_info->zip) || !empty($supplier_info->city)) {
                $data['supplier_location'] = $supplier_info->zip . ' ' . $supplier_info->city;
            } else {
                $data['supplier_location'] = '';
            }
        }

        $data['print_after_sale'] = $this->receiving_lib->is_print_after_sale();

        return view("receivings/receiving", $data);
    }

    /**
     * @throws ReflectionException
     */
    public function postSave(int $receiving_id = -1): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_receivings', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Receivings.not_authorized')]);
        }

        $existing = $this->receiving->get_info($receiving_id)->getRowArray();
        if ($existing === null || $this->receiving->isControlledReceiving($receiving_id)) {
            return $this->controlResponse(409);
        }
        foreach ($this->receiving->get_receiving_items($receiving_id)->getResultArray() as $line) {
            if (!$this->stock_location->is_allowed_location((int) $line['item_location'], 'receivings')) {
                return $this->response->setStatusCode(403);
            }
        }
        $newDate = $this->request->getPost('date');
        $date = is_string($newDate) ? date_create_from_format($this->config['dateformat'] . ' ' . $this->config['timeformat'], $newDate) : false;
        if ($date === false || $date->format('Y-m-d H:i:s') !== $existing['receiving_time']) {
            return $this->controlResponse(409);
        }
        $receiving_data = [
            'supplier_id' => $this->request->getPost('supplier_id') ? $this->request->getPost('supplier_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'comment' => $this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'reference' => $this->request->getPost('reference') != '' ? $this->request->getPost('reference', FILTER_SANITIZE_FULL_SPECIAL_CHARS) : null,
        ];
        if ($this->receiving->update($receiving_id, $receiving_data)) {
            return $this->response->setJSON([
                'success' => true,
                'message' => lang('Receivings.successfully_updated'),
                'id'      => $receiving_id
            ]);
        } else {
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('Receivings.unsuccessfully_updated'),
                'id'      => $receiving_id
            ]);
        }
    }

    /**
     * Cancel an in-process receiving. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postCancelReceiving(): string
    {
        $this->receiving_lib->clear_all();

        return $this->_reload();
    }
}
