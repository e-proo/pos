<?php

namespace App\Models;

use App\Libraries\ItemUnitMath;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use DomainException;
use ReflectionException;
use RuntimeException;
use Throwable;

/**
 * Receiving class
 */
class Receiving extends Model
{
    protected $table            = 'receivings';
    protected $primaryKey       = 'receiving_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes   = false;
    protected $allowedFields    = [
        'receiving_time',
        'supplier_id',
        'employee_id',
        'comment',
        'receiving_id',
        'payment_type',
        'reference',
        'request_key',
    ];

    public function get_info(int $receivingId): ResultInterface
    {
        $builder = $this->db->table('receivings');
        $builder->join('people', 'people.person_id = receivings.supplier_id', 'LEFT');
        $builder->join('suppliers', 'suppliers.person_id = receivings.supplier_id', 'LEFT');
        $builder->where('receiving_id', $receivingId);

        return $builder->get();
    }

    public function get_receiving_by_reference(string $reference): ResultInterface
    {
        $builder = $this->db->table('receivings');
        $builder->where('reference', $reference);

        return $builder->get();
    }

    public function is_valid_receipt(string $receipt_receiving_id): bool
    {
        if (!empty($receipt_receiving_id)) {
            // RECV #
            $pieces = explode(' ', $receipt_receiving_id);

            if (count($pieces) === 2 && preg_match('/(RECV|KIT)/', $pieces[0])) {
                return $this->exists($pieces[1]);
            }

            return $this->get_receiving_by_reference($receipt_receiving_id)->getNumRows() > 0;
        }

        return false;
    }

    public function exists(int $receivingId): bool
    {
        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receivingId);

