<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class InventorySaleFoundation extends Migration
{
    public function up(): void
    {
        $this->db->table('app_config')->insert(['key' => 'inventory_sale_policy', 'value' => 'warn']);
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'previous_mode' => ['type' => 'VARCHAR', 'constraint' => 10],
            'new_mode' => ['type' => 'VARCHAR', 'constraint' => 10],
            'employee_id' => ['type' => 'INT'],
            'changed_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('inventory_policy_changes', false, ['ENGINE' => 'InnoDB']);
        $this->forge->addColumn('sales', [
            'inventory_request_key' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
            'inventory_request_signature' => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
        ]);
        $this->forge->addUniqueKey('inventory_request_key', 'sales_inventory_request_unique');
        $this->forge->processIndexes('sales');
    }

    public function down(): void
    {
        if ($this->db->table('inventory_policy_changes')->countAllResults() > 0
            || $this->db->table('sales')->where('inventory_request_key IS NOT NULL', null, false)->countAllResults() > 0) {
            throw new RuntimeException('Inventory policy history or completed request evidence exists; retain the schema.');
        }

        $this->forge->dropColumn('sales', ['inventory_request_key', 'inventory_request_signature']);
        $this->forge->dropTable('inventory_policy_changes');
        $this->db->table('app_config')->delete(['key' => 'inventory_sale_policy']);
    }
}
