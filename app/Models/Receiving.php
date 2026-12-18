<?php

namespace App\Models;

use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use ReflectionException;
use RuntimeException;
use Throwable;

/**
 * Receiving class
 */
class Receiving extends Model
{
    protected $table = 'receivings';
    protected $primaryKey = 'receiving_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes = false;
    protected $allowedFields = [
        'receiving_time',
        'supplier_id',
        'employee_id',
        'comment',
        'receiving_id',
        'payment_type',
        'reference',
        'request_key'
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

            if (count($pieces) == 2 && preg_match('/(RECV|KIT)/', $pieces[0])) {
                return $this->exists($pieces[1]);
            } else {
                return $this->get_receiving_by_reference($receipt_receiving_id)->getNumRows() > 0;
            }
        }

        return false;
    }

    public function exists(int $receivingId): bool
    {
        $builder = $this->db->table('receivings');
        $builder->where('receiving_id', $receivingId);

        return ($builder->get()->getNumRows() == 1);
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
    public function save_value(array $items, int $supplier_id, int $employeeId, string $comment, string $reference, ?string $payment_type, int $receivingId = NEW_ENTRY, ?string $requestKey = null, bool $updateAverage = true): int
    {
        $attribute = model(Attribute::class);
        $inventory = model('Inventory');
        $item = model(Item::class);
        $itemQuantity = model(Item_quantity::class);
        $supplier = model(Supplier::class);

        if (count($items) == 0) {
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
        ];

        if (!$this->db->transBegin()) {
            return NEW_ENTRY;
        }

        try {
            if (!$this->db->table('receivings')->insert($receivings_data)) {
                throw new RuntimeException('Unable to store receiving header.');
            }
            $receivingId = (int) $this->db->insertID();
            $config = config(OSPOS::class)->settings;

            // Consistent lock order across receipts with several items/locations.
            uasort($items, static fn (array $a, array $b): int => [(int) $a['item_id'], (int) $a['item_location'], (int) $a['line']]
                <=> [(int) $b['item_id'], (int) $b['item_location'], (int) $b['line']]);

            // Acquire catalogue locks before any quantity locks, as in sale completion.
            foreach (array_unique(array_column($items, 'item_id')) as $itemId) {
                if ($item->lockInventoryItem((int) $itemId, true) === null) {
                    throw new RuntimeException('Receiving item no longer exists.');
                }
            }

            foreach ($items as $itemData) {
                $itemId = (int) $itemData['item_id'];
                $locationId = (int) $itemData['item_location'];
                $oldCost = $item->lockInventoryItem($itemId, true);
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
                $delta = self::stockDelta($line);
                if (!$this->db->table('receivings_items')->insert($line)
                    || ($updateAverage && (float) $oldCost !== (float) $itemData['price']
                        && !empty($config['receiving_calculate_average_price'])
                        && !$item->change_cost_price($itemId, $delta, (float) $itemData['price'], (float) $oldCost))
                    || !$itemQuantity->changeQuantity($itemId, $locationId, $delta)
                    || !$inventory->insert([
                        'trans_date'      => date('Y-m-d H:i:s'),
                        'trans_items'     => $itemId,
                        'trans_user'      => $employeeId,
                        'trans_location'  => $locationId,
                        'trans_comment'   => 'RECV ' . $receivingId,
                        'trans_inventory' => $delta,
                    ], false)) {
                    throw new RuntimeException('Unable to store receiving item and inventory movement.');
                }
                $attribute->copy_attribute_links($itemId, 'receiving_id', $receivingId);
            }

            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Unable to commit receiving.');
            }

            return $receivingId;
        } catch (Throwable $error) {
            $this->db->transRollback();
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

    private static function stockDelta(array $item): float
    {
        // A legacy zero factor means a single base unit per purchased unit.
        $factor = (float) $item['receiving_quantity'];

        return round((float) $item['quantity_purchased'] * ($factor === 0.0 ? 1.0 : $factor), 3);
    }

    public function delete_list(array $receiving_ids, int $employeeId, bool $updateInventory = true): bool
    {
        if (!$this->db->transBegin()) {
            return false;
        }

        try {
            $ids = array_unique(array_map('intval', $receiving_ids));
            sort($ids);
            foreach ($ids as $receivingId) {
                if (!$this->reverseWithinTransaction($receivingId, $employeeId, $updateInventory)) {
                    throw new RuntimeException('Unable to reverse receiving.');
                }
            }

            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Unable to commit receiving reversal.');
            }

            return true;
        } catch (Throwable $error) {
            $this->db->transRollback();
            log_message('error', 'Receiving reversal failed: {error}', ['error' => $error->getMessage()]);

            return false;
        }
    }

    public function delete_value(int $receivingId, int $employeeId, bool $updateInventory = true): bool
    {
        return $this->delete_list([$receivingId], $employeeId, $updateInventory);
    }

    private function reverseWithinTransaction(int $receivingId, int $employeeId, bool $updateInventory): bool
    {
        $query = $this->db->table('receivings')->select('receiving_id')->where('receiving_id', $receivingId)
            ->getCompiledSelect();
        $row = $this->db->query($query . ' FOR UPDATE')->getRowArray();
        if ($row === null) {
            return true; // Already reversed; no movement to repeat.
        }

        if ($updateInventory) {
            $items = $this->db->table('receivings_items')->where('receiving_id', $receivingId)
                ->orderBy('item_id')->orderBy('item_location')->orderBy('line')->get()->getResultArray();
            $inventory = model(Inventory::class);
            $itemQuantity = model(Item_quantity::class);

            foreach ($items as $itemData) {
                $itemId = (int) $itemData['item_id'];
                $locationId = (int) $itemData['item_location'];
                $delta = -self::stockDelta($itemData);

                if (!$itemQuantity->changeQuantity($itemId, $locationId, $delta)
                    || !$inventory->insert([
                        'trans_date'      => date('Y-m-d H:i:s'),
                        'trans_items'     => $itemId,
                        'trans_user'      => $employeeId,
                        'trans_location'  => $locationId,
                        'trans_comment'   => 'Deleting receiving ' . $receivingId,
                        'trans_inventory' => $delta,
                    ], false)) {
                    return false;
                }
            }
        }

        return $this->db->table('receivings_items')->where('receiving_id', $receivingId)->delete()
            && $this->db->table('receivings')->where('receiving_id', $receivingId)->delete();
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
            lang('Sales.cash') => lang('Sales.cash'),
            lang('Sales.check') => lang('Sales.check'),
            lang('Sales.debit') => lang('Sales.debit'),
            lang('Sales.credit') => lang('Sales.credit'),
            lang('Sales.due') => lang('Sales.due'),
            lang('Sales.bank_transfer') => lang('Sales.bank_transfer'),
            lang('Sales.wallet') => lang('Sales.wallet')
        ];
    }

    /**
     * Create a temp table that allows us to do easy report/receiving queries
     */
    public function create_temp_table(array $inputs): void
    {
        $config = config(OSPOS::class)->settings;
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
            'MAX(CASE WHEN `' . $dbPrefix . 'receivings_items`.`discount_type` = ' . PERCENT . ' THEN `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` * `discount` / 100 ELSE `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `discount` END) AS subtotal',
            'MAX(CASE WHEN `' . $dbPrefix . 'receivings_items`.`discount_type` = ' . PERCENT . ' THEN `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` * `discount` / 100 ELSE `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `discount` END) AS total',
            'MAX((CASE WHEN `' . $dbPrefix . 'receivings_items`.`discount_type` = ' . PERCENT . ' THEN `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` * `discount` / 100 ELSE `item_unit_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` - discount END) - (`item_cost_price` * `quantity_purchased`)) AS profit',
            'MAX(`item_cost_price` * `quantity_purchased` * `' . $dbPrefix . 'receivings_items`.`receiving_quantity` ) AS cost'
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
