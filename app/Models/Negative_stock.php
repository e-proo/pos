<?php

namespace App\Models;

use CodeIgniter\Model;

class Negative_stock extends Model
{
    protected $table = 'item_quantities';

    /**
     * One row per item and location. The caller supplies only authorized locations.
     *
     * @param list<int> $allowedLocationIds
     * @return list<array<string, mixed>>
     */
    public function page(array $allowedLocationIds, int $offset, int $limit): array
    {
        if ($allowedLocationIds === []) {
            return [];
        }

        return $this->builder()
            ->select('items.item_id, items.name, items.item_number, items.pack_name, item_quantities.location_id, item_quantities.quantity, stock_locations.location_name')
            ->join('items', 'items.item_id = item_quantities.item_id')
            ->join('stock_locations', 'stock_locations.location_id = item_quantities.location_id')
            ->whereIn('item_quantities.location_id', $allowedLocationIds)
            ->where('item_quantities.quantity <', '0')
            ->where('items.deleted', 0)
            ->where('items.stock_type', HAS_STOCK)
            ->where('stock_locations.deleted', 0)
            ->orderBy('items.name')
            ->orderBy('items.item_id')
            ->orderBy('item_quantities.location_id')
            ->limit($limit, $offset)
            ->get()
            ->getResultArray();
    }
}
