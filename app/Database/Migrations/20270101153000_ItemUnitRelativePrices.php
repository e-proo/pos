<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class ItemUnitRelativePrices extends Migration
{
    public function up(): void
    {
        $field = ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true];
        if (!$this->forge->addColumn('pos_item_unit_options', ['sale_price_base' => $field])
            || !$this->forge->addColumn('sales_items', ['unit_price_base' => $field])) {
            throw new RuntimeException('Cannot add relative unit price anchors.');
        }
        $units = $this->db->prefixTable('pos_item_unit_options');
        $items = $this->db->prefixTable('items');
        if (!$this->db->query("UPDATE `{$units}` u JOIN `{$items}` i ON i.item_id = u.item_id
            SET u.sale_price_base = i.unit_price WHERE u.sale_price IS NOT NULL AND i.unit_price > 0")) {
            throw new RuntimeException('Cannot preserve existing package prices.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-upgrade backup instead of discarding unit-price anchors.');
    }
}
