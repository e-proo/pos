<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CustomerOpeningBalances extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'batch_key' => ['type' => 'CHAR', 'constraint' => 32],
            'employee_id' => ['type' => 'INT'],
            'recorded_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('batch_key', true);
        $this->forge->createTable('customer_opening_batches', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'opening_id' => ['type' => 'INT', 'auto_increment' => true],
            'batch_key' => ['type' => 'CHAR', 'constraint' => 32],
            'customer_id' => ['type' => 'INT'],
            'source_ref' => ['type' => 'VARCHAR', 'constraint' => 80],
            'original_due' => ['type' => 'DECIMAL', 'constraint' => '15,2'],
            'opened_at' => ['type' => 'DATETIME'],
            'due_date' => ['type' => 'DATE', 'null' => true],
        ]);
        $this->forge->addKey('opening_id', true);
        $this->forge->addUniqueKey(['customer_id', 'source_ref']);
        $this->forge->addForeignKey('customer_id', 'customers', 'person_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('batch_key', 'customer_opening_batches', 'batch_key', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('customer_opening_balances', true, ['ENGINE' => 'InnoDB']);

        $receipts = $this->db->protectIdentifiers($this->db->prefixTable('customer_collection_receipts'));
        $opening = $this->db->protectIdentifiers($this->db->prefixTable('customer_opening_balances'));
        $this->db->query("ALTER TABLE $receipts
            MODIFY sale_id INT NULL, MODIFY payment_id INT NULL, ADD opening_id INT NULL,
            ADD INDEX opening_received_idx (opening_id, received_at),
            ADD CONSTRAINT opening_receipt_fk FOREIGN KEY (opening_id)
                REFERENCES $opening (opening_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            ADD CONSTRAINT collection_one_source CHECK (
                (opening_id IS NULL AND sale_id IS NOT NULL AND payment_id IS NOT NULL)
                OR (opening_id IS NOT NULL AND sale_id IS NULL AND payment_id IS NULL))");
    }

    public function down(): void
    {
        if ($this->db->table('customer_opening_batches')->countAllResults() > 0) {
            throw new RuntimeException('Opening balances exist and must not be removed.');
        }
        $receipts = $this->db->protectIdentifiers($this->db->prefixTable('customer_collection_receipts'));
        $dropCheck = str_contains(strtolower($this->db->getVersion()), 'mariadb') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        $this->db->query("ALTER TABLE $receipts DROP FOREIGN KEY opening_receipt_fk,
            $dropCheck collection_one_source, DROP INDEX opening_received_idx, DROP opening_id,
            MODIFY sale_id INT NOT NULL, MODIFY payment_id INT NOT NULL");
        $this->forge->dropTable('customer_opening_balances');
        $this->forge->dropTable('customer_opening_batches');
    }
}
