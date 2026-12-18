<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class InventoryDeficitCosting extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'deficit_id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'sale_id' => ['type' => 'INT'],
            'item_id' => ['type' => 'INT'],
            'line' => ['type' => 'INT'],
            'location_id' => ['type' => 'INT'],
            'base_quantity' => ['type' => 'DECIMAL', 'constraint' => '15,3'],
            'saved_unit_cost' => ['type' => 'DECIMAL', 'constraint' => '19,4', 'null' => true],
            'recorded_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('deficit_id', true);
        $this->forge->addUniqueKey(['sale_id', 'item_id', 'line']);
        $this->forge->addKey(['location_id', 'deficit_id']);
        $this->forge->addForeignKey(['sale_id', 'item_id', 'line'], 'sales_items', ['sale_id', 'item_id', 'line'], 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('inventory_deficit_sales', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'entry_id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'deficit_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'invoice_line_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'reversal_of' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'base_quantity' => ['type' => 'DECIMAL', 'constraint' => '15,3'],
            'saved_unit_cost' => ['type' => 'DECIMAL', 'constraint' => '19,4'],
            'invoice_net_unit_cost' => ['type' => 'DECIMAL', 'constraint' => '19,4'],
            'cost_delta' => ['type' => 'DECIMAL', 'constraint' => '32,7'],
            'posting_date' => ['type' => 'DATE'],
            'recorded_at' => ['type' => 'DATETIME'],
            'employee_id' => ['type' => 'INT'],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 250],
            'request_key' => ['type' => 'CHAR', 'constraint' => 32],
            'request_signature' => ['type' => 'CHAR', 'constraint' => 64],
        ]);
        $this->forge->addKey('entry_id', true);
        $this->forge->addKey(['posting_date', 'entry_id']);
        $this->forge->addKey(['deficit_id', 'entry_id']);
        $this->forge->addKey(['invoice_line_id', 'entry_id']);
        $this->forge->addUniqueKey('request_key');
        $this->forge->addUniqueKey('reversal_of');
        $this->forge->addForeignKey('deficit_id', 'inventory_deficit_sales', 'deficit_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('invoice_line_id', 'quick_receipt_invoice_lines', 'invoice_line_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('inventory_cost_entries', false, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('inventory_cost_entries')->countAllResults() > 0
            || $this->db->table('inventory_deficit_sales')->countAllResults() > 0) {
            throw new RuntimeException('Inventory costing evidence exists; retain the schema.');
        }

        $this->forge->dropTable('inventory_cost_entries');
        $this->forge->dropTable('inventory_deficit_sales');
    }
}
