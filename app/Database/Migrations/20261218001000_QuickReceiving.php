<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class QuickReceiving extends Migration
{
    private const GRANT = 'quick_receiving_manage';

    public function up(): void
    {
        $id = ['type' => 'BIGINT', 'unsigned' => true];
        $date = ['type' => 'DATETIME'];
        $money = ['type' => 'DECIMAL', 'constraint' => '19,4'];
        $quantity = ['type' => 'DECIMAL', 'constraint' => '15,3'];
        $reference = ['type' => 'VARCHAR', 'constraint' => '80'];
        $this->forge->addField([
            'quick_receipt_id' => $id + ['auto_increment' => true],
            'supplier_id' => ['type' => 'INT'],
            'item_id' => ['type' => 'INT'],
            'location_id' => ['type' => 'INT'],
            'receiving_reference' => $reference,
            'units_received' => $quantity,
            'pack_factor' => $quantity,
            'base_quantity' => $quantity,
            'base_unit' => ['type' => 'VARCHAR', 'constraint' => '32'],
            'provisional_unit_cost' => $money + ['null' => true],
            'state' => ['type' => 'VARCHAR', 'constraint' => '12'],
            'effective_at' => $date,
            'recorded_at' => $date,
            'recorded_by' => ['type' => 'INT'],
            'authorised_at' => $date + ['null' => true],
            'authorised_by' => ['type' => 'INT', 'null' => true],
            'historical_reason' => ['type' => 'VARCHAR', 'constraint' => '250', 'null' => true],
            'movement_id' => ['type' => 'INT', 'null' => true],
            'reversed_at' => $date + ['null' => true],
            'reversed_by' => ['type' => 'INT', 'null' => true],
            'reversal_movement_id' => ['type' => 'INT', 'null' => true],
            'reversal_reason' => ['type' => 'VARCHAR', 'constraint' => '250', 'null' => true],
        ]);
        $this->forge->addKey('quick_receipt_id', true);
        $this->forge->addUniqueKey(['supplier_id', 'receiving_reference'], 'quick_receipt_supplier_reference');
        $this->forge->addKey(['location_id', 'quick_receipt_id']);
        $this->forge->addForeignKey('supplier_id', 'suppliers', 'person_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('item_id', 'items', 'item_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('location_id', 'stock_locations', 'location_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('quick_receipts', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'invoice_id' => $id + ['auto_increment' => true],
            'supplier_id' => ['type' => 'INT'],
            'invoice_reference' => $reference,
            'effective_at' => $date,
            'recorded_at' => $date,
            'recorded_by' => ['type' => 'INT'],
        ]);
        $this->forge->addKey('invoice_id', true);
        $this->forge->addUniqueKey(['supplier_id', 'invoice_reference'], 'quick_invoice_supplier_reference');
        $this->forge->addForeignKey('supplier_id', 'suppliers', 'person_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('quick_receipt_invoices', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'invoice_line_id' => $id + ['auto_increment' => true],
            'invoice_id' => $id,
            'quick_receipt_id' => $id,
            'base_quantity' => $quantity,
            'net_unit_price' => $money,
            'recorded_at' => $date,
            'recorded_by' => ['type' => 'INT'],
        ]);
        $this->forge->addKey('invoice_line_id', true);
        $this->forge->addUniqueKey(['invoice_id', 'quick_receipt_id'], 'quick_invoice_receipt_line');
        $this->forge->addKey('quick_receipt_id');
        $this->forge->addForeignKey('invoice_id', 'quick_receipt_invoices', 'invoice_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('quick_receipt_id', 'quick_receipts', 'quick_receipt_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('quick_receipt_invoice_lines', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'invoice_line_id' => $id,
            'reversed_at' => $date,
            'reversed_by' => ['type' => 'INT'],
            'reason' => ['type' => 'VARCHAR', 'constraint' => '250'],
            'credit_reference' => $reference,
        ]);
        $this->forge->addKey('invoice_line_id', true);
        $this->forge->addForeignKey('invoice_line_id', 'quick_receipt_invoice_lines', 'invoice_line_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('quick_invoice_line_reversals', false, ['ENGINE' => 'InnoDB']);

        if (!$this->db->table('permissions')->insert(['permission_id' => self::GRANT, 'module_id' => 'receivings'])) {
            throw new RuntimeException('Could not register quick receiving permission.');
        }
        if ($this->db->table('employees')->where('person_id', 1)->where('deleted', 0)->countAllResults() > 0
            && !$this->db->table('grants')->insert(['permission_id' => self::GRANT, 'person_id' => 1, 'menu_group' => '--'])) {
            throw new RuntimeException('Could not grant the default quick receiving permission.');
        }
    }

    public function down(): void
    {
        if ($this->db->table('quick_receipts')->countAllResults() > 0
            || $this->db->table('quick_receipt_invoice_lines')->countAllResults() > 0
            || $this->db->table('quick_receipt_invoices')->countAllResults() > 0) {
            throw new RuntimeException('Quick receiving records exist; retain the schema.');
        }
        $this->db->table('grants')->where('permission_id', self::GRANT)->delete();
        $this->db->table('permissions')->where('permission_id', self::GRANT)->delete();
        $this->forge->dropTable('quick_invoice_line_reversals');
        $this->forge->dropTable('quick_receipt_invoice_lines');
        $this->forge->dropTable('quick_receipt_invoices');
        $this->forge->dropTable('quick_receipts');
    }
}
