<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class PosCashDrawerShifts extends Migration
{
    public function up(): void
    {
        $id = ['type' => 'BIGINT', 'unsigned' => true];
        $employee = ['type' => 'INT'];
        $date = ['type' => 'DATETIME'];
        $money = ['type' => 'DECIMAL', 'constraint' => '21,4'];
        $label = ['type' => 'VARCHAR', 'constraint' => 100];
        $note = ['type' => 'VARCHAR', 'constraint' => 240];
        $nullable = ['null' => true];
        $engine = ['ENGINE' => 'InnoDB'];

        $this->forge->addField(['id' => $id + ['auto_increment' => true], 'name' => $label,
            'employee_id' => $employee + $nullable]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('name', 'pos_drawer_name_unique');
        $this->forge->addUniqueKey('employee_id', 'pos_drawer_employee_unique');
        $this->forge->addForeignKey('employee_id', 'employees', 'person_id', 'RESTRICT', 'SET NULL', 'pos_drawer_employee');
        $this->forge->createTable('pos_cash_drawers', false, $engine);

        $this->forge->addField(['id' => ['type' => 'INT'], 'active' => ['type' => 'TINYINT', 'default' => 0], 'sale_drawer_id' => $id + $nullable,
            'withdraw_drawer_id' => $id + $nullable]);
        $this->forge->addKey('id', true);
        foreach (['sale', 'withdraw'] as $purpose) {
            $this->forge->addForeignKey($purpose . '_drawer_id', 'pos_cash_drawers', 'id', 'RESTRICT', 'RESTRICT', 'pos_drawer_setting_' . $purpose);
        }
        $this->forge->createTable('pos_cash_drawer_settings', false, $engine);
        if (!$this->db->table('pos_cash_drawer_settings')->insert(['id' => 1])) {
            throw new RuntimeException('Cannot initialize cash drawer settings.');
        }

        $this->forge->addField([
            'id' => $id + ['auto_increment' => true], 'drawer_id' => $id, 'open_drawer_id' => $id + $nullable,
            'drawer_name' => $label, 'assigned_employee_id' => $employee + $nullable,
            'opened_by_id' => $employee, 'closed_by_id' => $employee + $nullable,
            'opened_by' => $label, 'closed_by' => $label + $nullable,
            'opened_at' => $date, 'closed_at' => $date + $nullable,
            'opening_cash' => $money, 'expected_cash' => $money + $nullable, 'counted_cash' => $money + $nullable,
            'expected_bank' => $money + $nullable, 'counted_bank' => $money + $nullable,
            'expected_check' => $money + $nullable, 'counted_check' => $money + $nullable,
            'note' => $note + ['default' => ''], 'version' => $id + ['default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('open_drawer_id', 'pos_drawer_one_active_shift');
        $this->forge->addKey(['drawer_id', 'id']);
        $this->forge->addKey(['assigned_employee_id', 'id']);
        foreach (['drawer_id', 'open_drawer_id'] as $column) {
            $this->forge->addForeignKey($column, 'pos_cash_drawers', 'id', 'RESTRICT', 'RESTRICT', 'pos_shift_' . $column);
        }
        $this->forge->createTable('pos_cash_shifts', false, $engine);

        $this->forge->addField(['sale_id' => ['type' => 'INT'], 'shift_id' => $id]);
        $this->forge->addKey('sale_id', true);
        $this->forge->addForeignKey('sale_id', 'sales', 'sale_id', 'RESTRICT', 'RESTRICT', 'pos_shift_sale_origin');
        $this->forge->addForeignKey('shift_id', 'pos_cash_shifts', 'id', 'RESTRICT', 'RESTRICT', 'pos_shift_sale');
        $this->forge->createTable('pos_cash_shift_sales', false, $engine);

        $this->forge->addField([
            'id' => $id + ['auto_increment' => true], 'shift_id' => $id, 'actor_id' => $employee,
            'actor_name' => $label, 'occurred_at' => $date, 'amount' => $money,
            'kind' => ['type' => 'VARCHAR', 'constraint' => 32], 'channel' => ['type' => 'VARCHAR', 'constraint' => 8],
            'source_id' => $id + $nullable, 'operation_key' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
            'note' => $note + ['default' => ''],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['shift_id', 'id']);
        $this->forge->addUniqueKey(['kind', 'channel', 'source_id'], 'pos_shift_operation_source');
        $this->forge->addUniqueKey('operation_key', 'pos_shift_manual_request');
        $this->forge->addForeignKey('shift_id', 'pos_cash_shifts', 'id', 'RESTRICT', 'RESTRICT', 'pos_shift_movement');
        $this->forge->createTable('pos_cash_movements', false, $engine);
    }

    public function down(): void
    {
        if ($this->db->table('pos_cash_drawers')->countAllResults() > 0) {
            throw new RuntimeException('Refusing to remove configured drawers or their history.');
        }
        foreach (['pos_cash_movements', 'pos_cash_shift_sales', 'pos_cash_shifts', 'pos_cash_drawer_settings', 'pos_cash_drawers'] as $table) {
            $this->forge->dropTable($table);
        }
    }
}
