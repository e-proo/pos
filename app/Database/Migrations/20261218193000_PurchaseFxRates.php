<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Models\PurchaseFxRate;
use CodeIgniter\Database\Migration;
use RuntimeException;

class PurchaseFxRates extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'rate_id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'currency_code' => ['type' => 'CHAR', 'constraint' => 3],
            'yer_per_unit' => ['type' => 'DECIMAL', 'constraint' => '20,8'],
            'effective_at' => ['type' => 'DATETIME'],
            'recorded_at' => ['type' => 'DATETIME'],
            'source_reference' => ['type' => 'VARCHAR', 'constraint' => 160],
            'recorded_by' => ['type' => 'INT'],
            'request_key' => ['type' => 'CHAR', 'constraint' => 64],
            'request_signature' => ['type' => 'CHAR', 'constraint' => 64],
        ]);
        $this->forge->addKey('rate_id', true);
        $this->forge->addUniqueKey('request_key', 'purchase_fx_rate_request');
        $this->forge->addKey(['currency_code', 'effective_at', 'rate_id'], false, false, 'purchase_fx_rate_effective');
        $this->forge->addForeignKey('recorded_by', 'employees', 'person_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('purchase_fx_rates', false, ['ENGINE' => 'InnoDB']);

        // Keep the permission opt-in: no employee receives broader authority on upgrade.
        if (!$this->db->table('permissions')->insert(['permission_id' => PurchaseFxRate::PERMISSION, 'module_id' => 'receivings'])) {
            throw new RuntimeException('Could not register purchase FX permission.');
        }
    }

    public function down(): void
    {
        if ($this->db->table('purchase_fx_rates')->countAllResults() > 0) {
            throw new RuntimeException('Refusing to remove recorded purchase FX history.');
        }
        $this->db->table('grants')->where('permission_id', PurchaseFxRate::PERMISSION)->delete();
        $this->db->table('permissions')->where('permission_id', PurchaseFxRate::PERMISSION)->delete();
        $this->forge->dropTable('purchase_fx_rates');
    }
}
