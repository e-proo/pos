<?php

namespace App\Models\Reports;

use App\Models\Item;
use App\Models\ItemUnitProfile;

/**
 * @property Item item
 */
class Inventory_low extends Report
{
    /**
     * @return list<array>
     */
    public function getDataColumns(): array
    {
        return [
            ['item_name' => lang('Reports.item_name')],
            ['item_number' => lang('Reports.item_number')],
            ['quantity' => lang('Reports.quantity')],
            ['reorder_level' => lang('Reports.reorder_level')],
            ['location_name' => lang('Reports.stock_location')],
        ];
    }

    public function getData(array $inputs): array
    {
        $item  = model(Item::class);
        $query = $this->db->query('SELECT ' . $item->get_item_name('name') . ',
            items.item_id, items.receiving_quantity, items.item_number,
            item_quantities.quantity,
            items.reorder_level,
            stock_locations.location_name
            FROM ' . $this->db->prefixTable('items') . ' AS items
            JOIN ' . $this->db->prefixTable('item_quantities') . ' AS item_quantities ON items.item_id = item_quantities.item_id
            JOIN ' . $this->db->prefixTable('stock_locations') . ' AS stock_locations ON item_quantities.location_id = stock_locations.location_id
            WHERE items.deleted = 0
            AND items.stock_type = 0
            AND item_quantities.quantity <= items.reorder_level
            AND stock_locations.deleted = 0
            ORDER BY items.name');

        if (!$query) {
            return [];
        }
        $rows     = $query->getResultArray();
        $profiles = model(ItemUnitProfile::class)->forItems(array_column($rows, 'item_id'));

        foreach ($rows as &$row) {
            $row['quantity_display'] = ItemUnitProfile::displayQuantity((string) $row['quantity'], $profiles[(int) $row['item_id']] ?? null, (string) $row['receiving_quantity']);
        }
        unset($row);

        return $rows;
    }

    public function getSummaryData(array $inputs): array
    {
        return [];
    }
}
