<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class PurchaseCurrencyInvoices extends Migration
{
    public function up(): void
    {
        if (!$this->forge->modifyColumn('receivings', ['reference' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true]])) {
            throw new RuntimeException('Could not extend supplier reference on the receiving register.');
        }
        $id = ['type' => 'BIGINT', 'unsigned' => true];
        $money = ['type' => 'DECIMAL', 'constraint' => '19,4'];
        $dateTime = ['type' => 'DATETIME'];
        $this->forge->addField([
            'invoice_id' => $id + ['auto_increment' => true],
            'supplier_id' => ['type' => 'INT'],
            'invoice_reference' => ['type' => 'VARCHAR', 'constraint' => 80],
            'invoice_date' => ['type' => 'DATE'],
            'currency_code' => ['type' => 'CHAR', 'constraint' => 3],
            'rate_id' => $id + ['null' => true],
            'request_hash' => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
            'yer_per_unit' => ['type' => 'DECIMAL', 'constraint' => '20,8'],
            'invoice_total' => $money,
            'historical_yer_total' => $money,
            'receiving_id' => ['type' => 'INT', 'null' => true],
            'quick_invoice_id' => $id + ['null' => true],
            'status' => ['type' => 'VARCHAR', 'constraint' => 12],
            'recorded_at' => $dateTime,
            'recorded_by' => ['type' => 'INT'],
            'posted_at' => $dateTime + ['null' => true],
            'voided_at' => $dateTime + ['null' => true],
            'voided_by' => ['type' => 'INT', 'null' => true],
            'void_reason' => ['type' => 'VARCHAR', 'constraint' => 250, 'null' => true],
            'void_credit_reference' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
        ]);
        $this->forge->addKey('invoice_id', true);
        $this->forge->addUniqueKey(['supplier_id', 'invoice_reference'], 'currency_invoice_supplier_ref');
        $this->forge->addUniqueKey('receiving_id');
        $this->forge->addUniqueKey('quick_invoice_id');
        $this->forge->addKey(['status', 'invoice_date', 'invoice_id']);
        $this->forge->addForeignKey('supplier_id', 'suppliers', 'person_id', 'RESTRICT', 'RESTRICT', 'fx_inv_supplier_fk');
        $this->forge->addForeignKey('rate_id', 'purchase_fx_rates', 'rate_id', 'RESTRICT', 'RESTRICT', 'fx_inv_rate_fk');
        $this->forge->addForeignKey('receiving_id', 'receivings', 'receiving_id', 'RESTRICT', 'RESTRICT', 'fx_inv_receiving_fk');
        $this->forge->addForeignKey('quick_invoice_id', 'quick_receipt_invoices', 'invoice_id', 'RESTRICT', 'RESTRICT', 'fx_inv_quick_fk');
        $this->forge->createTable('purchase_currency_invoices', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'line_id' => $id + ['auto_increment' => true],
            'invoice_id' => $id,
            'receipt_line' => ['type' => 'INT', 'null' => true],
            'quick_invoice_line_id' => $id + ['null' => true],
            'item_id' => ['type' => 'INT'],
            'location_id' => ['type' => 'INT'],
            'base_quantity' => ['type' => 'DECIMAL', 'constraint' => '15,3'],
            'original_unit_price' => ['type' => 'DECIMAL', 'constraint' => '23,8'],
            'discount_type' => ['type' => 'VARCHAR', 'constraint' => 5],
            'discount_value' => $money,
            'allocated_charges' => $money,
            'original_line_total' => $money,
            'historical_yer_total' => $money,
            'historical_yer_unit_cost' => $money,
        ]);
        $this->forge->addKey('line_id', true);
        $this->forge->addUniqueKey(['invoice_id', 'receipt_line'], 'currency_invoice_receipt_line');
        $this->forge->addUniqueKey('quick_invoice_line_id');
        $this->forge->addForeignKey('invoice_id', 'purchase_currency_invoices', 'invoice_id', 'RESTRICT', 'RESTRICT', 'fx_line_invoice_fk');
        $this->forge->addForeignKey('quick_invoice_line_id', 'quick_receipt_invoice_lines', 'invoice_line_id', 'RESTRICT', 'RESTRICT', 'fx_line_quick_fk');
        $this->forge->createTable('purchase_currency_invoice_lines', false, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('purchase_currency_invoices')->countAllResults() > 0) {
            throw new RuntimeException('Refusing to remove recorded supplier invoice history.');
        }
        if ($this->db->table('receivings')->where('CHAR_LENGTH(reference) >', 32)->countAllResults() > 0) {
            throw new RuntimeException('Refusing to truncate recorded receiving references.');
        }
        $this->forge->dropTable('purchase_currency_invoice_lines');
        $this->forge->dropTable('purchase_currency_invoices');
        $this->forge->modifyColumn('receivings', ['reference' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true]]);
    }
}
