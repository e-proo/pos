<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CustomerCollectionReceipts extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'receipt_id' => ['type' => 'INT', 'auto_increment' => true],
            'request_key' => ['type' => 'CHAR', 'constraint' => 36],
            'sale_id' => ['type' => 'INT'],
            'payment_id' => ['type' => 'INT'],
            'employee_id' => ['type' => 'INT'],
            'amount' => ['type' => 'DECIMAL', 'constraint' => '15,2'],
            'balance_after' => ['type' => 'DECIMAL', 'constraint' => '15,2'],
            'received_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('receipt_id', true);
        $this->forge->addUniqueKey('request_key');
        $this->forge->addUniqueKey('payment_id');
        $this->forge->addKey(['sale_id', 'received_at']);
        $this->forge->addForeignKey('sale_id', 'customer_receivables', 'sale_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('payment_id', 'sales_payments', 'payment_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('customer_collection_receipts', false, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('customer_collection_receipts')->countAllResults() > 0) {
            throw new \RuntimeException('Collection receipts exist and must not be removed.');
        }
        $this->forge->dropTable('customer_collection_receipts');
    }
}
