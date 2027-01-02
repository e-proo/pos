<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\FxRetailMath;
use App\Libraries\GridDocument;
use App\Libraries\Item_lib;
use App\Libraries\ItemImportProfile;
use App\Libraries\ItemImportReview;
use App\Libraries\ItemUnitMath;
use App\Libraries\OnlineBackupMediaLock;
use App\Libraries\SafeCsvUpload;
use App\Libraries\SafeMedia;
use App\Models\Attribute;
use App\Models\FxRetail;
use App\Models\Inventory;
use App\Models\Inventory_control;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\ItemUnitProfile;
use App\Models\Negative_stock;
use App\Models\PurchaseFxRate;
use App\Models\Stock_location;
use App\Models\Supplier;
use App\Models\Tax_category;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Images\Handlers\BaseHandler;
use CodeIgniter\Validation\FormatRules;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use ReflectionException;
use RuntimeException;
use Throwable;

require_once 'Secure_Controller.php';

class Items extends Secure_Controller
{
    use InventoryDeficitEndpoints;

    private BaseConnection $db;
    private BaseHandler $image;
    private Barcode_lib $barcode_lib;
    private Item_lib $item_lib;
    private Attribute $attribute;
    private Inventory $inventory;
    private Item $item;
    private Item_kit $item_kit;
    private Item_quantity $item_quantity;
    private Item_taxes $item_taxes;
    private Stock_location $stock_location;
    private Supplier $supplier;
    private Tax_category $tax_category;
    private array $config;

    public function __construct()
    {
        parent::__construct('items');

        $this->db = Database::connect();

        $this->session = Services::session();

        $this->image = Services::image();

        $this->barcode_lib = new Barcode_lib();
        $this->item_lib = new Item_lib();

        $this->attribute = model(Attribute::class);
        $this->inventory = model(Inventory::class);
        $this->item = model(Item::class);
        $this->item_kit = model(Item_kit::class);
        $this->item_quantity = model(Item_quantity::class);
        $this->item_taxes = model(Item_taxes::class);
        $this->stock_location = model(Stock_location::class);
        $this->supplier = model(Supplier::class);
        $this->tax_category = model(Tax_category::class);
        $this->config = config(OSPOS::class)->settings;
    }

    public function getIndex(): string
    {
        $this->session->set('allow_temp_items', 0);

        $data['table_headers'] = getItemsManageTableHeaders();

        // Restore stock_location from URL or session
        $stockLocation = $this->request->getGet('stock_location', FILTER_SANITIZE_NUMBER_INT);
        $data['stock_location'] = $stockLocation
            ? $stockLocation
            : $this->item_lib->get_item_location();
        $data['stock_locations'] = $this->stock_location->get_allowed_locations();

        // Filters that will be loaded in the multiselect dropdown
        $data['filters'] = [
            'empty_upc'      => lang('Items.empty_upc_items'),
            'low_inventory'  => lang('Items.low_inventory_items'),
            'is_serialized'  => lang('Items.serialized_items'),
            'no_description' => lang('Items.no_description_items'),
            'search_custom'  => lang('Items.search_attributes'),
            'is_deleted'     => lang('Items.is_deleted'),
            'temporary'      => lang('Items.temp')
        ];

        // Restore filters from URL
        $data = array_merge($data, restoreTableFilters($this->request));

        return view('items/manage', $data);
    }

