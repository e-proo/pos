<?php

namespace App\Models;

use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Model;

/**
 * Inventory class
 *
 * @property employee employee
 *
 */
class Inventory extends Model
{
    protected $table = 'inventory';
    protected $primaryKey = 'trans_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes = false;
    protected $allowedFields = [
        'trans_items',
        'trans_user',
        'trans_date',
        'trans_effective_date',
        'trans_comment',
        'trans_inventory',
        'trans_location'
    ];

    public function update($comment = null, $inventory_data = null): bool
    {
        $builder = $this->db->table('inventory');
        $builder->where('trans_comment', $comment);

        return $builder->update($inventory_data);
    }

    /**
     * Retrieves inventory data given an item_id.
     */
    public function get_inventory_data_for_item(int $itemId, int|false $location_id = false): ResultInterface
    {
        $builder = $this->db->table('inventory');
        $builder->where('trans_items', $itemId);

        if ($location_id) {
            $builder->where('trans_location', $location_id);
        }

        $builder->orderBy('trans_date', 'desc');

        return $builder->get();
    }

    public function lastMovementsByStockRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $builder = $this->db->table('inventory')
            ->select('trans_items, trans_location')
            ->select('MAX(CASE WHEN trans_inventory > 0 THEN trans_date END) AS last_in', false)
            ->select('MAX(CASE WHEN trans_inventory < 0 THEN trans_date END) AS last_out', false)
            ->groupStart();
        foreach ($rows as $row) {
            $builder->orGroupStart()
                ->where('trans_items', (int) $row['item_id'])
                ->where('trans_location', (int) $row['location_id'])
                ->groupEnd();
        }
        $found = $builder->groupEnd()->groupBy(['trans_items', 'trans_location'])->get()->getResultArray();
        $byLocation = [];
        foreach ($found as $movement) {
            $byLocation[$movement['trans_items']][$movement['trans_location']] = $movement;
        }

        return $byLocation;
    }

    public function stockHistoryPage(int $itemId, int $locationId, int $offset, int $limit): array
    {
        return $this->db->table('inventory')
            ->select('trans_date, trans_comment, trans_inventory')
            ->where('trans_items', $itemId)
            ->where('trans_location', $locationId)
            ->orderBy('trans_date', 'DESC')
            ->orderBy('trans_id', 'DESC')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();
    }

    public function stockAsOf(int $itemId, int $locationId, string $date): array
    {
        $records = $this->db->table('inventory')->select(
            'COALESCE(trans_effective_date, DATE(trans_date)) AS effective_date, trans_date AS recorded_at, trans_comment, trans_inventory', false
        )->where('trans_items', $itemId)->where('trans_location', $locationId);
        $rows = $records->orderBy('trans_id', 'DESC')->limit(50)->get()->getResultArray();
        $totals = $this->db->table('inventory')
            ->select('COALESCE(SUM(trans_inventory), 0) AS all_movements', false)
            ->select('COALESCE(SUM(CASE WHEN COALESCE(trans_effective_date, DATE(trans_date)) <= '
                . $this->db->escape($date) . ' THEN trans_inventory ELSE 0 END), 0) AS as_of_balance', false)
            ->where('trans_items', $itemId)->where('trans_location', $locationId)->get()->getRowArray();
        $current = (string) model(Item_quantity::class)->get_item_quantity($itemId, $locationId)->quantity;

        return [
            'as_of' => $date,
            'ledger_balance' => $totals['as_of_balance'],
            'current_stock' => $current,
            'reconciled_current' => bccomp($current, $totals['all_movements'], 3) === 0,
            'recent_movements' => $rows,
        ];
    }

    public function getDateAdded(int $itemId): ?string
    {
        $result = $this->db->table('inventory')
            ->selectMin('trans_date', 'date_added')
            ->where('trans_items', $itemId)
            ->get()
            ->getRowArray();

        return $result['date_added'] ?? null;
    }

    public function getDatesAdded(array $itemIds): array
    {
        if (empty($itemIds)) {
            return [];
        }

        $results = $this->db->table('inventory')
            ->select('trans_items, MIN(trans_date) AS date_added')
            ->whereIn('trans_items', $itemIds)
            ->groupBy('trans_items')
            ->get()
            ->getResultArray();

        return array_column($results, 'date_added', 'trans_items');
    }

    /**
     * @param int $itemId ID number for the item to have quantity reset.
     * @return bool|int|string The row id of the inventory table on insert or false on failure
     */
    public function reset_quantity(int $itemId): bool|int|string
    {
        $inventorySums = $this->get_inventory_sum($itemId);
        foreach ($inventorySums as $inventorySum) {
            if ($inventorySum['sum'] > 0) {
                $employee = model(Employee::class);

                return $this->insert([
                    'trans_inventory' => -1 * $inventorySum['sum'],
                    'trans_items'     => $itemId,
                    'trans_location'  => $inventorySum['location_id'],
                    'trans_comment'   => lang('Items.is_deleted'),
                    'trans_user'      => $employee->get_logged_in_employee_info()->person_id
                ]);
            }
        }

        return true;
    }

    public function get_inventory_sum(int $itemId): array
    {
        $builder = $this->db->table('inventory');
        $builder->select('SUM(trans_inventory) AS sum, MAX(trans_location) AS location_id');
        $builder->where('trans_items', $itemId);
        $builder->groupBy('trans_location');

        return $builder->get()->getResultArray();
    }
}
