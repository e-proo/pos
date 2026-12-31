<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class ItemUnitLineSnapshots extends Migration
{
    public function up(): void
    {
        $fields = [
            'unit_label'     => ['type' => 'VARCHAR', 'constraint' => 48, 'null' => true],
            'unit_key'       => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true],
            'unit_base_code' => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true],
            'unit_revision'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ];
        $this->forge->addColumn('sales_items', $fields + [
            'unit_factor'      => ['type' => 'DECIMAL', 'constraint' => '15,3', 'null' => true],
            'unit_fixed_price' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true],
            'base_quantity'    => ['type' => 'DECIMAL', 'constraint' => '15,3', 'null' => true],
            'base_cost_price'  => ['type' => 'DECIMAL', 'constraint' => '19,4', 'null' => true],
        ]);
        $this->forge->addColumn('receivings_items', $fields + [
            'unit_purchase_price' => ['type' => 'DECIMAL', 'constraint' => '23,8', 'null' => true],
            'unit_line_total'     => ['type' => 'DECIMAL', 'constraint' => '19,4', 'null' => true],
        ]);
        if (!$this->forge->modifyColumn('receivings_items', ['item_unit_price' => ['type' => 'DECIMAL', 'constraint' => '23,8', 'null' => false]])) {
            throw new RuntimeException('Cannot preserve receiving-unit costs.');
        }
        $this->forge->addColumn('quick_receipts', $fields);
        $this->forge->addColumn('inventory_control_events', ['unit_count_json' => ['type' => 'TEXT', 'null' => true]]);
        $this->forge->addColumn('purchase_currency_invoice_lines', [
            'original_measure_price'    => ['type' => 'DECIMAL', 'constraint' => '23,8', 'null' => true],
            'original_measure_quantity' => ['type' => 'DECIMAL', 'constraint' => '15,3', 'null' => true],
            'original_measure_factor'   => ['type' => 'DECIMAL', 'constraint' => '15,3', 'null' => true],
        ]);
        // Existing monetary readers multiply price by sold measure; widening preserves
        // old values and prevents a small measured unit from losing its cost.
        if (!$this->forge->modifyColumn('sales_items', ['item_cost_price' => ['type' => 'DECIMAL', 'constraint' => '23,8', 'null' => false]])) {
            throw new RuntimeException('Cannot preserve exact sold-unit costs.');
        }
    }

    public function down(): void
    {
        foreach (['sales_items', 'receivings_items', 'quick_receipts'] as $table) {
            if ($this->db->table($table)->where('unit_key IS NOT NULL', null, false)->countAllResults()) {
                throw new RuntimeException('Historical unit snapshots must be preserved.');
            }
        }
        if ($this->db->table('inventory_control_events')->where('unit_count_json IS NOT NULL', null, false)->countAllResults()) {
            throw new RuntimeException('Historical counts must be preserved.');
        }
        $this->forge->dropColumn('inventory_control_events', 'unit_count_json');
        $this->forge->dropColumn('sales_items', ['unit_label', 'unit_key', 'unit_base_code', 'unit_revision', 'unit_factor', 'unit_fixed_price', 'base_quantity', 'base_cost_price']);
        $this->forge->dropColumn('receivings_items', ['unit_label', 'unit_key', 'unit_base_code', 'unit_revision', 'unit_purchase_price', 'unit_line_total']);
        $this->forge->dropColumn('quick_receipts', ['unit_label', 'unit_key', 'unit_base_code', 'unit_revision']);
        $this->forge->dropColumn('purchase_currency_invoice_lines', ['original_measure_price', 'original_measure_quantity', 'original_measure_factor']);
        // Keep the widened compatible cost column; do not truncate any historical decimals.
    }
}
