<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class LinkedReturnSettlements extends Migration
{
    public function up(): void
    {
        $columns = [
            'refund_channel' => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true],
            'refund_reference' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'review_hash' => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
        ];
        foreach ($columns as $name => $definition) {
            if (!$this->db->fieldExists($name, 'pos_linked_returns')) {
                $this->forge->addColumn('pos_linked_returns', [$name => $definition]);
            }
        }
        if (!$this->db->tableExists('pos_linked_return_lines')) {
            $this->forge->addField([
                'return_sale_id' => ['type' => 'INT'],
                'original_line' => ['type' => 'INT'],
                'returned_quantity' => ['type' => 'DECIMAL', 'constraint' => '15,3'],
            ]);
            $this->forge->addKey(['return_sale_id', 'original_line'], true);
            $this->forge->addForeignKey('return_sale_id', 'pos_linked_returns', 'return_sale_id', 'RESTRICT', 'RESTRICT', 'fk_pos_return_lines_header');
            $this->forge->createTable('pos_linked_return_lines', false, ['ENGINE' => 'InnoDB']);
        }
        $header = $this->db->protectIdentifiers('pos_linked_returns', true);
        $lines = $this->db->protectIdentifiers('pos_linked_return_lines', true);
        $this->db->query("INSERT INTO $lines (return_sale_id, original_line, returned_quantity) SELECT h.return_sale_id, h.original_line, h.returned_quantity FROM $header h
            WHERE NOT EXISTS (SELECT 1 FROM $lines l WHERE l.return_sale_id = h.return_sale_id)");
        $this->db->table('pos_linked_returns')->where('kind', 'cash_refund')->where('refund_channel', null)->update(['refund_channel' => 'cash']);
    }

    public function down(): void
    {
        // Old versions cannot interpret split or multi-line settlements.
        if ($this->db->table('pos_linked_returns')->countAllResults() > 0) {
            throw new \RuntimeException('Linked return settlement history must not be removed.');
        }
        $this->forge->dropTable('pos_linked_return_lines');
        $this->forge->dropColumn('pos_linked_returns', ['refund_channel', 'refund_reference', 'review_hash']);
    }
}
