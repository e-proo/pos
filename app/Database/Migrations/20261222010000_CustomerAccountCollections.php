<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CustomerAccountCollections extends Migration
{
    public function up(): void
    {
        $table = $this->db->protectIdentifiers($this->db->prefixTable('customer_collection_receipts'));
        // The first allocation owns the public receipt number and the account snapshot.
        if (!$this->db->query("ALTER TABLE $table
            ADD parent_receipt_id INT NULL,
            ADD account_amount DECIMAL(15,2) NULL,
            ADD account_balance_after DECIMAL(24,2) NULL,
            ADD CONSTRAINT collection_parent FOREIGN KEY (parent_receipt_id) REFERENCES $table (receipt_id),
            ADD CONSTRAINT account_snapshot CHECK (
                (account_amount IS NULL AND account_balance_after IS NULL)
                OR (parent_receipt_id IS NULL AND account_amount IS NOT NULL AND account_amount >= amount
                    AND account_balance_after IS NOT NULL AND account_balance_after >= 0)
            )")) {
            throw new RuntimeException('Could not add account collection references.');
        }
    }

    public function down(): void
    {
        if ($this->db->table('customer_collection_receipts')->where('account_amount IS NOT NULL OR parent_receipt_id IS NOT NULL', null, false)->countAllResults()) {
            throw new RuntimeException('Cannot remove recorded customer account allocations.');
        }
        $table = $this->db->protectIdentifiers($this->db->prefixTable('customer_collection_receipts'));
        $drop = str_contains(strtolower($this->db->getVersion()), 'mariadb') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        if (!$this->db->query("ALTER TABLE $table DROP FOREIGN KEY collection_parent, $drop account_snapshot,
            DROP parent_receipt_id, DROP account_amount, DROP account_balance_after")) {
            throw new RuntimeException('Could not remove account collection references.');
        }
    }
}
