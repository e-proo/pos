<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateCustomerReceivables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'sale_id' => ['type' => 'INT'],
            'customer_id' => ['type' => 'INT'],
            'employee_id' => ['type' => 'INT'],
            'original_due' => ['type' => 'DECIMAL', 'constraint' => '15,2'],
            'opened_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('sale_id', true);
        $this->forge->addKey(['customer_id', 'opened_at']);
        $this->forge->addForeignKey('sale_id', 'sales', 'sale_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('customer_id', 'customers', 'person_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('customer_receivables', false, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('customer_receivables')->countAllResults() > 0) {
            throw new \RuntimeException('Cannot drop a nonempty receivables ledger.');
        }

        $this->forge->dropTable('customer_receivables');
    }
}