    public function getNegativeStock(): ResponseInterface
    {
        $allowed = $this->stock_location->get_allowed_locations('items');
        $location = $this->request->getGet('location');
        if ($location !== null && $location !== '') {
            $location = filter_var($location, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($location === false || !array_key_exists($location, $allowed)) {
                return $this->response->setStatusCode(403);
            }
        } else {
            $location = null;
        }

        $page   = $this->negativeStockPage();
        $native = GridDocument::requested();
        $rows   = model(Negative_stock::class)->page(
            $location === null ? array_keys($allowed) : [$location],
            $native ? 0 : ($page - 1) * 50,
            $native ? GridDocument::LIMIT + 1 : 51,
        );
        if ($native) {
            if (count($rows) > GridDocument::LIMIT) {
                return GridDocument::tooMany($this->response);
            }
            $movements = [];

            foreach (array_chunk($rows, 200) as $chunk) {
                $movements = array_replace_recursive($movements, $this->inventory->lastMovementsByStockRows($chunk));
            }
            $payload = array_map(static function (array $r) use ($movements): array {
                $m = $movements[$r['item_id']][$r['location_id']] ?? [];

                return [$r['name'], $r['item_number'], $r['location_name'], $r['quantity'], $r['pack_name'] ?: lang('Items.default_pack_name'), $m['last_in'] ?? '—', $m['last_out'] ?? '—'];
            }, $rows);

            return GridDocument::respond(
                $this->response,
                lang('NegativeStock.title'),
                array_map('lang', ['Items.name', 'Items.item_number', 'Items.stock_location', 'Items.current_quantity', 'NegativeStock.unit', 'NegativeStock.last_in', 'NegativeStock.last_out']),
                $payload,
                [3],
                $location === null ? lang('NegativeStock.all_locations') : (string) $allowed[$location],
            );
        }
        $hasNext       = count($rows) > 50;
        $rows          = array_slice($rows, 0, 50);
        $lastMovements = $this->inventory->lastMovementsByStockRows($rows);

        return $this->response->setHeader('Cache-Control', 'no-store')->setBody(view('items/negative_stock', [
            'locations'     => $allowed,
            'location'      => $location,
            'page'          => $page,
            'hasNext'       => $hasNext,
            'rows'          => $rows,
            'lastMovements' => $lastMovements,
        ]));
    }

    public function getNegativeStockHistory(int $itemId, int $locationId): ResponseInterface
    {
        if (!$this->stock_location->is_allowed_location($locationId, 'items')) {
            return $this->response->setStatusCode(403);
        }
        $item = $this->item->getInfo($itemId);
        if (!(int) ($item->item_id ?? 0) || (int) $item->stock_type !== HAS_STOCK) {
            return $this->response->setStatusCode(404);
        }
        $page = $this->negativeStockPage();
        $native=GridDocument::requested();
        $rows = $this->inventory->stockHistoryPage($itemId,$locationId,$native?0:($page-1)*50,$native?GridDocument::LIMIT+1:51);
        if($native)return GridDocument::respond($this->response,lang('NegativeStock.history'),
            array_map('lang',['Items.inventory_date','Items.inventory_in_out_quantity','Items.inventory_remarks']),
            array_map(static fn($row)=>[$row['trans_date'],$row['trans_inventory'],$row['trans_comment']],$rows),[1],
            $item->name.' · '.($this->stock_location->get_allowed_locations('items')[$locationId]??''));

        return $this->response->setHeader('Cache-Control', 'no-store')->setBody(view('items/negative_stock_history', [
            'item' => $item,
            'locationId' => $locationId,
            'locationName' => $this->stock_location->get_allowed_locations('items')[$locationId] ?? '',
            'page' => $page,
            'rows' => array_slice($rows, 0, 50),
            'hasNext' => count($rows) > 50,
        ]));
    }

    private function negativeStockPage(): int
    {
        return filter_var($this->request->getGet('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 1000000],
        ]) ?: 1;
    }

    /**
     * Returns Items table data rows. This will be called with AJAX.
     * @noinspection PhpUnused
     **/
    public function getSearch(): ResponseInterface
    {
        $rawSearch = $this->request->getGet('search') ?? '';
        if (!is_string($rawSearch) || strlen($rawSearch) > 2048) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false]);
        }
        $search = $this->request->getGet('search', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? '';
        $limit = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $order = $this->sanitizeSortOrder($this->request->getGet('order'));

        $stockLocation = $this->resolveSearchStockLocation($this->request->getGet('stock_location'));

        if ($stockLocation === null) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Items.not_authorized')]);
        }

        $this->item_lib->set_item_location($stockLocation);

        $definitionNamesWithTypes = $this->attribute->getDefinitionsByFlags(Attribute::SHOW_IN_ITEMS, true);
        $definitionIds = array_keys($definitionNamesWithTypes);

        $sort = $this->sanitizeSortColumn(itemSortColumns($definitionIds), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'items.item_id');

        $filters = $this->buildSearchFilters($definitionIds);

        $items = $this->item->search($search, $filters, $limit, $offset, $sort, $order);
        $itemResults = $items->getResult();
        $totalRows = $this->item->get_found_rows($search, $filters);

        return $this->response->setJSON(['total' => $totalRows, 'rows' => $this->buildSearchRows($itemResults, $definitionNamesWithTypes)]);
    }

    private function resolveSearchStockLocation(mixed $requestedLocation): ?string
    {
        if ($requestedLocation === null || $requestedLocation === '') {
            $defaultLocationId = $this->stock_location->getDefaultLocationId();

            return $defaultLocationId === null ? null : (string) (int) $defaultLocationId;
        }

        if (!is_scalar($requestedLocation) || !$this->stock_location->is_allowed_location((int) $requestedLocation, 'items')) {
            return null;
        }

        return (string) (int) $requestedLocation;
    }

    private function buildSearchFilters(array $definitionIds): array
    {
        $filters = [
            'start_date'        => $this->request->getGet('start_date'),
            'end_date'          => $this->request->getGet('end_date'),
            'stock_location_id' => $this->item_lib->get_item_location(),
            'empty_upc'         => false,
            'low_inventory'     => false,
            'is_serialized'     => false,
            'no_description'    => false,
            'search_custom'     => false,
            'is_deleted'        => false,
            'temporary'         => false,
            'definition_ids'    => $definitionIds,
        ];

        $allowedFilters = [
            'empty_upc',
            'low_inventory',
            'is_serialized',
            'no_description',
            'search_custom',
            'is_deleted',
            'temporary',
        ];

        $requestFilters = $this->request->getGet('filters', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? [];
        if (is_array($requestFilters)) {
            foreach ($requestFilters as $key => $value) {
                $filterName = is_numeric($key) ? (is_string($value) ? $value : '') : (string) $key;
                if (in_array($filterName, $allowedFilters, true)) {
                    $filters[$filterName] = true;
                }
            }
        }

        // search_custom also surfaces attributes that are searchable but hidden from the table
        if (!empty($filters['search_custom'])) {
            $searchableDefinitions = $this->attribute->getDefinitionsByFlags(Attribute::SHOW_IN_ITEMS | Attribute::SHOW_IN_SEARCH);
            $filters['definition_ids'] = array_keys($searchableDefinitions);
        }

        return $filters;
    }

    private function buildSearchRows(array $itemResults, array $definitionNamesWithTypes): array
    {
        $taxPercentsByItemId = $this->buildTaxPercentsByItem($itemResults);
        $dataRows            = [];
        $profiles            = model(ItemUnitProfile::class)->forItems(array_map(static fn ($item) => (int) $item->item_id, $itemResults));

        foreach ($itemResults as $item) {
            $row = getItemDataRow($item, $definitionNamesWithTypes, $taxPercentsByItemId);
            if ($item->quantity !== null) {
                $row['quantity'] = esc(ItemUnitProfile::displayQuantity(
                    (string) $item->quantity,
                    $profiles[(int) $item->item_id] ?? null,
                    (string) $item->receiving_quantity,
                ));
            }
            $dataRows[] = $row;

            if ($item->pic_filename !== null) {
                $this->update_pic_filename($item);
            }
        }

        return $dataRows;
    }

    /**
     * @return array item_id => formatted tax percents string
     */
    private function buildTaxPercentsByItem(array $items): array
    {
        $config = config(OSPOS::class)->settings;
        $taxPercentsByItemId = [];

        if ($config['use_destination_based_tax']) {
            $taxCategoryIds = array_unique(array_filter(array_map(fn ($item) => $item->tax_category_id, $items)));

            if (empty($taxCategoryIds)) {
                return [];
            }

            $taxCategoryNames = [];

            foreach ($this->tax_category->get_multiple_info($taxCategoryIds)->getResult() as $taxCategoryInfo) {
                $taxCategoryNames[$taxCategoryInfo->tax_category_id] = $taxCategoryInfo->tax_category;
            }

            foreach ($items as $item) {
                if ($item->tax_category_id !== null && isset($taxCategoryNames[$item->tax_category_id])) {
                    $taxPercentsByItemId[$item->item_id] = $taxCategoryNames[$item->tax_category_id];
                }
            }
        } else {
            $itemIds = array_map(fn ($item) => $item->item_id, $items);
            $itemTaxesByItemId = $this->item_taxes->getInfoMultiple($itemIds);

            foreach ($itemIds as $itemId) {
                $taxPercents = '';
                foreach ($itemTaxesByItemId[$itemId] ?? [] as $taxInfo) {
                    $taxPercents .= to_tax_decimals($taxInfo['percent']) . '%, ';
                }

                // Remove ', ' from last item
                $taxPercents = substr($taxPercents, 0, -2);
                $taxPercentsByItemId[$itemId] = !$taxPercents ? '-' : $taxPercents;
            }
        }

        return $taxPercentsByItemId;
    }

    public function getPicImage(string $picFilename): ResponseInterface
    {
        $name = rawurldecode($picFilename);
        if (!SafeMedia::validReference($name)) {
            return $this->response->setStatusCode(400);
        }
        $image = SafeMedia::readRaster(FCPATH . 'uploads/item_pics', $name);

        return $image === null ? $this->response->setStatusCode(404)
            : $this->response->setContentType($image['mime'])->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cache-Control', 'private, no-store')->setBody($image['bytes']);
    }

    /**
     * AJAX function. Processes thumbnail of image. Called via tabular_helper
     * @noinspection PhpUnused
     */
    public function getPicThumb(string $picFilename): ResponseInterface
    {
        $name = rawurldecode($picFilename);
        if (!SafeMedia::validReference($name)) {
            return $this->response->setStatusCode(400);
        }
        $path = SafeMedia::resolve(FCPATH . 'uploads/item_pics', $name);
        $thumbnail = $path === null ? null : SafeMedia::thumbnail($path);
        return $thumbnail === null ? $this->response->setStatusCode(404)
            : $this->response->setContentType('image/png')->setHeader('X-Content-Type-Options', 'nosniff')->setHeader('Cache-Control', 'private, max-age=3600')->setBody($thumbnail);
    }

    /**
     * Gives search suggestions based on what is being searched for
     * @noinspection PhpUnused
     */
    public function suggest_search(): ResponseInterface
    {
        $options = [
            'search_custom' => $this->request->getPost('search_custom'),
            'is_deleted'    => $this->request->getPost('is_deleted') !== null
        ];

        $search = $this->request->getPost('term');
        $suggestions = $this->item->get_search_suggestions($search, $options);

        return $this->response->setJSON($suggestions);
    }

    /**
     * AJAX Function used to get search suggestions from the model and return them in JSON format
     * @noinspection PhpUnused
     */
    public function getSuggest(): ResponseInterface
    {
        $search = $this->request->getGet('term');
        $suggestions = $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true);

        return $this->response->setJSON($suggestions);
    }

    /**
     * @noinspection PhpUnused
     */
    public function getSuggestLowSell(): ResponseInterface
    {
        $suggestions = $this->item->get_low_sell_suggestions($this->request->getPostGet('name'));

        return $this->response->setJSON($suggestions);
    }

    /**
     * @noinspection PhpUnused
     */
    public function getSuggestKits(): ResponseInterface
    {
        $suggestions = $this->item->get_kit_search_suggestions($this->request->getGet('term'), ['search_custom' => false, 'is_deleted' => false], true);

        return $this->response->setJSON($suggestions);
    }

    /**
     * Gives search suggestions based on what is being searched for. Called from the view.
     * @noinspection PhpUnused
     */
    public function getSuggestCategory(): ResponseInterface
    {
        $term = $this->request->getGet('term');
        if (!is_string($term) && $term !== null) {
            return $this->response->setStatusCode(400)->setJSON([]);
        }

        $search      = $term ?? '';
        $suggestions = [];
        if ((bool) ($this->config['category_dropdown'] ?? false)) {
            foreach ($this->attribute->getDefinitionValues(CATEGORY_DEFINITION_ID) as $category) {
                if (is_string($category) && $category !== '' && ($search === '' || mb_stripos($category, $search, 0, 'UTF-8') !== false)) {
                    $suggestions[mb_strtolower($category, 'UTF-8')] = ['label' => $category];
                }
            }
        }

        foreach ($this->item->get_category_suggestions($search) as $suggestion) {
            $key = mb_strtolower($suggestion['label'], 'UTF-8');
            $suggestions[$key] ??= $suggestion;
        }

        $suggestions = array_values($suggestions);
        usort($suggestions, static fn (array $first, array $second): int => strnatcasecmp($first['label'], $second['label']));

        return $this->response->setJSON($suggestions);
    }

    /**
     * Gives search suggestions based on what is being searched for.
     * @noinspection PhpUnused
     */
    public function getSuggestLocation(): ResponseInterface
    {
        $suggestions = $this->item->get_location_suggestions($this->request->getGet('term'));

        return $this->response->setJSON($suggestions);
    }

    public function getRow(string $itemIds): ResponseInterface
    {
        $locationId  = $this->item_lib->get_item_location();
        $itemInfos   = $this->item->getMultipleInfo(explode(':', $itemIds), $locationId === null ? null : (int) $locationId);
        $itemResults = $itemInfos->getResult();

        $definitionNames     = $this->attribute->getDefinitionsByFlags(Attribute::SHOW_IN_ITEMS, true);
        $taxPercentsByItemId = $this->buildTaxPercentsByItem($itemResults);

        $result   = [];
        $profiles = model(ItemUnitProfile::class)->forItems(array_map(static fn ($item) => (int) $item->item_id, $itemResults));

        foreach ($itemResults as $itemInfo) {
            $row = getItemDataRow($itemInfo, $definitionNames, $taxPercentsByItemId);
            if ($itemInfo->quantity !== null) {
                $row['quantity'] = esc(ItemUnitProfile::displayQuantity(
                    (string) $itemInfo->quantity,
                    $profiles[(int) $itemInfo->item_id] ?? null,
                    (string) $itemInfo->receiving_quantity,
                ));
            }
            $result[$itemInfo->item_id] = $row;
        }

        return $this->response->setJSON($result);
    }

    private function itemCardFxAvailable(): bool
    {
        return $this->db->tableExists('fx_retail_sources')
            && $this->db->tableExists('fx_retail_attention')
            && $this->db->tableExists('purchase_fx_rates');
    }

    private function itemCardFxView(object $item): ?array
    {
        if (!$this->employee->isAdmin((int) $this->session->get('person_id')) || !$this->itemCardFxAvailable()
            || (int) $item->item_type !== ITEM || (int) $item->stock_type !== HAS_STOCK || !empty($item->deleted)) {
            return null;
        }
        $source = $item->item_id === NEW_ENTRY ? null : model(FxRetail::class)->itemCardSource((int) $item->item_id);
        $now = new DateTimeImmutable();
        $rates = [];
        foreach (['SAR', 'USD'] as $currency) {
            try {
                $rates[$currency] = model(PurchaseFxRate::class)->snapshot($currency, $now, $now)['yer_per_unit'];
            } catch (DomainException) {
                // A cost source may still be prepared; the review queue waits for a valid rate.
            }
        }

        return ['source' => $source, 'rates' => $rates];
    }

    private function itemCardFxInput(): ?array
    {
        $cost = $this->request->getPost('fx_card_cost');
        if ($cost === null || (is_string($cost) && trim($cost) === '')) {
            return null;
        }
        if (!$this->employee->isAdmin((int) $this->session->get('person_id'))) {
            throw new DomainException('item_source_forbidden');
        }
        $currency = $this->request->getPost('fx_card_currency');
        $revision = filter_var($this->request->getPost('fx_card_revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (!is_string($cost) || strlen($cost) > 40 || !in_array($currency, ['SAR', 'USD'], true)
            || $revision === false || !$this->itemCardFxAvailable()) {
            throw new InvalidArgumentException('invalid');
        }
        $amount = FxRetailMath::decimal($cost);
        if (bccomp($amount, '0', 8) <= 0) {
            throw new InvalidArgumentException('invalid');
        }

        return [$currency, $amount, $revision];
    }

    public function getView(int $item_id = NEW_ENTRY): string
    {
        $item_id ??= NEW_ENTRY;

        if ($item_id === NEW_ENTRY) {
            $data = [];
        }

        $data['allow_temp_item'] = $this->session->get('allow_temp_items'); // allow_temp_items is set in the index function of items.php or sales.php
        $data['item_tax_info'] = $this->item_taxes->get_info($item_id);
        $data['default_tax_1_rate'] = '';
        $data['default_tax_2_rate'] = '';
        $data['item_kit_disabled'] = !$this->employee->has_grant('item_kits', $this->employee->get_logged_in_employee_info()->person_id);
        $data['definition_values'] = $this->attribute->get_attributes_by_item($item_id);
        $data['definition_names'] = $this->attribute->getDefinitionNames();

        foreach ($data['definition_values'] as $definition_id => $definition) {
            unset($data['definition_names'][$definition_id]);
        }

        $item_info = $this->item->getInfo($item_id);

        $data['allow_temp_item'] = ($data['allow_temp_item'] === 1 && $item_id !== NEW_ENTRY && $item_info->item_type != ITEM_TEMP) ? 0 : 1;

        $use_destination_based_tax = (bool)$this->config['use_destination_based_tax'];
        $data['include_hsn'] = $this->config['include_hsn'] === '1';
        if ($item_id === NEW_ENTRY) {
            $data['default_tax_1_rate'] = $this->config['default_tax_1_rate'];
            $data['default_tax_2_rate'] = $this->config['default_tax_2_rate'];

            $item_info->receiving_quantity = 1;
            $item_info->reorder_level = 1;
            $item_info->item_type = ITEM;    // Standard
            $item_info->item_id = $item_id;
            $item_info->stock_type = HAS_STOCK;
            $item_info->tax_category_id = null;
            $item_info->qty_per_pack = 1;
            $item_info->pack_name = lang('Items.default_pack_name');

            if ($use_destination_based_tax) {
                $item_info->tax_category_id = $this->config['default_tax_category'];
            }
        }

        $data['standard_item_locked'] = (
            $data['item_kit_disabled']
            && $item_info->item_type == ITEM_KIT
            && !$data['allow_temp_item']
            && !($this->config['derive_sale_quantity'] === '1')
        );

        $data['item_info']           = $item_info;
        $data['unit_profile']        = ItemUnitProfile::effectiveForBase(model(ItemUnitProfile::class)->forItem($item_id), (string) $item_info->unit_price);
        $data['can_configure_units'] = $this->employee->isAdmin((int) $this->session->get('person_id'));
        $data['item_card_fx']        = $this->itemCardFxView($item_info);

        $suppliers = ['' => lang('Items.none')];

        foreach ($this->supplier->get_all()->getResultArray() as $row) {
            $suppliers[$row['person_id']] = $row['company_name'];
        }

        $data['suppliers'] = $suppliers;
        $data['selected_supplier'] = $item_info->supplier_id;

        $data['hsn_code'] = $data['include_hsn']
            ? $item_info->hsn_code
            : '';

        if ($use_destination_based_tax) {
            $data['use_destination_based_tax'] = true;
            $tax_categories = [];

            foreach ($this->tax_category->get_all()->getResultArray() as $row) {
                $tax_categories[$row['tax_category_id']] = $row['tax_category'];
            }

            $tax_category = '';

            if ($item_info->tax_category_id !== null) {
                $tax_category_info = $this->tax_category->get_info($item_info->tax_category_id);
                $tax_category = $tax_category_info->tax_category;
            }

            $data['tax_categories'] = $tax_categories;
            $data['tax_category'] = $tax_category;
            $data['tax_category_id'] = $item_info->tax_category_id;
        } else {
            $data['use_destination_based_tax'] = false;
            $data['tax_categories'] = [];
            $data['tax_category'] = '';
        }

        $data['logo_exists'] = $item_info->pic_filename !== null;
        $image = SafeMedia::resolve(FCPATH . 'uploads/item_pics', (string)$item_info->pic_filename, true);
        $data['image_path']  = $image === null ? '' : site_url('items/picImage/' . rawurlencode(basename($image)));

        $stock_locations = $this->stock_location->getUndeletedAll()->getResultArray();

        foreach ($stock_locations as $location) {
            $quantity = $this->item_quantity->get_item_quantity($item_id, $location['location_id'])->quantity;
            $quantity = ($item_id === NEW_ENTRY) ? 0 : $quantity;
            $location_array[$location['location_id']] = ['location_name' => $location['location_name'], 'quantity' => $quantity];
            $data['stock_locations'] = $location_array;
        }

        $data['selected_low_sell_item_id'] = $item_info->low_sell_item_id;

        if ($item_id !== NEW_ENTRY && $item_info->item_id !== $item_info->low_sell_item_id) {
            $low_sell_item_info = $this->item->getInfo($item_info->low_sell_item_id);
            $data['selected_low_sell_item'] = implode(NAME_SEPARATOR, [$low_sell_item_info->name, $low_sell_item_info->pack_name]);
        } else {
            $data['selected_low_sell_item'] = '';
        }

        return view('items/form', $data);
    }

    /**
     * AJAX called function which returns the update inventory form view for an item
     *
     * @noinspection PhpUnused
     */
    public function getInventory(int $item_id = NEW_ENTRY): ResponseInterface|string
    {
        $actorId = (int) $this->session->get('person_id');
        if (!$this->employee->isAdmin($actorId) || !$this->item->exists((string) $item_id)) {
            return $this->response->setStatusCode(403);
        }
        $locations = $this->stock_location->get_allowed_locations('items');
        if ($locations === []) {
            return $this->response->setStatusCode(403);
        }
        $quantities = [];

        foreach ($locations as $locationId => $label) {
            $quantities[$locationId] = $this->item_quantity->get_item_quantity($item_id, (int) $locationId)->quantity;
        }

        return view('items/form_inventory', [
            'item_info'           => $this->item->getInfo($item_id), 'unit_profile' => model(ItemUnitProfile::class)->forItem($item_id), 'stock_locations' => $locations,
            'item_quantities'     => $quantities, 'stock_location' => array_key_exists($this->stock_location->getDefaultLocationId() ?? -1, $locations) ? $this->stock_location->getDefaultLocationId() : array_key_first($locations),
            'inventory_count_key' => bin2hex(random_bytes(16)),
        ]);
    }

    /**
     * @noinspection PhpUnused
     */
    public function getCountDetails(int $item_id = NEW_ENTRY): string
    {
        $item_info = $this->item->getInfo($item_id);

        foreach (get_object_vars($item_info) as $property => $value) {
            $item_info->$property = $value;
        }

        $data['item_info'] = $item_info;
        $data['stock_locations'] = [];
        $data['item_quantities'] = [];
        $allowedLocations = $this->stock_location->get_allowed_locations('items');
        $stock_locations = $this->stock_location->getUndeletedAll()->getResultArray();

        foreach ($stock_locations as $location) {
            if (!array_key_exists($location['location_id'], $allowedLocations)) {
                continue;
            }
            $quantity = $this->item_quantity->get_item_quantity($item_id, $location['location_id'])->quantity;

            $data['stock_locations'][$location['location_id']] = $location['location_name'];
            $data['item_quantities'][$location['location_id']] = $quantity;
        }

        $defaultLocation = $this->stock_location->getDefaultLocationId();
        if ($defaultLocation !== null && array_key_exists($defaultLocation, $allowedLocations)) {
            $data['stock_location'] = $defaultLocation;
        } elseif (count($allowedLocations) > 0) {
            $data['stock_location'] = array_key_first($allowedLocations);
        } else {
            $data['stock_location'] = null;
        }

        $data['initial_quantity']  = $this->resolveInitialQuantity($data['stock_location'], $data['item_quantities']);
        $profile                   = model(ItemUnitProfile::class)->forItem($item_id);
        $data['quantity_displays'] = array_map(static fn ($quantity) => ItemUnitProfile::displayQuantity((string) $quantity, $profile, (string) $item_info->receiving_quantity), $data['item_quantities']);
        $data['measured_stock']    = $profile !== null;

        $inventoryData          = $this->buildInventoryData($item_id, array_keys($data['stock_locations']));
        $data['inventory_data'] = $inventoryData['inventory_data'];
        $data['employee_names'] = $inventoryData['employee_names'];

        return view('items/form_count_details', $data);
    }

    private function resolveInitialQuantity($stockLocation, array $itemQuantities)
    {
        if ($stockLocation !== null && isset($itemQuantities[$stockLocation])) {
            return $itemQuantities[$stockLocation];
        }

        return current($itemQuantities) ?: 0;
    }

    private function buildInventoryData(int $itemId, array $allowedLocationIds): array
    {
        if (empty($allowedLocationIds)) {
            return ['inventory_data' => [], 'employee_names' => []];
        }

        $allowedLocationIds = array_map('intval', $allowedLocationIds);

        $inventoryData = array_values(array_filter(
            $this->inventory->get_inventory_data_for_item($itemId)->getResultArray(),
            fn ($row) => in_array((int) $row['trans_location'], $allowedLocationIds, true)
        ));

        $employeeNames = [];
        foreach ($inventoryData as $row) {
            $employee = $this->employee->getInfo($row['trans_user']);
            $employeeNames[] = $employee->first_name . ' ' . $employee->last_name;
        }

        return ['inventory_data' => $inventoryData, 'employee_names' => $employeeNames];
    }

    /**
     *  AJAX called function that generates barcodes for selected items.
     *
     * @param string $item_ids Colon separated list of item_id values to generate barcodes for.
     * @noinspection PhpUnused
     */
    public function getGenerateBarcodes(string $item_ids): string
    {
        $item_ids = array_values(array_unique(explode(':', $item_ids)));
        $locationId = $this->resolveSearchStockLocation($this->item_lib->get_item_location());
        $valid = count($item_ids)<=1000 && $locationId!==null && array_filter($item_ids,static fn($id)=>!ctype_digit($id)||strlen($id)>10)===[];
        $this->response->setHeader('Cache-Control','private, no-store');
        $result = $valid ? $this->item->getMultipleInfo($item_ids,(int)$locationId)->getResultArray() : [];
        $data['barcode_config'] = $this->barcode_lib->get_barcode_config();

        // Printing is read-only: an empty barcode must be corrected in the item form.
        $data['items'] = $result;
        $data['incomplete_selection'] = count($result) !== count($item_ids);

        return view('barcodes/barcode_sheet', $data);
    }

    /**
     * Gathers attribute value information for an item and returns it in a view.
     */
    public function getAttributes(int $item_id = NEW_ENTRY): string
    {
        $data['item_id'] = $item_id;
        $definition_ids = json_decode($this->request->getGet('definition_ids') ?? '', true);
        $data['definition_values'] = $this->attribute->get_attributes_by_item($item_id) + $this->attribute->get_values_by_definitions($definition_ids);
        $data['definition_names'] = $this->attribute->getDefinitionNames();

        foreach ($data['definition_values'] as $definition_id => $definition_value) {
            $attribute_value = $this->attribute->getAttributeValue($item_id, $definition_id);
            $attribute_id = (empty($attribute_value) || empty($attribute_value->attribute_id)) ? null : $attribute_value->attribute_id;
            $values = &$data['definition_values'][$definition_id];
            $values['attribute_id'] = $attribute_id;
            $values['attribute_value'] = $attribute_value;
            $values['selected_value'] = '';

            if ($definition_value['definition_type'] === DROPDOWN) {
                $values['values'] = $this->attribute->getDefinitionValues($definition_id);
                $link_value = $this->attribute->get_link_value($item_id, $definition_id);
                $values['selected_value'] = (empty($link_value)) ? '' : $link_value->attribute_id;
            }

            if (!empty($definition_ids[$definition_id])) {
                $values['selected_value'] = $definition_ids[$definition_id];
            }

            unset($data['definition_names'][$definition_id]);
        }

        return view('attributes/item', $data);
    }

    /**
     * @noinspection PhpUnused
     */
    public function postAttributes(int $item_id = NEW_ENTRY): string
    {
        $data['item_id'] = $item_id;
        $definition_ids = json_decode($this->request->getPost('definition_ids'), true);
        $data['definition_values'] = $this->attribute->get_attributes_by_item($item_id) + $this->attribute->get_values_by_definitions($definition_ids);
        $data['definition_names'] = $this->attribute->getDefinitionNames();

        foreach ($data['definition_values'] as $definition_id => $definition_value) {
            $attribute_value = $this->attribute->getAttributeValue($item_id, $definition_id);
            $attribute_id = (empty($attribute_value) || empty($attribute_value->attribute_id)) ? null : $attribute_value->attribute_id;
            $values = &$data['definition_values'][$definition_id];
            $values['attribute_id'] = $attribute_id;
            $values['attribute_value'] = $attribute_value;
            $values['selected_value'] = '';

            if ($definition_value['definition_type'] === DROPDOWN) {
                $values['values'] = $this->attribute->getDefinitionValues($definition_id);
                $link_value = $this->attribute->get_link_value($item_id, $definition_id);
                $values['selected_value'] = (empty($link_value)) ? '' : $link_value->attribute_id;
            }

            if (!empty($definition_ids[$definition_id])) {
                $values['selected_value'] = $definition_ids[$definition_id];
            }

            unset($data['definition_names'][$definition_id]);
        }

        return view('attributes/item', $data);
    }

    /**
     * Edit multiple items. Used in app/Views/items/manage.php
     *
     * @noinspection PhpUnused
     */
    public function getBulkEdit(): string
    {
        $suppliers = [
            ''                          => lang('Items.do_nothing'),
            Item::CLEAR_SUPPLIER_OPTION => lang('Items.none')
        ];

        foreach ($this->supplier->get_all()->getResultArray() as $row) {
            $suppliers[$row['person_id']] = $row['company_name'];
        }

        $data['suppliers'] = $suppliers;
        $data['allow_alt_description_choices'] = [
            '' => lang('Items.do_nothing'),
            1  => lang('Items.change_all_to_allow_alt_desc'),
            0  => lang('Items.change_all_to_not_allow_allow_desc')
        ];

        $data['serialization_choices'] = [
            '' => lang('Items.do_nothing'),
            1  => lang('Items.change_all_to_serialized'),
            0  => lang('Items.change_all_to_unserialized')
        ];

        return view('items/form_bulk', $data);
    }

    private function validateItemFields(int $itemId): ?ResponseInterface
    {
        $category = $this->request->getPost('category');
        if ($category !== null && (!is_string($category) || mb_strlen($category, 'UTF-8') > 255)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('ItemCategory.invalid'), 'id' => $itemId]);
        }

        $itemNumber = $this->request->getPost('item_number');

        if ($itemNumber !== null && $itemNumber !== '') {
            $rules = [
                'item_number' => 'alpha_numeric_punct',
            ];
            $messages = [
                'item_number' => [
                    'alpha_numeric_punct' => lang('Items.item_number_invalid'),
                ],
            ];

            $error = $this->validateFields($rules, $messages, $itemId);
            if ($error !== null) {
                return $error;
            }
        }

        $taxNamesInput = $this->request->getPost('tax_names');
        $taxPercentsInput = $this->request->getPost('tax_percents');

        if (!empty($taxNamesInput) || !empty($taxPercentsInput)) {
            $rules = [
                'tax_names.*'    => 'permit_empty|max_length[255]|unicode_alpha_numeric_punct',
                'tax_percents.*' => 'permit_empty|nonNegativeDecimal',
            ];
            $messages = [
                'tax_names.*'    => [
                    'max_length'                  => lang('Items.tax_name_invalid'),
                    'unicode_alpha_numeric_punct' => lang('Items.tax_name_invalid'),
                ],
                'tax_percents.*' => [
                    'nonNegativeDecimal' => lang('Items.tax_percent_non_negative'),
                ],
            ];

            $error = $this->validateFields($rules, $messages, $itemId);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private function validateBulkUpdateFields(): ?ResponseInterface
    {
        $taxNamesInput = $this->request->getPost('tax_names');
        $taxPercentsInput = $this->request->getPost('tax_percents');

        if (!empty($taxNamesInput) || !empty($taxPercentsInput)) {
            $rules = [
                'tax_names.*'    => 'permit_empty|max_length[255]|unicode_alpha_numeric_punct',
                'tax_percents.*' => 'permit_empty|nonNegativeDecimal',
            ];
            $messages = [
                'tax_names.*'    => [
                    'max_length'                  => lang('Items.tax_name_invalid'),
                    'unicode_alpha_numeric_punct' => lang('Items.tax_name_invalid'),
                ],
                'tax_percents.*' => [
                    'nonNegativeDecimal' => lang('Items.tax_percent_non_negative'),
                ],
            ];

            return $this->validateFields($rules, $messages, NEW_ENTRY);
        }

        return null;
    }

    /**
     * @throws ReflectionException
     */
    public function postSave(int $itemId = NEW_ENTRY): ResponseInterface
    {
        $upload        = $this->request->getFile('items_image');
        $requiresLease = $upload !== null && $upload->getError() !== UPLOAD_ERR_NO_FILE;
        if ($requiresLease && !OnlineBackupMediaLock::acquire($this->db)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Common.backup_media_busy'), 'id' => $itemId]);
        }

        try {
            return $this->saveItemWithMediaLease($itemId);
        } finally {
            if ($requiresLease) {
                OnlineBackupMediaLock::release($this->db);
            }
        }
    }

    private function saveItemWithMediaLease(int $itemId): ResponseInterface
    {
        $validationError = $this->validateItemFields($itemId);

        if ($validationError !== null) {
            return $validationError;
        }

        try {
            $fxInput = $this->itemCardFxInput();
        } catch (DomainException|InvalidArgumentException $error) {
            return $this->response->setJSON(['success' => false, 'message' => lang('FxRetail.' . $error->getMessage()), 'id' => $itemId]);
        }

        try {
            $unitInput = ItemUnitProfile::parse($this->request->getPost('unit_profile_json'));
            if ($unitInput !== null && !$this->employee->isAdmin((int) $this->session->get('person_id'))) {
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Items.not_authorized'), 'id' => $itemId]);
            }
        } catch (DomainException $error) {
            return $this->response->setJSON(['success' => false, 'message' => lang('ItemUnits.' . $error->getMessage()), 'id' => $itemId]);
        }

        $uploadData = $this->upload_image();
        $uploadSuccess = empty($uploadData['error']);
        if (!$uploadSuccess) {
            return $this->response->setJSON(['success' => false, 'message' => $uploadData['error'], 'id' => $itemId]);
        }

        $keepUpload = false;
        try {
            $rawReceivingQuantity = $this->request->getPost('receiving_quantity');

            $receivingQuantity = parse_quantity($rawReceivingQuantity);
            $itemType = $this->request->getPost('item_type') === null ? ITEM : intval($this->request->getPost('item_type'));

            if ($receivingQuantity === 0.0 && $itemType !== ITEM_TEMP) {
                $receivingQuantity = 1;
            }

            $defaultPackName = lang('Items.default_pack_name');

            $costPrice = parse_decimals($this->request->getPost('cost_price'));
            $unitPrice = parse_decimals($this->request->getPost('unit_price'));
            $reorderLevel = parse_quantity($this->request->getPost('reorder_level'));
            $quantityPerPack = parse_quantity($this->request->getPost('qty_per_pack') ?? '');

            $barcode = $this->request->getPost('item_number');

            // Save item data
            $itemData = [
                'name'                  => $this->request->getPost('name'),
                'description'           => $this->request->getPost('description', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                'item_type'             => $itemType,
                'stock_type'            => $this->request->getPost('stock_type') === null ? HAS_STOCK : intval($this->request->getPost('stock_type')),
                'supplier_id'           => empty($this->request->getPost('supplier_id')) ? null : intval($this->request->getPost('supplier_id')),
                'item_number'           => $barcode === '' ? null : $barcode,
                'cost_price'            => $costPrice,
                'unit_price'            => $unitPrice,
                'reorder_level'         => $reorderLevel,
                'receiving_quantity'    => $receivingQuantity,
                'allow_alt_description' => $this->request->getPost('allow_alt_description') != null,
                'is_serialized'         => $this->request->getPost('is_serialized') != null,
                'qty_per_pack'          => $this->request->getPost('qty_per_pack') == null ? 1 : parse_quantity($quantityPerPack),
                'pack_name'             => $this->request->getPost('pack_name') == null ? $defaultPackName : $this->request->getPost('pack_name'),
                'low_sell_item_id'      => $this->request->getPost('low_sell_item_id') === null ? $itemId : intval($this->request->getPost('low_sell_item_id')),
                'deleted'               => $this->request->getPost('is_deleted') != null,
                'hsn_code'              => $this->request->getPost('hsn_code') === null ? '' : $this->request->getPost('hsn_code')
            ];

            $category = $this->request->getPost('category');
            if ($category !== null) {
                $itemData['category'] = trim($category) === '' ? '' : $category;
            }

            if ($itemData['item_type'] == ITEM_TEMP) {
                $itemData['stock_type'] = HAS_NO_STOCK;
                $itemData['receiving_quantity'] = 0;
                $itemData['reorder_level'] = 0;
            }

            $taxCategoryId = $this->request->getPost('tax_category_id');

            if (!isset($taxCategoryId)) {
                $itemData['tax_category_id'] = null;
            } else {
                $itemData['tax_category_id'] = empty($this->request->getPost('tax_category_id')) ? null : intval($this->request->getPost('tax_category_id'));
            }

            if (!empty($uploadData['orig_name']) && $uploadData['raw_name']) {
                $itemData['pic_filename'] = $uploadData['raw_name'] . '.' . $uploadData['file_ext'];
            }

            $employeeId = $this->employee->get_logged_in_employee_info()->person_id;

            // Wrap the entire save sequence in a single transaction for atomicity
            $db = db_connect();
            if (!$db->transBegin()) {
                return $this->response->setJSON(['success' => false, 'message' => lang('ItemUnits.error'), 'id' => $itemId]);
            }
            $fx = $fxInput === null ? null : model(FxRetail::class);
            if ($fx !== null) {
                // Use the same lock order as invoice tracking and retail repricing.
                $fx->settings(true);
                if ($itemId !== NEW_ENTRY && !$this->item->exists($itemId, true)) {
                    $db->transRollback();
                    return $this->response->setJSON(['success' => false, 'message' => lang('FxRetail.excluded'), 'id' => $itemId]);
                }
            }

            if ($itemId !== NEW_ENTRY && $this->item->lockInventoryItem($itemId, true) === null) {
                $db->transRollback();
                return $this->response->setJSON(['success' => false, 'message' => lang('ItemUnits.stale_profile'), 'id' => $itemId]);
            }
            $existingUnits     = model(ItemUnitProfile::class)->forItem($itemId);
            $previousBasePrice = $itemId === NEW_ENTRY ? null : (string) $this->item->getInfo($itemId)->unit_price;
            if ($unitInput !== null || $existingUnits !== null) {
                $itemData['receiving_quantity'] = ItemUnitProfile::purchaseFactor($unitInput ?? $existingUnits);
                if ((int) $itemData['item_type'] !== ITEM || (int) $itemData['stock_type'] !== HAS_STOCK || $itemData['is_serialized']) {
                    $db->transRollback();
                    return $this->response->setJSON(['success' => false, 'message' => lang('ItemUnits.legacy_or_nonstock'), 'id' => $itemId]);
                }
            }

            if ($existingUnits !== null && $unitInput === null) {
                try {
                    ItemUnitProfile::validatePrices($existingUnits, ItemUnitProfile::canonicalCatalogPrice($itemData['unit_price']));
                } catch (DomainException $error) {
                    $db->transRollback();

                    return $this->response->setJSON(['success' => false, 'message' => lang('ItemUnits.' . $error->getMessage()), 'id' => $itemId]);
                }
            }
            $success = $this->item->save_value($itemData, $itemId);
            $newItem = false;

            if ($success) {
                if ($itemId === NEW_ENTRY) {
                    $itemId = $itemData['item_id'];
                    $newItem = true;
                }

                $useDestinationBasedTax = (bool)$this->config['use_destination_based_tax'];

                if (!$useDestinationBasedTax) {
                    $itemsTaxesData = [];
                    $taxNames = $this->request->getPost('tax_names');
                    $taxPercents = $this->request->getPost('tax_percents');

                    $taxNameIndex = 0;

                    foreach ($taxPercents as $taxPercent) {
                        $taxPercentage = parse_tax($taxPercent);

                        if (isset($taxNames[$taxNameIndex]) && trim((string) $taxNames[$taxNameIndex]) !== '' && is_numeric($taxPercentage)) {
                            $itemsTaxesData[] = ['name' => $taxNames[$taxNameIndex], 'percent' => $taxPercentage];
                        }

                        $taxNameIndex++;
                    }
                    $success = $success && $this->item_taxes->save_value($itemsTaxesData, $itemId);
                }

                // Save item quantity
                $stockLocations = $this->stock_location->getUndeletedAll()->getResultArray();
                $submittedQuantities = $this->request->getPost() ?? [];
                $quantityError = null;

                foreach ($stockLocations as $location) {
                    $quantityField = 'quantity_' . $location['location_id'];

                    if (!$newItem && $unitInput !== null) {
                        // Unit setup is metadata only; stock corrections use the audited count.
                        continue;
                    }
                    if ($itemData['item_type'] == ITEM_TEMP) {
                        $updatedQuantity = 0;
                    } elseif (!array_key_exists($quantityField, $submittedQuantities)) {
                        if ($newItem) {
                            $updatedQuantity = 0;
                        } else {
                            continue;
                        }
                    } else {
                        $rawQuantity = $submittedQuantities[$quantityField];

                        if (!is_int($rawQuantity) && !is_string($rawQuantity)) {
                            $quantityError = lang('Items.quantity_number');
                            break;
                        }

                        $updatedQuantity = parse_quantity((string) $rawQuantity);

                        if ($updatedQuantity === false || $updatedQuantity === '' || $updatedQuantity === null) {
                            $quantityError = lang('Items.quantity_number');
                            break;
                        }
                    }

                    $locationDetail = [
                        'item_id'     => $itemId,
                        'location_id' => $location['location_id'],
                        'quantity'    => $updatedQuantity
                    ];

                    $itemQuantity = $this->item_quantity->get_item_quantity($itemId, $location['location_id']);

                    if ($itemQuantity->quantity != $updatedQuantity || $newItem) {
                        $success = $success && $this->item_quantity->save_value($locationDetail, $itemId, $location['location_id']);

                        $invData = [
                            'trans_date'      => date('Y-m-d H:i:s'),
                            'trans_items'     => $itemId,
                            'trans_user'      => $employeeId,
                            'trans_location'  => $location['location_id'],
                            'trans_comment'   => lang('Items.manually_editing_of_quantity'),
                            'trans_inventory' => $updatedQuantity - $itemQuantity->quantity
                        ];

                        $success = $success && $this->inventory->insert($invData, false);
                    }
                }

                if ($quantityError !== null) {
                    $db->transRollback();

                    return $this->response->setJSON(['success' => false, 'message' => $quantityError, 'id' => $itemId]);
                }

                if ($success && $unitInput !== null) {
                    try {
                        model(ItemUnitProfile::class)->saveProfile($itemId, $unitInput, $this->item->getInfo($itemId), $previousBasePrice);
                    } catch (DomainException $error) {
                        $db->transRollback();
                        return $this->response->setJSON(['success' => false, 'message' => lang('ItemUnits.' . $error->getMessage()), 'id' => $itemId]);
                    } catch (Throwable $error) {
                        $db->transRollback();
                        log_message('error', 'Item unit setup failed: {error}', ['error' => $error->getMessage()]);
                        return $this->response->setJSON(['success' => false, 'message' => lang('ItemUnits.error'), 'id' => $itemId]);
                    }
                }
                $success = $success && $this->saveItemAttributes($itemId);
            }

            if ($success && $uploadSuccess && $fx !== null) {
                try {
                    $fx->saveItemCardSource($itemId, $fxInput[0], $fxInput[1], $fxInput[2], (int) $employeeId);
                } catch (DomainException|InvalidArgumentException $error) {
                    $db->transRollback();
                    return $this->response->setJSON(['success' => false, 'message' => lang('FxRetail.' . $error->getMessage()), 'id' => $itemId]);
                } catch (Throwable $error) {
                    $db->transRollback();
                    log_message('error', 'Unable to save the replacement cost with item {id}: {error}', ['id' => $itemId, 'error' => $error->getMessage()]);
                    return $this->response->setJSON(['success' => false, 'message' => lang('Items.error_adding_updating'), 'id' => $itemId]);
                }
            }

            // Check all success conditions before committing
            if ($success && $uploadSuccess && $db->transStatus() && $db->transCommit()) {
                $keepUpload = true;

                $pluginData = decodePluginData($this->request->getPost('plugin_data'));
                triggerPluginEvent('item_saved', [$itemId], $pluginData, ['source' => 'form', 'new_item_ids' => $newItem ? [$itemId] : []]);

                $message = lang('Items.successful_' . ($newItem ? 'adding' : 'updating')) . ' ' . $itemData['name'];

                return $this->response->setJSON(['success' => true, 'message' => $message, 'id' => $itemId]);
            } else {
                $message = lang('Items.error_adding_updating') . ' ' . $itemData['name'];

                // Rollback on failure
                $db->transRollback();
                $message = $uploadSuccess ? lang('Items.error_adding_updating') . ' ' . $itemData['name'] : strip_tags($uploadData['error']);

                return $this->response->setJSON(['success' => false, 'message' => $message, 'id' => $itemId ?? NEW_ENTRY]);
            }
        } finally {
            if (!$keepUpload && !empty($uploadData['orig_name'])) {
                SafeMedia::discardGenerated(FCPATH . 'uploads/item_pics', $uploadData['orig_name']);
            }
        }
    }

    /**
     * Let files be uploaded with their original name
     */
    private function upload_image(): array
    {
        $file = $this->request->getFile('items_image');
        if (!$file || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return [];
        }
        try {
            $allowed = SafeMedia::allowedExtensions((string)$this->config['image_allowed_types']);
            $name = SafeMedia::store($file, FCPATH . 'uploads/item_pics', $allowed,
                max(1, (int)$this->config['image_max_size']) * 1024,
                max(1, (int)$this->config['image_max_width']), max(1, (int)$this->config['image_max_height']));
            return ['orig_name' => $name, 'raw_name' => pathinfo($name, PATHINFO_FILENAME),
                'file_ext' => pathinfo($name, PATHINFO_EXTENSION)];
        } catch (Throwable $error) {
            log_message('warning', 'Item image rejected ({type}).', ['type' => $error::class]);
            return ['error' => SafeMedia::rejectionMessage()];
        }
    }

    /**
     * Ajax call to check to see if the item number, a.k.a. barcode, is already used by another item
     * If it exists then that is an error condition so return true for "error found"
     * @noinspection PhpUnused
     */
    public function postCheckItemNumber(): ResponseInterface
    {
        $exists = $this->item->item_number_exists($this->request->getPost('item_number'), $this->request->getPost('item_id'));

        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    /**
     * Checks to see if an item kit with the same name as the item already exists.
     */
    public function check_kit_exists(): ResponseInterface
    {
        if ($this->request->getPost('item_number') === NEW_ENTRY) {
            $exists = $this->item_kit->item_kit_exists_for_name($this->request->getPost('name'));
        } else {
            $exists = false;
        }

        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    /**
     * @noinspection PhpUnused
     */
    public function postRemoveLogo($item_id): ResponseInterface
    {
        $data = ['pic_filename' => null];
        $saved = $this->item->save_value($data, $item_id);

        return $this->response->setJSON(['success' => $saved]);
    }

    /**
     * @noinspection PhpUnused
     *
     * @param mixed $item_id
     *
     * @throws ReflectionException
     */
    public function postSaveInventory($item_id = NEW_ENTRY): ResponseInterface
    {
        $actorId    = (int) $this->session->get('person_id');
        $itemId     = filter_var($item_id, FILTER_VALIDATE_INT);
        $locationId = filter_var($this->request->getPost('stock_location'), FILTER_VALIDATE_INT);
        if (!$this->employee->isAdmin($actorId) || $locationId === false || $locationId < 1
                                                || !$this->stock_location->is_allowed_location($locationId, 'items')) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Items.not_authorized')]);
        }
        $quantity = $this->request->getPost('counted_quantity');
        $expected = $this->request->getPost('expected_quantity');
        $key      = $this->request->getPost('inventory_count_key');
        $reason   = Inventory_control::parseReason($this->request->getPost('trans_comment'));
        if ($itemId === false || $itemId < 1 || !is_string($quantity) || !is_string($expected) || !is_string($key) || $reason === null) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => lang('InventoryControl.input')]);
        }

        try {
            $countUnits = $this->request->getPost('count_units');
            $components = null;
            if ($countUnits !== null && $countUnits !== '') {
                if (!is_string($countUnits) || strlen($countUnits) > 1000) {
                    throw new DomainException('Invalid count units');
                }
                $components = json_decode($countUnits, true);
                if (!is_array($components)) {
                    throw new DomainException('Invalid count units');
                }
            }
            model(Inventory_control::class)->countStock($itemId, $locationId, $actorId, $quantity, $expected, $reason, $key, $components);

            return $this->response->setJSON(['success' => true, 'message' => lang('InventoryControl.ok'), 'id' => $itemId]);
        } catch (DomainException) {
            return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('InventoryControl.blocked')]);
        } catch (Throwable $error) {
            log_message('error', $error->getMessage());

            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => lang('InventoryControl.blocked')]);
        }
    }

    /**
     * @noinspection PhpUnused
     */
    public function postBulkUpdate(): ResponseInterface
    {
        $validationError = $this->validateBulkUpdateFields();

        if ($validationError !== null) {
            return $validationError;
        }

        $itemsToUpdate = $this->request->getPost('item_ids');
        $itemData = Item::filterBulkEditFields($this->request->getPost() ?? []);

        // Item data could be empty if tax information is being updated
        if (empty($itemData) || $this->item->updateMultiple($itemData, $itemsToUpdate)) {
            $itemsTaxesData = [];
            $taxNames = $this->request->getPost('tax_names');
            $taxPercents = $this->request->getPost('tax_percents');
            $taxUpdated = false;

            foreach ($taxPercents as $taxPercent) {
                if (!empty($taxNames[$taxPercent]) && is_numeric($taxPercents[$taxPercent])) {
                    $taxUpdated = true;
                    $itemsTaxesData[] = ['name' => $taxNames[$taxPercent], 'percent' => $taxPercents[$taxPercent]];
                }
            }

            if ($taxUpdated) {
                $this->item_taxes->save_multiple($itemsTaxesData, $itemsToUpdate);
            }

            return $this->response->setJSON(['success' => true, 'message' => lang('Items.successful_bulk_edit'), 'id' => $itemsToUpdate]);
        } else {
            return $this->response->setJSON(['success' => false, 'message' => lang('Items.error_updating_multiple')]);
        }
    }

    public function postDelete(): ResponseInterface
    {
        // Deletion resets stock globally, not merely at the selected warehouse.
        // A location-scoped employee must not reset another warehouse's stock.
        $allowed = $this->stock_location->get_allowed_locations('items');
        foreach ($this->stock_location->getUndeleted() as $location) {
            if (!array_key_exists($location['location_id'], $allowed)) {
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Items.not_authorized')]);
            }
        }

        $items_to_delete = $this->request->getPost('ids');

        if ($this->item->delete_list($items_to_delete)) {
            $pluginData = decodePluginData($this->request->getPost('plugin_data'));
            triggerPluginEvent('item_deleted', $items_to_delete, $pluginData);
            $message = lang('Items.successful_deleted') . ' ' . count($items_to_delete) . ' ' . lang('Items.one_or_multiple');
            return $this->response->setJSON(['success' => true, 'message' => $message]);
        } else {
            return $this->response->setJSON(['success' => false, 'message' => lang('Items.cannot_be_deleted')]);
        }
    }

    /**
     * Generates a template CSV file for item import/update containing headers for current stock locations and attributes. Used in app/Views/items/form_csv_import.php
     *
     * @noinspection PhpUnused
     */
    public function getGenerateCsvFile(): DownloadResponse
    {
        helper('importfile');
        $name = 'import_items.csv';
        $allowed_locations = $this->stock_location->get_allowed_locations();
        $allowedAttributes = $this->attribute->getDefinitionNames();
        $data = generateImportItemsCsv($allowed_locations, $allowedAttributes);

        return $this->response->download($name, $data);
    }

    /**
     * @noinspection PhpUnused
     */
    public function getCsvImport(): string
    {
        helper('importfile');

        return view('items/form_csv_import', [
            'importHeaders' => itemImportArabicHeaders(
                $this->stock_location->get_allowed_locations(),
                $this->attribute->getDefinitionNames(),
                $this->employee->isAdmin((int) $this->session->get('person_id')),
            ),
            'importUnitsAvailable' => $this->employee->isAdmin((int) $this->session->get('person_id')),
        ]);
    }

    /**
     * Imports items from a CSV-formatted file.
     * @noinspection PhpUnused
     */
    public function postImportCsvFile(): ResponseInterface
    {
        helper('importfile');
        $reviewAction = $this->request->getPost('item_import_review');
        if ($reviewAction === 'preview' || $reviewAction === 'commit') {
            $review = $this->reviewImportFile();
            if ($reviewAction === 'preview' || !$review['can_import']) {
                return $this->response->setJSON([
                    'success' => $reviewAction === 'preview',
                    'message' => $review['can_import'] ? lang('ItemImport.review_ready') : lang('ItemImport.review_blocked'),
                    'review'  => $review,
                ]);
            }
        }
        if ($this->request->getPost('item_import_schema') === 'extended-v1') {
            return $this->importExtendedItems();
        }
        $db        = null;
        $committed = false;

        try {
            if (!SafeCsvUpload::validFileArray($_FILES['file_path'] ?? null)) {
                return $this->response->setJSON(['success' => false, 'message' => lang('Items.csv_import_failed')]);
            }
            if (file_exists($_FILES['file_path']['tmp_name'])) {
                set_time_limit(240);

                $failCodes                = [];
                $csvHeaders               = [];
                $csvRows                  = getCsvFile($_FILES['file_path']['tmp_name'], $failCodes, $csvHeaders);
                $allowedStockLocations    = $this->stock_location->get_allowed_locations();
                $attributeDefinitionNames = $this->attribute->getDefinitionNames();
                $headerCheckRows          = !empty($csvRows)
                    ? $csvRows
                    : (!empty($failCodes) && !empty($csvHeaders) ? [array_fill_keys($csvHeaders, '')] : []);

                if (!csvImportHasRequiredItemHeaders($headerCheckRows, $allowedStockLocations, $attributeDefinitionNames)) {
                    return $this->response->setJSON(['success' => false, 'message' => lang('Items.csv_import_nodata_wrongformat')]);
                }

                $employeeId = $this->employee->get_logged_in_employee_info()->person_id;

                unset($attributeDefinitionNames[NEW_ENTRY]);    // Removes the common_none_selected_text from the array

                $attributeData = [];

                foreach ($attributeDefinitionNames as $definitionName) {
                    $attributeData[$definitionName] = $this->attribute->getDefinitionByName($definitionName);

                    if ($attributeData[$definitionName]['definition_type'] === DROPDOWN) {
                        $attributeData[$definitionName]['dropdown_values'] = $this->attribute->getDefinitionValues($attributeData[$definitionName]['definition_id']);
                    }
                }
                $db = db_connect();
                $db->transBegin();

                $itemIds    = [];
                $newItemIds = [];

                foreach ($csvRows as $key => $row) {
                    // CSV image references are names of existing catalog files,
                    // never paths, URLs or glob patterns.
                    $isFailedRow = !empty($row['Image']) && !SafeMedia::validReference((string) $row['Image'], true);
                    $itemId      = (int) $row['Id'];
                    $isUpdate    = ($itemId > 0);
                    $itemData    = [
                        'item_id'       => $itemId,
                        'name'          => $row['Item Name'],
                        'description'   => filter_var($row['Description'], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                        'category'      => $row['Category'],
                        'cost_price'    => $row['Cost Price'],
                        'unit_price'    => $row['Unit Price'],
                        'reorder_level' => $row['Reorder Level'],
                        'deleted'       => false,
                        'hsn_code'      => $row['HSN'],
                        'pic_filename'  => $row['Image'],
                    ];

                    if (!empty($row['Supplier ID'])) {
                        $itemData['supplier_id'] = $this->supplier->exists($row['Supplier ID']) ? $row['Supplier ID'] : null;
                    }

                    if ($isUpdate) {
                        $itemData['allow_alt_description'] = $row['Allow Alt Description'] === '' ? null : $row['Allow Alt Description'];
                        $itemData['is_serialized']         = $row['Item has Serial Number'] === '' ? null : $row['Item has Serial Number'];
                    } else {
                        $itemData['allow_alt_description'] = $row['Allow Alt Description'] === '' ? '0' : '1';
                        $itemData['is_serialized']         = $row['Item has Serial Number'] === '' ? '0' : '1';
                    }

                    if (!empty($row['Barcode'])) {
                        $itemData['item_number'] = $row['Barcode'];
                        $isFailedRow             = $isFailedRow || $this->item->item_number_exists($itemData['item_number'], $itemId);
                    }

                    if (!$isFailedRow) {
                        $allowedStockLocations = $this->stock_location->get_allowed_locations();
                        $isFailedRow           = $this->validateCSVData($row, $itemData, $allowedStockLocations, $attributeDefinitionNames, $attributeData);
                        if (!empty($invalidLocations)) {
                            $isFailedRow = true;
                            log_message('error', 'CSV import: Invalid stock location(s) found: ' . implode(', ', $invalidLocations));
                        }
                    }

                    // Remove false, null, '' and empty strings but keep 0
                    $itemData = array_filter($itemData, static fn ($value) => $value !== null && strlen($value));

                    if (!$isFailedRow && $isUpdate && isset($itemData['unit_price'])) {
                        // The legacy import shares a transaction; lock the item
                        // before checking its configured package prices.
                        if ($this->item->lockInventoryItem($itemId, true) === null) {
                            $isFailedRow = true;
                        } else {
                            $profile = model(ItemUnitProfile::class)->forItem($itemId, true);
                            if ($profile !== null) {
                                try {
                                    ItemUnitProfile::validatePrices($profile, ItemUnitProfile::canonicalCatalogPrice($itemData['unit_price']));
                                } catch (DomainException) {
                                    $isFailedRow = true;
                                }
                            }
                        }
                    }

                    if (!$isFailedRow && $this->item->save_value($itemData, $itemId)) {
                        if (!$this->save_tax_data($row, $itemData)) {
                            $isFailedRow = true;
                        }

                        if (!$this->save_inventory_quantities($row, $itemData, $allowedStockLocations, $employeeId)) {
                            $isFailedRow = true;
                        }

                        $csvAttributeValues = $this->extractAttributeData($row);
                        if (!$this->attribute->saveCSVRowAttributeData($csvAttributeValues, $itemData, $attributeData)) {
                            $isFailedRow = true;
                        }

                        if ($isFailedRow) {
                            $failedRow   = $key + 2;
                            $failCodes[] = $failedRow;
                            log_message('error', "CSV Item import failed on line {$failedRow} while saving item.");

                            continue;
                        }

                        if ($isUpdate) {
                            $itemData = array_merge($itemData, get_object_vars($this->item->get_info_by_id_or_number($itemId)));
                        }

                        $itemIds[] = $itemData['item_id'];

                        if (!$isUpdate) {
                            $newItemIds[] = $itemData['item_id'];
                        }
                    } else {
                        $failedRow   = $key + 2;
                        $failCodes[] = $failedRow;
                        log_message('error', "CSV Item import failed on line {$failedRow}. This item was not imported.");
                    }

                    unset($csvRows[$key]);
                }

                $csvRows = null;

                if (count($failCodes) > 0) {
                    sort($failCodes, SORT_NUMERIC);
                    $message = lang('Items.csv_import_partially_failed', [count($failCodes), implode(', ', $failCodes)]);
                    $db->transRollback();

                    return $this->response->setJSON(['success' => false, 'message' => $message]);
                }
                $db->transCommit();
                $committed = true;
                $this->attribute->deleteOrphanedValues();

                $pluginData = decodePluginData($this->request->getPost('plugin_data'));
                triggerPluginEvent('item_saved', $itemIds, $pluginData, ['source' => 'csv_import', 'new_item_ids' => $newItemIds]);

                return $this->response->setJSON(['success' => true, 'message' => lang('Items.csv_import_success'), 'count' => count($itemIds), 'new_count' => count($newItemIds), 'updated_count' => count($itemIds) - count($newItemIds)]);
            }

            return $this->response->setJSON(['success' => false, 'message' => lang('Items.csv_import_nodata_wrongformat')]);
        } catch (Throwable $e) {
            if ($db !== null && !$committed) {
                $db->transRollback();
            }
            log_message('error', 'Item CSV import failed ({type}).', ['type' => $e::class]);

            return $this->response->setJSON(['success' => false, 'message' => lang('Items.csv_import_failed')]);
        }
    }

    /**
     * Inspect the same bounded CSV representation without creating inventory,
     * prices, profiles or plugin side effects.
     */
    private function reviewImportFile(): array
    {
        $empty = ['total' => 0, 'ready' => 0, 'new' => 0, 'updates' => 0, 'blocked' => 0, 'issue_count' => 0, 'issues' => [], 'sample' => [], 'can_import' => false];
        $file  = $_FILES['file_path'] ?? null;
        if (!SafeCsvUpload::validFileArray($file)) {
            return $empty + ['file_error' => lang('ItemImport.format')];
        }
        $failed       = [];
        $headers      = [];
        $rows         = getCsvFile($file['tmp_name'], $failed, $headers);
        $locations    = $this->stock_location->get_allowed_locations();
        $definitions  = $this->attribute->getDefinitionNames();
        $extended     = $this->request->getPost('item_import_schema') === 'extended-v1';
        $validHeaders = $extended
            ? itemImportExtendedHeadersValid($headers, $locations, $definitions)
            : csvImportHasRequiredItemHeaders($rows ?: ($headers ? [array_fill_keys($headers, '')] : []), $locations, $definitions);
        if (!$validHeaders || (!$rows && !$failed)) {
            return $empty + ['file_error' => lang('ItemImport.headers')];
        }

        try {
            $admin         = $this->employee->isAdmin((int) $this->session->get('person_id'));
            $attributeData = [];
            unset($definitions[NEW_ENTRY]);

            foreach ($definitions as $definitionName) {
                $attributeData[$definitionName] = $this->attribute->getDefinitionByName($definitionName);
                if ($attributeData[$definitionName]['definition_type'] === DROPDOWN) {
                    $attributeData[$definitionName]['dropdown_values'] = $this->attribute->getDefinitionValues($attributeData[$definitionName]['definition_id']);
                }
            }
            $review = (new ItemImportReview($this->db))->analyze(
                $rows,
                $locations,
                $extended,
                $admin,
                $this->itemCardFxAvailable(),
                (bool) $this->config['allow_duplicate_barcodes'],
                $attributeData,
            );

            foreach ($failed as $line) {
                $review['total']++;
                $review['blocked']++;
                $review['issue_count']++;
                if (count($review['issues']) < ItemImportReview::ISSUE_LIMIT) {
                    $review['issues'][] = ['row' => $line, 'name' => '', 'barcode' => '', 'field' => '', 'message' => lang('ItemImport.format'), 'conflict' => []];
                }
            }
            $review['can_import'] = $review['can_import'] && !$failed;

            return $review;
        } catch (Throwable $error) {
            log_message('error', 'Item import review failed ({type}).', ['type' => $error::class]);

            return $empty + ['file_error' => lang('ItemImport.review_unavailable')];
        }
    }

    /** The generated Excel templates submit a bounded subset of reviewed CSV fields.
     *  Missing/blank update fields never rewrite the existing catalogue or stock.
     */
    private function importExtendedItems(): ResponseInterface
    {
        $file = $_FILES['file_path'] ?? null;
        if (!SafeCsvUpload::validFileArray($file)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Items.csv_import_failed')]);
        }
        set_time_limit(240);
        $failed      = [];
        $headers     = [];
        $rows        = getCsvFile($file['tmp_name'], $failed, $headers);
        $locations   = $this->stock_location->get_allowed_locations();
        $definitions = $this->attribute->getDefinitionNames();
        if ($failed || !$rows || !itemImportExtendedHeadersValid($headers, $locations, $definitions)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('ItemImport.headers')]);
        }
        $employeeId   = (int) $this->employee->get_logged_in_employee_info()->person_id;
        $admin        = $this->employee->isAdmin($employeeId);
        $db           = db_connect();
        $started      = false;
        $initialDepth = $db->transDepth;
        $committed    = false;
        $line         = 2;
        $ids          = [];
        $newIds       = [];
        $seenIds      = [];
        $seenBarcodes = [];
        $rates        = [];
        $now          = new DateTimeImmutable();
        $fx           = null;

        try {
            $legacy = array_fill_keys(array_keys(itemImportArabicHeaders($locations, $definitions)), '');
            unset($definitions[NEW_ENTRY]);
            $attributeData = [];

            foreach ($definitions as $name) {
                $attributeData[$name] = $this->attribute->getDefinitionByName($name);
                if ($attributeData[$name]['definition_type'] === DROPDOWN) {
                    $attributeData[$name]['dropdown_values'] = $this->attribute->getDefinitionValues($attributeData[$name]['definition_id']);
                }
            }

            foreach ($rows as $key => $row) {
                $line    = $key + 2;
                $foreign = ItemImportProfile::foreign($row);
                if (($foreign !== null || ItemImportProfile::hasUnits($row)) && !$admin) {
                    return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Items.not_authorized')]);
                }
                if ($foreign !== null) {
                    if (!$this->itemCardFxAvailable()) {
                        throw new DomainException('foreign_cost');
                    }
                    $fx ??= model(FxRetail::class);
                }
            }
            if (!$db->transBegin()) {
                throw new RuntimeException('Cannot begin item import');
            }
            $started = true;
            if ($fx !== null) {
                // Same lock order as item-card and invoice pricing writes.
                $fx->settings(true);
            }
            $profiles = model(ItemUnitProfile::class);

            foreach ($rows as $key => $raw) {
                $line   = $key + 2;
                $row    = array_replace($legacy, $raw);
                $idText = trim($row['Id']);
                if ($idText !== '' && (!preg_match('/\A\d{1,10}\z/D', $idText) || (int) $idText > 2147483647)) {
                    throw new DomainException('invalid_id');
                }
                $id        = (int) $idText;
                $update    = $id > 0;
                $row['Id'] = $update ? (string) $id : '';
                $existing  = null;
                if ($update) {
                    if (isset($seenIds[$id]) || $this->item->lockInventoryItem($id, true) === null) {
                        throw new DomainException('invalid_id');
                    }
                    $seenIds[$id] = true;
                    $existing     = $this->item->getInfo($id);
                    if ((int) $existing->item_id !== $id || (bool) $existing->deleted) {
                        throw new DomainException('invalid_id');
                    }
                }
                $foreign          = ItemImportProfile::foreign($raw);
                $profile          = $profiles->forItem($id, $update);
                $unitInput        = ItemImportProfile::units($raw, ItemUnitProfile::effectiveForBase($profile, (string) ($existing->unit_price ?? '0')));
                $effectiveProfile = $unitInput ?? $profile;
                $name             = trim($row['Item Name']);
                $cost             = trim($row['Cost Price']);
                $price            = trim($row['Unit Price']);
                if (!$update && ($name === '' || $price === '' || ($cost === '' && $foreign === null))) {
                    throw new DomainException('required');
                }
                $itemData = $update ? ['item_id' => $id] : [
                    'name'    => $name, 'category' => '', 'description' => '', 'allow_alt_description' => 0, 'is_serialized' => 0,
                    'deleted' => false, 'item_type' => ITEM, 'stock_type' => HAS_STOCK, 'qty_per_pack' => '1', 'receiving_quantity' => '1',
                ];
                if ($foreign !== null && $cost === '') {
                    $currency = $foreign[0];
                    $rates[$currency] ??= model(PurchaseFxRate::class)->snapshot($currency, $now, $now)['yer_per_unit'];
                    $cost = bcadd(bcmul($foreign[1], $rates[$currency], 8), '0.005', 2);
                }

                foreach (['Item Name' => 'name', 'Category' => 'category', 'Description' => 'description', 'HSN' => 'hsn_code', 'Image' => 'pic_filename'] as $field => $storage) {
                    $value = trim($row[$field]);
                    if ($value === '') {
                        continue;
                    }
                    $limit = $storage === 'hsn_code' ? 32 : 255;
                    if (mb_strlen($value) > $limit || preg_match('/[\x00-\x1f\x7f]/u', $value)
                                                   || ($storage === 'pic_filename' && !SafeMedia::validReference($value, true))) {
                        throw new DomainException('format');
                    }
                    $itemData[$storage] = $storage === 'description' ? filter_var($value, FILTER_SANITIZE_FULL_SPECIAL_CHARS) : $value;
                }

                foreach (['cost_price' => $cost, 'unit_price' => $price, 'reorder_level' => trim($row['Reorder Level'])] as $field => $val) {
                    if ($val !== '') {
                        $itemData[$field] = ItemImportProfile::number($val, $field === 'reorder_level' ? 12 : 13, $field === 'reorder_level' ? 3 : 2);
                    }
                }

                foreach (['Allow Alt Description' => 'allow_alt_description', 'Item has Serial Number' => 'is_serialized'] as $field => $storage) {
                    if ($row[$field] !== '') {
                        if (!in_array($row[$field], ['0', '1'], true)) {
                            throw new DomainException('number');
                        }
                        $itemData[$storage] = (int) $row[$field];
                    }
                }
                if (trim($row['Supplier ID']) !== '') {
                    if (!ctype_digit(trim($row['Supplier ID'])) || !$this->supplier->exists((int) $row['Supplier ID'])) {
                        throw new DomainException('invalid_id');
                    }
                    $itemData['supplier_id'] = (int) $row['Supplier ID'];
                }
                $barcode = trim($row['Barcode']);
                if ($barcode !== '') {
                    if (!(new FormatRules())->alpha_numeric_punct($barcode) || mb_strlen($barcode) > 128
                                                                            || isset($seenBarcodes[strtolower($barcode)]) || $this->item->item_number_exists($barcode, (string) $id)
                                                                            || $db->table('item_kits')->where('item_kit_number', $barcode)->countAllResults()) {
                        throw new DomainException('barcode_conflict');
                    }
                    $seenBarcodes[strtolower($barcode)] = true;
                    $itemData['item_number']            = $barcode;
                }
                if ($unitInput !== null) {
                    $itemData['receiving_quantity'] = ItemUnitProfile::purchaseFactor($unitInput);

                    foreach ($unitInput['units'] as $unit) {
                        if ($unit['barcode'] !== null) {
                            if (isset($seenBarcodes[strtolower($unit['barcode'])])) {
                                throw new DomainException('barcode_conflict');
                            }
                            $seenBarcodes[strtolower($unit['barcode'])] = true;
                        }
                    }
                }
                if ($effectiveProfile !== null && ((bool) ($itemData['is_serialized'] ?? $existing->is_serialized ?? false)
                    || ((int) ($existing->item_type ?? ITEM) !== ITEM) || ((int) ($existing->stock_type ?? HAS_STOCK) !== HAS_STOCK))) {
                    throw new DomainException('legacy_or_nonstock');
                }

                foreach ($locations as $locationName) {
                    $field = 'location_' . $locationName;
                    if (trim($row[$field]) !== '') {
                        $row[$field] = ItemUnitMath::quantity(ItemImportProfile::number($row[$field], 12, 3), false, ($effectiveProfile['base_code'] ?? null) === 'piece');
                    }
                }

                foreach (['Tax 1 Percent', 'Tax 2 Percent'] as $field) {
                    if (trim($row[$field]) !== '') {
                        $row[$field] = ItemImportProfile::number($row[$field], 3, 4);
                    }
                }
                $forValidation = $itemData + ['name' => '', 'category' => '', 'cost_price' => '', 'unit_price' => '', 'reorder_level' => ''];
                if ($this->validateCSVData($row, $forValidation, $locations, $definitions, $attributeData)) {
                    throw new DomainException('format');
                }
                if (!$this->item->save_value($itemData, $id)) {
                    throw new DomainException('save_failed');
                }
                $id = (int) $itemData['item_id'];

                // Only explicitly supplied absolute quantities change existing stock.
                foreach ($locations as $locationId => $locationName) {
                    $value = trim($row['location_' . $locationName]);
                    if ($value === '' && $update) {
                        continue;
                    }
                    $value = $value === '' ? '0.000' : $value;
                    $old   = (string) ($this->item_quantity->get_item_quantity($id, (int) $locationId)->quantity ?? '0');
                    if (!$update || bccomp($old, $value, 3) !== 0) {
                        if (!$this->item_quantity->save_value(['item_id' => $id, 'location_id' => $locationId, 'quantity' => $value], $id, (int) $locationId)
                            || !$this->inventory->insert(['trans_items' => $id, 'trans_user' => $employeeId, 'trans_location' => $locationId,
                                'trans_comment'                         => lang('Items.inventory_CSV_import_quantity'), 'trans_inventory' => bcsub($value, $old, 3)], false)) {
                            throw new DomainException('save_failed');
                        }
                    }
                }
                if ($unitInput === null && $profile !== null) {
                    ItemUnitProfile::validatePrices($profile, (string) $this->item->getInfo($id)->unit_price);
                }
                if ($unitInput !== null) {
                    $profiles->saveProfile($id, $unitInput, $this->item->getInfo($id), $update ? (string) $existing->unit_price : null);
                }
                if ($foreign !== null) {
                    $prior = $fx->itemCardSource($id);
                    $fx->saveItemCardSource($id, $foreign[0], $foreign[1], (int) ($prior['revision'] ?? 0), $employeeId);
                }
                if (!$this->saveExtendedImportTaxes($row, $id)
                    || !$this->attribute->saveCSVRowAttributeData($this->extractAttributeData($raw), $itemData, $attributeData)) {
                    throw new DomainException('save_failed');
                }
                $ids[] = $id;
                if (!$update) {
                    $newIds[] = $id;
                }
            }
            if ($db->transDepth !== $initialDepth + 1 || !$db->transStatus() || !$db->transCommit()) {
                throw new DomainException('save_failed');
            }
            $committed = true;
            $this->attribute->deleteOrphanedValues();
            triggerPluginEvent('item_saved', $ids, decodePluginData($this->request->getPost('plugin_data')), ['source' => 'csv_import', 'new_item_ids' => $newIds]);

            return $this->response->setJSON(['success' => true, 'message' => lang('Items.csv_import_success'), 'count' => count($ids), 'new_count' => count($newIds), 'updated_count' => count($ids) - count($newIds)]);
        } catch (Throwable $e) {
            if ($started && !$committed) {
                while ($db->transDepth > $initialDepth) {
                    if (!$db->transRollback()) {
                        break;
                    }
                }
            }
            if ($committed) {
                log_message('error', 'Extended item import committed; post-commit hook failed ({type}).', ['type' => $e::class]);

                return $this->response->setJSON(['success' => true, 'message' => lang('Items.csv_import_success'), 'count' => count($ids), 'new_count' => count($newIds), 'updated_count' => count($ids) - count($newIds)]);
            }
            $key        = $e instanceof DomainException ? $e->getMessage() : 'save_failed';
            $unitKeys   = ['barcode_conflict', 'invalid_profile', 'invalid_factor', 'invalid_price', 'invalid_quantity', 'duplicate_unit', 'base_locked', 'legacy_or_nonstock', 'stale_profile', 'precision_or_capacity'];
            $importKeys = ['number', 'required', 'format', 'invalid_id', 'foreign_cost', 'save_failed'];
            $fxKeys     = ['item_source_locked', 'item_source_stale', 'excluded', 'purchase_rate_missing'];
            $reason     = in_array($key, $unitKeys, true) ? lang('ItemUnits.' . $key)
                : (in_array($key, $importKeys, true) ? lang('ItemImport.' . $key)
                    : (in_array($key, $fxKeys, true) ? lang('ItemImport.foreign_cost') : lang('ItemImport.save_failed')));
            log_message('error', 'Extended item import rejected at row {row} ({type}).', ['row' => $line, 'type' => $e::class]);

            $failedRow = $rows[$line - 2] ?? [];

            return $this->response->setJSON([
                'success'    => false,
                'message'    => lang('ItemImport.row') . ' ' . $line . ': ' . $reason . ' ' . lang('ItemImport.rolled_back'),
                'row_detail' => [
                    'row'     => $line,
                    'name'    => mb_substr((string) ($failedRow['Item Name'] ?? ''), 0, 255),
                    'barcode' => mb_substr((string) ($failedRow['Barcode'] ?? ''), 0, 128),
                    'message' => $reason,
                ],
            ]);
        }
    }

    /**
     * Updating one tax slot must not remove another unselected tax.
     */
    private function saveExtendedImportTaxes(array $row, int $id): bool
    {
        $taxes   = array_map(static fn ($tax) => ['name' => $tax['name'], 'percent' => $tax['percent']], $this->item_taxes->get_info($id));
        $changed = false;

        foreach ([1, 2] as $slot) {
            $name    = trim($row["Tax {$slot} Name"]);
            $percent = trim($row["Tax {$slot} Percent"]);
            if ($name === '' && $percent === '') {
                continue;
            }
            if ($name === '' || $percent === '' || mb_strlen($name) > 255 || preg_match('/[<>\x00-\x1f\x7f]/u', $name)) {
                throw new DomainException('format');
            }
            $taxes[$slot - 1] = ['name' => $name, 'percent' => $percent];
            $changed          = true;
        }
        if (!$changed) {
            return true;
        }
        if (count(array_unique(array_column($taxes, 'name'))) !== count($taxes)) {
            throw new DomainException('format');
        }

        return $this->item_taxes->save_value($taxes, $id);
    }

    private function extractAttributeData(array $row): array
    {
        $attributeData = [];

        foreach ($row as $key => $value) {
            if (str_starts_with($key, 'attribute_')) {
                $definitionName = substr($key, 10);
                $attributeData[$definitionName] = $value;
            }
        }

        return $attributeData;
    }

    /**
     * Validates that stock location columns in CSV row are valid locations
     *
     * @return array Returns array of invalid location names, empty if all valid
     */
    private function validateCSVStockLocations(array $row, array $allowedLocations): array
    {
        $invalidLocations = [];
        $allowedLocationNames = array_values($allowedLocations);

        foreach (array_keys($row) as $key) {
            if (str_starts_with($key, 'location_')) {
                $locationName = substr($key, 9);
                if (!in_array($locationName, $allowedLocationNames)) {
                    $invalidLocations[] = $locationName;
                }
            }
        }

        return $invalidLocations;
    }

    /**
     * Checks the entire line of data in an import file for errors
     *
     * @return    bool    Returns false if all data checks out and true when there is an error in the data
     */
    private function validateCSVData(array $row, array $itemData, array $allowedStockLocations, array $definitionNames, array $attributeData): bool
    {
        $itemId = $row['Id'];
        $isUpdate = (bool)$itemId;

        if (mb_strlen($itemData['category'], 'UTF-8') > 255) {
            log_message('error', 'Item category exceeds 255 characters.');

            return true;
        }

        // Check for empty required fields
        $valuesToCheckForEmpty = [
            'name'       => $itemData['name'],
            'unit_price' => $itemData['unit_price']
        ];

        foreach ($valuesToCheckForEmpty as $key => $value) {
            if (($value === null || $value === '') && !$isUpdate) {
                log_message('error', "Empty required value in $key.");
                return true;
            }
        }

        if (!$isUpdate) {
            $itemData['cost_price'] = empty($itemData['cost_price']) ? 0 : $itemData['cost_price'];    // Allow for zero wholesale price
        } else {
            if (!$this->item->exists($itemId)) {
                log_message('error', "non-existent item_id: '$itemId' when either existing item_id or no item_id is required.");
                return true;
            }
        }

        // Build array of fields to check for numerics
        $valuesToCheckForNumeric = [
            'cost_price'    => $itemData['cost_price'],
            'unit_price'    => $itemData['unit_price'],
            'reorder_level' => $itemData['reorder_level'],
            'supplier_id'   => $row['Supplier ID'],
            'Tax 1 Percent' => $row['Tax 1 Percent'],
            'Tax 2 Percent' => $row['Tax 2 Percent']
        ];

        foreach ($allowedStockLocations as $location_name) {
            $valuesToCheckForNumeric[] = $row["location_$location_name"];
        }

        // Check for non-numeric values which require numeric
        foreach ($valuesToCheckForNumeric as $key => $value) {
            if (!is_numeric($value) && !empty($value)) {
                log_message('error', "non-numeric: '$value' for '$key' when numeric is required");
                return true;
            }
        }

        // Check item_number for disallowed characters
        if (!empty($itemData['item_number'])) {
            $formatRules = new FormatRules();

            if (!$formatRules->alpha_numeric_punct($itemData['item_number'])) {
                log_message('error', "invalid item_number: '{$itemData['item_number']}' contains disallowed characters");
                return true;
            }
        }

        // Check stock locations
        $invalidLocations = $this->validateCSVStockLocations($row, $allowedStockLocations);
        if (!empty($invalidLocations)) {
            log_message('error', 'CSV import: Invalid stock location(s) found: ' . implode(', ', $invalidLocations));
            return true;
        }

        // Check Attribute Data
        foreach ($definitionNames as $definitionName) {
            $attributeColumn = "attribute_$definitionName";
            if (array_key_exists($attributeColumn, $row) && $row[$attributeColumn] != '') {
                $definitionType = $attributeData[$definitionName]['definition_type'];
                $attributeValue = $row[$attributeColumn];

                if (strcasecmp($attributeValue, '_DELETE_') === 0) {
                    continue;
                }

                switch ($definitionType) {
                    case DROPDOWN:
                        $dropdownValues = $attributeData[$definitionName]['dropdown_values'];
                        $dropdownValues[] = '';

                        if (!empty($attributeValue) && !in_array($attributeValue, $dropdownValues)) {
                            log_message('error', "Value: '$attributeValue' is not an acceptable DROPDOWN value");
                            return true;
                        }
                        break;
                    case DECIMAL:
                        if (!is_numeric($attributeValue) && !empty($attributeValue)) {
                            log_message('error', "'$attributeValue' is not an acceptable DECIMAL value");
                            return true;
                        }
                        break;
                    case DATE:
                        if (!isValidDate($attributeValue) && !empty($attributeValue)) {
                            log_message('error', "'$attributeValue' is not an acceptable DATE value. The value must match the set locale.");
                            return true;
                        }
                        break;
                }
            }
        }

        return false;
    }

    /**
     * Saves inventory quantities for the row in the appropriate stock locations.
     *
     * @return bool Returns true on success, false on failure
     * @throws ReflectionException
     */
    private function save_inventory_quantities(array $row, array $item_data, array $allowed_locations, int $employee_id): bool
    {
        // Quantities & Inventory Section
        $comment = lang('Items.inventory_CSV_import_quantity');
        $is_update = (bool)$row['Id'];
        $success = true;

        foreach ($allowed_locations as $location_id => $location_name) {
            $item_quantity_data = ['item_id' => $item_data['item_id'], 'location_id' => $location_id];

            $csv_data = [
                'trans_items'    => $item_data['item_id'],
                'trans_user'     => $employee_id,
                'trans_comment'  => $comment,
                'trans_location' => $location_id
            ];

            if (!empty($row["location_$location_name"]) || $row["location_$location_name"] === '0') {
                $item_quantity_data['quantity'] = $row["location_$location_name"];
                $success &= $this->item_quantity->save_value($item_quantity_data, $item_data['item_id'], $location_id);

                $csv_data['trans_inventory'] = $row["location_$location_name"];
                $success &= (bool)$this->inventory->insert($csv_data, false);
            } elseif ($is_update) {
                continue;
            } else {
                $item_quantity_data['quantity'] = 0;
                $success &= $this->item_quantity->save_value($item_quantity_data, $item_data['item_id'], $location_id);

                $csv_data['trans_inventory'] = 0;
                $success &= (bool)$this->inventory->insert($csv_data, false);
            }
        }

        return (bool)$success;
    }

    /**
     * Saves the tax data found in the line of the CSV items import file
     *
     * @return bool Returns true on success, false on failure
     */
    private function save_tax_data(array $row, array $item_data): bool
    {
        $items_taxes_data = [];

        if (is_numeric($row['Tax 1 Percent']) && (float)$row['Tax 1 Percent'] < 0) {
            return false;
        }

        if (is_numeric($row['Tax 1 Percent']) && (float)$row['Tax 1 Percent'] >= 0 && $row['Tax 1 Name'] !== '') {
            $items_taxes_data[] = ['name' => $row['Tax 1 Name'], 'percent' => $row['Tax 1 Percent']];
        }

        if (is_numeric($row['Tax 2 Percent']) && (float)$row['Tax 2 Percent'] < 0) {
            return false;
        }

        if (is_numeric($row['Tax 2 Percent']) && (float)$row['Tax 2 Percent'] >= 0 && $row['Tax 2 Name'] !== '') {
            $items_taxes_data[] = ['name' => $row['Tax 2 Name'], 'percent' => $row['Tax 2 Percent']];
        }

        if (!empty($items_taxes_data)) {
            return $this->item_taxes->save_value($items_taxes_data, $item_data['item_id']);
        }

        return true;
    }

    /**
     * Guess whether file extension is not in the table field, if it isn't, then it's an old-format (formerly pic_id) field, so we guess the right filename and update the table
     *
     * @param $item object item to update
     */
    private function update_pic_filename(object $item): void
    {
        $name = (string)$item->pic_filename;
        if (pathinfo($name, PATHINFO_EXTENSION) === '') {
            $image = SafeMedia::resolve(FCPATH . 'uploads/item_pics', $name, true);
            if ($image !== null) {
                $this->item->save_value(['pic_filename' => basename($image)], $item->item_id);
            }
        }
    }

    /**
     * Saves item attributes for a given item.
     *
     * @param int $itemId The item for which attributes need to be saved to.
     * @return bool Returns true when item attributes are successfully saved and false on error.
     */
    public function saveItemAttributes(int $itemId): bool
    {
        $success = true;
        $attributeLinks = $this->request->getPost('attribute_links') ?? [];
        $attributeIds = $this->request->getPost('attribute_ids');

        $this->attribute->deleteAttributeLinks($itemId);

        foreach ($attributeLinks as $definitionId => $attributeValue) {
            $definitionType = $this->attribute->getAttributeInfo($definitionId)->definition_type;

            switch ($definitionType) {
                case DROPDOWN:
                    $attributeId = $attributeValue;
                    $success = $success && $this->attribute->saveAttributeLink($itemId, $definitionId, $attributeId);
                    break;
                case DECIMAL:
                    $attributeValue = parse_decimals($attributeValue);
                    // no break
                default:
                    $attributeId = $this->attribute->saveAttributeValue($attributeValue, $definitionId, $itemId, $attributeIds[$definitionId], $definitionType);
                    $success = $success && ($attributeId > 0);
                    break;
            }
        }

        return $success && $this->attribute->deleteOrphanedValues();
    }
}
