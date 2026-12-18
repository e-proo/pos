<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CustomerReceivableDueDates extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('customer_receivables', [
            'due_date' => ['type' => 'DATE', 'null' => true],
        ]);

        $this->forge->addField([
            'change_id' => ['type' => 'BIGINT', 'auto_increment' => true],
            'sale_id' => ['type' => 'INT'],
            'employee_id' => ['type' => 'INT'],
            'previous_due_date' => ['type' => 'DATE', 'null' => true],
            'new_due_date' => ['type' => 'DATE', 'null' => true],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 250],
            'changed_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('change_id', true);
        $this->forge->addKey(['sale_id', 'change_id']);
        $this->forge->addForeignKey('sale_id', 'customer_receivables', 'sale_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('customer_receivable_due_changes', false, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('customer_receivable_due_changes')->countAllResults() > 0
            || $this->db->table('customer_receivables')->where('due_date IS NOT NULL', null, false)->countAllResults() > 0) {
            throw new \RuntimeException('Cannot discard recorded receivable due dates.');
        }

        $this->forge->dropTable('customer_receivable_due_changes');
        $this->forge->dropColumn('customer_receivables', 'due_date');
    }
}