        return $builder->get()->getNumRows() === 1;
    }

    public function update($receivingId = null, $receiving_data = null): bool
    {
        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receivingId);

        return $builder->update($receiving_data);
    }

    /**
     * @throws ReflectionException
     */
    public function save_value(array $items, int $supplier_id, int $employeeId, string $comment, string $reference, ?string $payment_type, int $receivingId = NEW_ENTRY, ?string $requestKey = null, bool $updateAverage = true, string $stockMode = 'legacy', ?string $effectiveDate = null, ?string $reason = null, ?array $purchaseInvoice = null): int
    {
        $attribute    = model(Attribute::class);
        $inventory    = model('Inventory');
        $item         = model(Item::class);
        $itemQuantity = model(Item_quantity::class);
        $supplier     = model(Supplier::class);

        if (count($items) === 0) {
            return -1;
        }

        $receivings_data = [
            'receiving_time' => date('Y-m-d H:i:s'),
            'supplier_id'    => $supplier->exists($supplier_id) ? $supplier_id : null,
            'employee_id'    => $employeeId,
            'payment_type'   => $payment_type,
            'comment'        => $comment,
            'reference'      => $reference,
            'request_key'    => $requestKey,
            'effective_date' => $effectiveDate,
            'control_reason' => $reason,
        ];

        if (!$this->db->transBegin()) {
            return NEW_ENTRY;
        }

        try {
            if ($purchaseInvoice !== null) {
                model(FxRetail::class)->settings(true);
            }
            if ($effectiveDate !== null && ($stockMode !== 'receive' || Inventory_control::parseReason($reason) === null
                                                                     || !model(Inventory_control::class)->permitsHistoricalIntake($effectiveDate))) {
                throw new RuntimeException('Historical receiving window is closed.');
            }
            $invoiceModel = model(PurchaseCurrencyInvoice::class);
            if ($purchaseInvoice !== null && ($stockMode !== 'receive' || $receivings_data['supplier_id'] === null
                                                                       || $reference !== $purchaseInvoice['reference'])) {
                throw new DomainException('invalid');
            }
            if ($purchaseInvoice === null && $stockMode === 'receive' && $receivings_data['supplier_id'] !== null
                && $reference !== '' && $invoiceModel->lockReference($supplier_id, $reference) !== null) {
                throw new DomainException('reference_conflict');
            }
            if (!$this->db->table('receivings')->insert($receivings_data)) {
                throw new RuntimeException('Unable to store receiving header.');
            }
            $receivingId = (int) $this->db->insertID();
            $config      = config(OSPOS::class)->settings;

            // Consistent lock order across receipts with several items/locations.
            uasort($items, static fn (array $a, array $b): int => [(int) $a['item_id'], (int) $a['item_location'], (int) $a['line']]
                <=> [(int) $b['item_id'], (int) $b['item_location'], (int) $b['line']]);

            // Acquire catalogue locks before any quantity locks, as in sale completion.
            $previousCosts = [];

            foreach (array_unique(array_column($items, 'item_id')) as $itemId) {
                $previousCosts[(int) $itemId] = $item->lockInventoryItem((int) $itemId, true);
                if ($previousCosts[(int) $itemId] === null) {
                    throw new RuntimeException('Receiving item no longer exists.');
                }
            }

            if (in_array($stockMode, ['return', 'requisition'], true)) {
                $stockLines = array_map(static fn (array $line): array => [
                    'item_id'            => (int) $line['item_id'], 'item_location' => (int) $line['item_location'],
                    'quantity_purchased' => $line['quantity'], 'receiving_quantity' => $line['receiving_quantity'],
                    'unit_key'           => $line['unit_snapshot']['key'] ?? null, 'unit_base_code' => $line['unit_snapshot']['base_code'] ?? null,
                ], $items);
                if (!$this->allowsStockDeltas($stockLines, $itemQuantity)) {
                    throw new RuntimeException('Stock movement would create or deepen a deficit.');
                }
            }

            foreach ($items as $itemData) {
                $itemId     = (int) $itemData['item_id'];
                $locationId = (int) $itemData['item_location'];
                $oldCost    = $item->lockInventoryItem($itemId, true);
                if ($oldCost === null) {
                    throw new RuntimeException('Receiving item no longer exists.');
                }

                $line = [
                    'receiving_id'       => $receivingId,
                    'item_id'            => $itemId,
                    'line'               => $itemData['line'],
                    'description'        => $itemData['description'],
                    'serialnumber'       => $itemData['serialnumber'],
                    'quantity_purchased' => round((float) $itemData['quantity'], 3),
                    'receiving_quantity' => round((float) $itemData['receiving_quantity'], 3),
                    'discount'           => $itemData['discount'],
                    'discount_type'      => $itemData['discount_type'],
                    'item_cost_price'    => $oldCost,
                    'item_unit_price'    => $itemData['price'],
                    'item_location'      => $locationId,
                ];
                if (isset($itemData['unit_snapshot'])) {
                    $snapshot = $itemData['unit_snapshot'];
                    $profile  = model(ItemUnitProfile::class)->forItem($itemId, true);
                    if ($stockMode !== 'return') {
                        if (!$profile) {
                            throw new DomainException('invalid_quantity');
                        }
                        $current = ItemUnitProfile::snapshot($profile, $snapshot['key']);

                        foreach (['key', 'factor', 'base_code', 'revision'] as $key) {
                            if ($current[$key] !== $snapshot[$key]) {
                                throw new DomainException('invalid_quantity');
                            }
                        }
                    }
                    ItemUnitMath::selectedQuantity(number_format((float) $line['quantity_purchased'], 3, '.', ''), $snapshot, true);
                    if (bccomp((string) $line['receiving_quantity'], $snapshot['factor'], 3) !== 0) {
                        throw new DomainException('invalid_quantity');
                    }
                    $line += ItemUnitProfile::snapshotColumns($snapshot) + [
                        'unit_purchase_price' => $itemData['pack_price'] ?? null,
                        'unit_line_total'     => bcadd((string) $itemData['total'], '0', 4),
                    ];
                }
                $delta       = self::stockDelta($line);
                $invoiceLine = $purchaseInvoice['lines'][(int) $itemData['line']] ?? null;
                if ($purchaseInvoice !== null && ($invoiceLine === null
                    || bccomp(number_format($delta, 3, '.', ''), $invoiceLine['base_quantity'], 3) !== 0)) {
                    throw new DomainException('invalid_quantity');
                }
                $shouldUpdateAverage = $updateAverage && $effectiveDate === null && $stockMode !== 'return'
                    && !empty($config['receiving_calculate_average_price'])
                    && (empty($purchaseInvoice['inline']) || $purchaseInvoice['currency'] === 'YER');
                if (($stockMode === 'receive' && $delta <= 0) || ($stockMode === 'return' && $delta >= 0)
                                                              || !$this->db->table('receivings_items')->insert($line)
                                                              || ($shouldUpdateAverage && $invoiceLine !== null && bccomp($oldCost, $invoiceLine['historical_yer_unit_cost'], 4) !== 0
                        && !$item->changeCostPriceExact($itemId, $invoiceLine['base_quantity'], $invoiceLine['historical_yer_unit_cost'], $oldCost))
                    || ($shouldUpdateAverage && $invoiceLine === null && (float) $oldCost !== (float) $itemData['price']
                        && !$item->change_cost_price($itemId, (float) $delta, (float) $itemData['price'], (float) $oldCost))
                    || !$itemQuantity->changeQuantity($itemId, $locationId, $delta)
                    || !$inventory->insert([
                        'trans_date'           => date('Y-m-d H:i:s'),
                        'trans_effective_date' => $effectiveDate,
                        'trans_items'          => $itemId,
                        'trans_user'           => $employeeId,
                        'trans_location'       => $locationId,
                        'trans_comment'        => 'RECV ' . $receivingId,
                        'trans_inventory'      => $delta,
                    ], false)) {
                    throw new RuntimeException('Unable to store receiving item and inventory movement.');
                }
                $attribute->copy_attribute_links($itemId, 'receiving_id', $receivingId);
            }

            if ($purchaseInvoice !== null) {
                $invoiceModel->recordOrdinary($receivingId, $supplier_id, $employeeId, $purchaseInvoice, $previousCosts);

                foreach ($purchaseInvoice['catalogue_costs'] ?? [] as $itemId => $cost) {
                    if (!$this->db->table('items')->where('item_id', $itemId)->update(['cost_price' => $cost])) {
                        throw new RuntimeException('Unable to save the chosen catalogue cost.');
                    }
                }
            }

            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Unable to commit receiving.');
            }

            return $receivingId;
        } catch (Throwable $error) {
            $this->db->transRollback();
            if ($purchaseInvoice !== null && $error instanceof DomainException) {
                throw $error;
            }
            log_message('error', 'Receiving save failed: {error}', ['error' => $error->getMessage()]);

            return NEW_ENTRY;
        }
    }

    public function findCompletion(string $requestKey, int $employeeId): ?int
    {
        $row = $this->db->table('receivings')->select('receiving_id')
            ->where('request_key', $requestKey)->where('employee_id', $employeeId)->get()->getRowArray();

        return $row === null ? null : (int) $row['receiving_id'];
    }

    private static function stockDelta(array $item): float|string
    {
        if (!empty($item['unit_key'])) {
            return ItemUnitMath::convert(
                number_format((float) $item['quantity_purchased'], 3, '.', ''),
                number_format((float) $item['receiving_quantity'], 3, '.', ''),
                $item['unit_base_code'],
                true,
            );
        }
        // A legacy zero factor means a single base unit per purchased unit.
        $factor = (float) $item['receiving_quantity'];

        return round((float) $item['quantity_purchased'] * ($factor === 0.0 ? 1.0 : $factor), 3);
    }

    private function allowsStockDeltas(array $lines, Item_quantity $stock): bool
    {
        $deltas = [];

        foreach ($lines as $line) {
            $item                     = (int) $line['item_id'];
            $location                 = (int) $line['item_location'];
            $delta                    = number_format(self::stockDelta($line), 3, '.', '');
            $deltas[$item][$location] = bcadd($deltas[$item][$location] ?? '0', $delta, 3);
        }
        ksort($deltas, SORT_NUMERIC);

        foreach ($deltas as $item => $locations) {
            ksort($locations, SORT_NUMERIC);

            foreach ($locations as $location => $delta) {
                if (bccomp($delta, '0', 3) >= 0) {
                    continue;
                }
                $before = $stock->lockForSale($item, $location);
                if ($before === null || bccomp(bcadd($before, $delta, 3), '0', 3) < 0) {
                    return false;
                }
            }
        }

        return true;
    }

    public function reverse(int $receivingId, int $employeeId, string $reason, array $allowedLocations): ?int
    {
        if ($receivingId < 1 || Inventory_control::parseReason($reason) === null || !$this->db->transBegin()) {
            return null;
        }

        try {
            $original = $this->db->table('receivings')->where('receiving_id', $receivingId)->getCompiledSelect();
            $row      = $this->db->query($original . ' FOR UPDATE')->getRowArray();
            if ($row === null || $row['reverses_receiving_id'] !== null) {
                throw new RuntimeException('Cannot reverse a missing receipt or a reversal.');
            }
            $lines = $this->db->table('receivings_items')->where('receiving_id', $receivingId)
                ->orderBy('item_id')->orderBy('item_location')->orderBy('line')->get()->getResultArray();

            foreach ($lines as &$line) {
                if (!array_key_exists((int) $line['item_location'], $allowedLocations)) {
                    throw new RuntimeException('Receiving site not allowed.');
                }
                $line['quantity_purchased'] = bcsub('0', (string) $line['quantity_purchased'], 3);
                if ((int) $line['discount_type'] === FIXED) {
                    $line['discount'] = bcsub('0', (string) $line['discount'], 2);
                }
            }
            unset($line);

            $prior    = $this->db->table('receivings')->where('reverses_receiving_id', $receivingId)->getCompiledSelect();
            $previous = $this->db->query($prior . ' FOR UPDATE')->getRowArray();
            if ($previous !== null) {
                if ($previous['control_reason'] !== $reason || (int) $previous['employee_id'] !== $employeeId
                                                            || !$this->db->transCommit()) {
                    throw new RuntimeException('Already reversed with different approval details.');
                }

                return (int) $previous['receiving_id'];
            }
            $invoiceModel = model(PurchaseCurrencyInvoice::class);
            $invoice      = $invoiceModel->lockForOrdinaryReversal($receivingId);
            if ($invoice !== null) {
                $invoiceModel->voidLocked($invoice, $employeeId, $reason);
            }
            $item = model(Item::class);

            foreach (array_unique(array_column($lines, 'item_id')) as $itemId) {
                if ($item->lockInventoryItem((int) $itemId, true) === null) {
                    throw new RuntimeException('Receiving item no longer exists.');
                }
            }
            $stock = model(Item_quantity::class);
            if (!$lines || !$this->allowsStockDeltas($lines, $stock) || !$this->db->table('receivings')->insert([
                'receiving_time' => date('Y-m-d H:i:s'), 'supplier_id' => $row['supplier_id'], 'employee_id' => $employeeId,
                'payment_type'   => $row['payment_type'], 'comment' => $reason,
                'control_reason' => $reason, 'reverses_receiving_id' => $receivingId,
            ])) {
                throw new RuntimeException('Reversal would create a deficit or could not be stored.');
            }
            $reversalId = (int) $this->db->insertID();

            foreach ($lines as $line) {
                $line['receiving_id'] = $reversalId;
                if ($line['unit_line_total'] !== null) {
                    $line['unit_line_total'] = bcsub('0', $line['unit_line_total'], 4);
                }
                $delta = self::stockDelta($line);
                if (!$this->db->table('receivings_items')->insert($line)
                    || !$stock->changeQuantity((int) $line['item_id'], (int) $line['item_location'], $delta)
                    || !model(Inventory::class)->insert([
                        'trans_date'      => date('Y-m-d H:i:s'), 'trans_items' => $line['item_id'], 'trans_user' => $employeeId,
                        'trans_location'  => $line['item_location'], 'trans_comment' => 'RECV ' . $reversalId,
                        'trans_inventory' => $delta,
                    ], false)) {
                    throw new RuntimeException('Cannot apply receiving reversal.');
                }
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Unable to commit receiving reversal.');
            }

            return $reversalId;
        } catch (Throwable $error) {
            $this->db->transRollback();
            log_message('error', 'Receiving reversal failed: {error}', ['error' => $error->getMessage()]);

            return null;
        }
    }

    public function isControlledReceiving(int $receivingId): bool
    {
        return model(PurchaseCurrencyInvoice::class)->forReceiving($receivingId) !== null
            || $this->db->table('receivings')->groupStart()
                ->where('receiving_id', $receivingId)->where('control_reason IS NOT NULL', null, false)->groupEnd()
                ->orWhere('reverses_receiving_id', $receivingId)->countAllResults() > 0;
    }

    public function get_receiving_items(int $receivingId): ResultInterface
    {
        $builder = $this->db->table('receivings_items');
        $builder->where('receiving_id', $receivingId);

        return $builder->get();
    }

    public function get_supplier(int $receivingId): object
    {
        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receivingId);

        $supplier = model(Supplier::class);

        return $supplier->getInfo((int) ($builder->get()->getRow()->supplier_id ?? NEW_ENTRY));
    }

    public function get_payment_options(): array
    {
        return [
            lang('Sales.cash')          => lang('Sales.cash'),
            lang('Sales.check')         => lang('Sales.check'),
            lang('Sales.debit')         => lang('Sales.debit'),
            lang('Sales.credit')        => lang('Sales.credit'),
            lang('Sales.due')           => lang('Sales.due'),
            lang('Sales.bank_transfer') => lang('Sales.bank_transfer'),
            lang('Sales.wallet')        => lang('Sales.wallet'),
        ];
    }

    /**
     * Create a temp table that allows us to do easy report/receiving queries
     */
    public function create_temp_table(array $inputs): void
    {
        $config   = config(OSPOS::class)->settings;
        $dbPrefix = $this->db->getPrefix();

        if (empty($inputs['receiving_id'])) {
            $where = empty($config['date_or_time_format'])
                ? 'DATE(`receiving_time`) BETWEEN ' . $this->db->escape($inputs['start_date']) . ' AND ' . $this->db->escape($inputs['end_date'])
                : 'receiving_time BETWEEN ' . $this->db->escape(rawurldecode($inputs['start_date'])) . ' AND ' . $this->db->escape(rawurldecode($inputs['end_date']));
        } else {
            $where = 'receivings_items.receiving_id = ' . $this->db->escape($inputs['receiving_id']);
        }

        $builder = $this->db->table('receivings_items');
        $builder->select([
            'MAX(DATE(`receiving_time`)) AS receiving_date',
            'MAX(`receiving_time`) AS receiving_time',
            'receivings_items.receiving_id AS receiving_id',
            'MAX(`comment`) AS comment',
            'MAX(`item_location`) AS item_location',
            'MAX(`reference`) AS reference',
            'MAX(`payment_type`) AS payment_type',
            'MAX(`employee_id`) AS employee_id',
            'items.item_id AS item_id',
            'MAX(`' . $dbPrefix . 'receivings`.`supplier_id`) AS supplier_id',
            'MAX(`quantity_purchased`) AS quantity_purchased',
            'MAX(`' . $dbPrefix . 'receivings_items`.`receiving_quantity`) AS item_receiving_quantity',
            'MAX(`item_cost_price`) AS item_cost_price',
            'MAX(`item_unit_price`) AS item_unit_price',
            'MAX(`discount`) AS discount',
            'MAX(`discount_type`) AS discount_type',
            'receivings_items.line AS line',
            'MAX(`serialnumber`) AS serialnumber',
            'MAX(`' . $dbPrefix . 'receivings_items`.`description`) AS description',
            'MAX(COALESCE(unit_line_total, CASE WHEN `' . $dbPrefix . 'receivings_items`.`discount_type` = ' . PERCENT . ' THEN `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` * `discount` / 100 ELSE `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `discount` END)) AS subtotal',
            'MAX(COALESCE(unit_line_total, CASE WHEN `' . $dbPrefix . 'receivings_items`.`discount_type` = ' . PERCENT . ' THEN `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` * `discount` / 100 ELSE `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `discount` END)) AS total',
            'MAX(CASE WHEN unit_line_total IS NOT NULL THEN unit_line_total - item_cost_price * quantity_purchased * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` ELSE (CASE WHEN `' . $dbPrefix . 'receivings_items`.`discount_type` = ' . PERCENT . ' THEN `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` * `discount` / 100 ELSE `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - discount END) - (`item_cost_price` * `quantity_purchased`) END) AS profit',
            'MAX(`item_cost_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` ) AS cost',
        ]);
        $builder->join('receivings', 'receivings_items.receiving_id = receivings.receiving_id', 'inner');
        $builder->join('items', 'receivings_items.item_id = items.item_id', 'inner');
        $builder->where($where);
        $builder->groupBy(['receivings_items.receiving_id', 'items.item_id', 'receivings_items.line']);
        $selectQuery = $builder->getCompiledSelect();

        // QueryBuilder does not support creating temporary tables.
        $sql = 'CREATE TEMPORARY TABLE IF NOT EXISTS ' . $this->db->prefixTable('receivings_items_temp') .
            ' (INDEX(receiving_date), INDEX(receiving_time), INDEX(receiving_id)) AS (' . $selectQuery . ')';

        $this->db->query($sql);
    }
}
