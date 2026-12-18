<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class InventoryCorrections extends Migration
{
    public function up(): void
    {
        $date = ['type' => 'DATE', 'null' => true];
        $this->forge->addColumn('inventory', ['trans_effective_date' => $date]);
        $this->forge->addColumn('receivings', [
            'effective_date' => $date,
            'control_reason' => ['type' => 'VARCHAR', 'constraint' => 250, 'null' => true],
            'reverses_receiving_id' => ['type' => 'INT', 'null' => true],
        ]);
        $this->forge->addUniqueKey('reverses_receiving_id', 'receiving_one_reversal');
        $this->forge->processIndexes('receivings');
        $this->forge->addField(['id' => ['type' => 'INT'], 'open_from' => $date, 'closed_through' => $date]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('inventory_history_window', false, ['ENGINE' => 'InnoDB']);
        $this->db->table('inventory_history_window')->insert(['id' => 1]);
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'request_key' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
            'actor_id' => ['type' => 'INT'],
            'recorded_at' => ['type' => 'DATETIME'],
            'kind' => ['type' => 'VARCHAR', 'constraint' => 16],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 250],
            'item_id' => ['type' => 'INT', 'null' => true],
            'location_id' => ['type' => 'INT', 'null' => true],
            'before_value' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
            'after_value' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('request_key');
        $this->forge->createTable('inventory_control_events', false, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('inventory_control_events')->countAllResults() > 0
            || $this->db->table('receivings')->where('control_reason IS NOT NULL', null, false)->countAllResults() > 0
            || $this->db->table('inventory')->where('trans_effective_date IS NOT NULL', null, false)->countAllResults() > 0) {
            throw new RuntimeException('Preserve inventory corrections and historical dates before rollback.');
        }
        $this->forge->dropKey('receivings', 'receiving_one_reversal');
        $this->forge->dropColumn('receivings', ['effective_date', 'control_reason', 'reverses_receiving_id']);
        $this->forge->dropColumn('inventory', 'trans_effective_date');
        $this->forge->dropTable('inventory_control_events');
        $this->forge->dropTable('inventory_history_window');
    }
}
