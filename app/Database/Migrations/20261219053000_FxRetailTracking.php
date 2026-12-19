<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class FxRetailTracking extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'item_id' => ['type' => 'INT'],
            'line_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 32],
        ]);
        $this->forge->addKey('item_id', true);
        $this->forge->addForeignKey('line_id', 'purchase_currency_invoice_lines', 'line_id', 'RESTRICT', 'RESTRICT', 'fx_retail_attention_line_fk');
        $this->forge->createTable('fx_retail_attention', false, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('fx_retail_attention')->countAllResults() > 0) {
            throw new RuntimeException('Resolve pending cost-source reviews before removing the review table.');
        }

        $this->forge->dropTable('fx_retail_attention');
    }
}
