<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CustomerCollectionCorrections extends Migration
{
    public function up(): void
    {
        $table = $this->db->protectIdentifiers($this->db->prefixTable('customer_collection_receipts'));
        $drop = str_contains(strtolower($this->db->getVersion()), 'mariadb') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        // Signed allocations compensate, never rewrite, the original receipt.
        if (!$this->db->fieldExists('correction_scope','customer_collection_receipts')) $this->db->query("ALTER TABLE $table $drop account_snapshot,
            ADD correction_scope VARCHAR(12) NULL,
            ADD CONSTRAINT collection_signed_amount CHECK (
                (amount > 0 AND (correction_scope IS NULL OR correction_scope IN ('open','historical')))
                OR (amount < 0 AND correction_scope IS NOT NULL AND correction_scope IN ('open','historical','refund'))),
            ADD CONSTRAINT account_snapshot CHECK (
                (account_amount IS NULL AND account_balance_after IS NULL)
                OR (parent_receipt_id IS NULL AND account_amount IS NOT NULL
                    AND SIGN(account_amount) = SIGN(amount) AND ABS(account_amount) >= ABS(amount)
                    AND account_balance_after IS NOT NULL AND account_balance_after >= 0))");
        $this->forge->addField([
            'original_receipt_id' => ['type'=>'INT'],
            'reversal_receipt_id' => ['type'=>'INT'],
            'replacement_receipt_id' => ['type'=>'INT','null'=>true],
            'request_key' => ['type'=>'CHAR','constraint'=>36],
            'request_digest' => ['type'=>'CHAR','constraint'=>64],
            'employee_id' => ['type'=>'INT'],
            'mode' => ['type'=>'VARCHAR','constraint'=>12],
            'scope' => ['type'=>'VARCHAR','constraint'=>12],
            'reason' => ['type'=>'VARCHAR','constraint'=>240],
            'recorded_at' => ['type'=>'DATETIME'],
            'original_shift_id' => ['type'=>'BIGINT','unsigned'=>true,'null'=>true],
            'affected_shift_id' => ['type'=>'BIGINT','unsigned'=>true,'null'=>true],
        ]);
        $this->forge->addKey('original_receipt_id', true);
        $this->forge->addUniqueKey('request_key');
        $this->forge->addUniqueKey('reversal_receipt_id');
        $this->forge->addUniqueKey('replacement_receipt_id');
        foreach (['original_receipt_id','reversal_receipt_id','replacement_receipt_id'] as $id) {
            $this->forge->addForeignKey($id, 'customer_collection_receipts', 'receipt_id', 'RESTRICT', 'RESTRICT', 'coll_fix_' . $id);
        }
        $this->forge->addForeignKey('employee_id','employees','person_id','RESTRICT','RESTRICT','coll_fix_actor');
        foreach (['original_shift_id','affected_shift_id'] as $field) {
            $this->forge->addForeignKey($field,'pos_cash_shifts','id','RESTRICT','RESTRICT','coll_fix_'.$field);
        }
        $this->forge->createTable('customer_collection_corrections', true, ['ENGINE'=>'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('customer_collection_corrections')->countAllResults()) {
            throw new RuntimeException('Cannot remove posted collection corrections.');
        }
        $this->forge->dropTable('customer_collection_corrections');
        $table = $this->db->protectIdentifiers($this->db->prefixTable('customer_collection_receipts'));
        $drop = str_contains(strtolower($this->db->getVersion()), 'mariadb') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        $this->db->query("ALTER TABLE $table $drop collection_signed_amount, $drop account_snapshot, DROP correction_scope,
            ADD CONSTRAINT account_snapshot CHECK ((account_amount IS NULL AND account_balance_after IS NULL)
              OR (parent_receipt_id IS NULL AND account_amount IS NOT NULL AND account_amount >= amount
                AND account_balance_after IS NOT NULL AND account_balance_after >= 0))");
    }
}
