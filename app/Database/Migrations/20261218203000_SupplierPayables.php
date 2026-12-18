<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Models\SupplierPayable;
use CodeIgniter\Database\Migration;
use RuntimeException;

class SupplierPayables extends Migration
{
    public function up(): void
    {
        $id = ['type' => 'BIGINT', 'unsigned' => true];
        $request = ['type' => 'CHAR', 'constraint' => 64];
        $employee = ['type' => 'INT'];
        $date = ['type' => 'DATE'];
        $datetime = ['type' => 'DATETIME'];
        $decimal = ['type' => 'DECIMAL', 'constraint' => '19,4'];
        $this->forge->addField([
            'invoice_id' => $id, 'due_date' => $date + ['null' => true],
            'recorded_at' => $datetime, 'employee_id' => $employee,
            'request_key' => $request, 'request_signature' => $request,
        ]);
        $this->forge->addKey('invoice_id', true);
        $this->forge->addForeignKey('invoice_id', 'purchase_currency_invoices', 'invoice_id', 'RESTRICT', 'RESTRICT', 'supplier_terms_invoice');
        $this->forge->addForeignKey('employee_id', 'employees', 'person_id', 'RESTRICT', 'RESTRICT', 'supplier_terms_employee');
        $this->forge->createTable('purchase_supplier_terms', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'payment_id' => $id + ['auto_increment' => true],
            'invoice_id' => $id, 'payment_date' => $date, 'invoice_amount' => $decimal,
            'payment_currency' => ['type' => 'CHAR', 'constraint' => 3],
            'payment_amount' => $decimal, 'actual_yer_amount' => $decimal, 'historical_yer_amount' => $decimal,
            'payment_method' => ['type' => 'VARCHAR', 'constraint' => 8],
            'cash_up_id' => ['type' => 'INT', 'null' => true],
            'employee_id' => $employee, 'recorded_at' => $datetime,
            'reference' => ['type' => 'VARCHAR', 'constraint' => 160],
            'request_key' => $request, 'request_signature' => $request,
            'reversal_of_id' => $id + ['null' => true],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 250],
        ]);
        $this->forge->addKey('payment_id', true);
        $this->forge->addUniqueKey(['invoice_id', 'request_key'], 'supplier_payment_request');
        $this->forge->addUniqueKey('reversal_of_id', 'supplier_payment_reverse_once');
        $this->forge->addKey('payment_date', false, false, 'supplier_payment_date');
        $this->forge->addForeignKey('invoice_id', 'purchase_currency_invoices', 'invoice_id', 'RESTRICT', 'RESTRICT', 'supplier_payment_invoice');
        $this->forge->addForeignKey('cash_up_id', 'cash_up', 'cashup_id', 'RESTRICT', 'RESTRICT', 'supplier_payment_drawer');
        $this->forge->addForeignKey('employee_id', 'employees', 'person_id', 'RESTRICT', 'RESTRICT', 'supplier_payment_employee');
        $this->forge->addForeignKey('reversal_of_id', 'purchase_supplier_payments', 'payment_id', 'RESTRICT', 'RESTRICT', 'supplier_payment_original');
        $this->forge->createTable('purchase_supplier_payments', false, ['ENGINE' => 'InnoDB']);

        if (!$this->db->table('permissions')->insert(['permission_id' => SupplierPayable::PERMISSION, 'module_id' => 'receivings'])) {
            throw new RuntimeException('Could not register supplier payments permission.');
        }
    }

    public function down(): void
    {
        if ($this->db->table('purchase_supplier_terms')->countAllResults() > 0
            || $this->db->table('purchase_supplier_payments')->countAllResults() > 0) {
            throw new RuntimeException('Refusing to remove supplier accounting history.');
        }
        $this->db->table('grants')->where('permission_id', SupplierPayable::PERMISSION)->delete();
        $this->db->table('permissions')->where('permission_id', SupplierPayable::PERMISSION)->delete();
        $this->forge->dropTable('purchase_supplier_payments');
        $this->forge->dropTable('purchase_supplier_terms');
    }
}
