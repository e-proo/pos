<?php

namespace App\Database\Migrations;

use App\Models\InventoryScopedPolicy as Policy;
use CodeIgniter\Database\Migration;
use RuntimeException;

class InventoryScopedPolicy extends Migration
{
    public function up(): void
    {
        $scope = ['type' => 'VARCHAR', 'constraint' => 10];
        $target = ['type' => 'VARCHAR', 'constraint' => 255];
        $mode = ['type' => 'VARCHAR', 'constraint' => 10];
        $qty = ['type' => 'DECIMAL', 'constraint' => '15,3'];
        $id = ['type' => 'INT'];
        $time = ['type' => 'DATETIME'];
        $this->forge->addField([
            'scope' => $scope, 'target' => $target, 'mode' => $mode,
            'max_deficit' => $qty + ['null' => true], 'updated_by' => $id, 'updated_at' => $time,
        ]);
        $this->forge->addKey(['scope', 'target'], true);
        $this->forge->createTable('inventory_scoped_policy', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'event_id' => $id + ['auto_increment' => true],
            'scope' => $scope, 'target' => $target, 'actor_id' => $id, 'recorded_at' => $time,
            'previous_rule' => ['type' => 'TEXT'], 'new_rule' => ['type' => 'TEXT'],
        ]);
        $this->forge->addKey('event_id', true);
        $this->forge->addKey(['scope', 'target', 'event_id']);
        $this->forge->createTable('inventory_scoped_policy_events', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'sale_id' => $id, 'item_id' => $id, 'location_id' => $id, 'actor_id' => $id,
            'reason' => ['type' => 'VARCHAR', 'constraint' => 240],
            'mode' => $mode, 'policy_source' => $scope, 'available' => $qty,
            'required' => $qty, 'floor' => $qty, 'recorded_at' => $time,
        ]);
        $this->forge->addKey(['sale_id', 'item_id', 'location_id'], true);
        $this->forge->addForeignKey('sale_id', 'sales', 'sale_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('inventory_sale_exceptions', false, ['ENGINE' => 'InnoDB']);

        if (!$this->db->table('permissions')->insert(['permission_id' => Policy::EXCEPTION_PERMISSION, 'module_id' => 'sales'])
            || ($this->db->table('employees')->where(['person_id' => 1, 'deleted' => 0])->countAllResults() > 0
                && !$this->db->table('grants')->insert(['person_id' => 1, 'permission_id' => Policy::EXCEPTION_PERMISSION, 'menu_group' => '--']))) {
            throw new RuntimeException('Could not register stock exception permission.');
        }
    }

    public function down(): void
    {
        if ($this->db->table('inventory_scoped_policy_events')->countAllResults() > 0
            || $this->db->table('inventory_sale_exceptions')->countAllResults() > 0) {
            throw new RuntimeException('Retain the inventory policy and approval audit history.');
        }

        $this->db->table('grants')->where('permission_id', Policy::EXCEPTION_PERMISSION)->delete();
        $this->db->table('permissions')->where('permission_id', Policy::EXCEPTION_PERMISSION)->delete();
        $this->forge->dropTable('inventory_sale_exceptions');
        $this->forge->dropTable('inventory_scoped_policy_events');
        $this->forge->dropTable('inventory_scoped_policy');
    }
}
