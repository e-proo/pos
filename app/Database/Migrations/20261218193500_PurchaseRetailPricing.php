<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class PurchaseRetailPricing extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('items', [
            'fx_retail_revision' => ['type' => 'BIGINT', 'unsigned' => true, 'default' => 0],
            'fx_retail_managed' => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 0],
        ]);
        $this->forge->addColumn('sales_items', [
            'fx_catalog_exempt' => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 0],
            'fx_catalog_revision' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'fx_catalog_price' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true],
        ]);
        // Include ordinary item edits and imports, not just price batches, in the version history.
        $items = $this->db->prefixTable('items');
        $trigger = $this->db->prefixTable('fx_retail_revision_before_update');
        $this->db->query("CREATE TRIGGER `$trigger` BEFORE UPDATE ON `$items` FOR EACH ROW
            SET NEW.fx_retail_revision = OLD.fx_retail_revision + IF(NEW.unit_price <> OLD.unit_price, 1, 0)");
        $this->forge->addField([
            'setting_id' => ['type' => 'TINYINT', 'unsigned' => true],
            'rounding_step' => ['type' => 'TINYINT', 'unsigned' => true],
            'enabled' => ['type' => 'TINYINT', 'unsigned' => true],
            'revision' => ['type' => 'BIGINT', 'unsigned' => true],
        ]);
        $this->forge->addKey('setting_id', true);
        $this->forge->createTable('fx_retail_settings', false, ['ENGINE' => 'InnoDB']);
        $this->db->table('fx_retail_settings')->insert(['setting_id' => 1, 'rounding_step' => 100, 'enabled' => 1, 'revision' => 0]);
        $this->forge->addField([
            'item_id' => ['type' => 'INT'],
            'currency_code' => ['type' => 'CHAR', 'constraint' => 3],
            'source_cost' => ['type' => 'DECIMAL', 'constraint' => '20,8'],
            'source_reference' => ['type' => 'VARCHAR', 'constraint' => 160],
            'source_unit_label' => ['type' => 'VARCHAR', 'constraint' => 255],
            'source_unit_qty' => ['type' => 'DECIMAL', 'constraint' => '15,3'],
            'margin_kind' => ['type' => 'VARCHAR', 'constraint' => 12],
            'margin_target' => ['type' => 'DECIMAL', 'constraint' => '20,8'],
            'revision' => ['type' => 'BIGINT', 'unsigned' => true],
            'actor_id' => ['type' => 'INT'],
            'changed_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('item_id', true);
        $this->forge->createTable('fx_retail_sources', false, ['ENGINE' => 'InnoDB']);
        $this->forge->addField([
            'batch_id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'request_key' => ['type' => 'CHAR', 'constraint' => 64],
            'signature' => ['type' => 'CHAR', 'constraint' => 64],
            'actor_id' => ['type' => 'INT'],
            'recorded_at' => ['type' => 'DATETIME'],
            'reverses_batch_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 160, 'null' => true],
            'payload' => ['type' => 'LONGTEXT'],
        ]);
        $this->forge->addKey('batch_id', true);
        $this->forge->addUniqueKey('request_key');
        $this->forge->addUniqueKey('reverses_batch_id');
        $this->forge->createTable('fx_retail_batches', false, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        foreach (['fx_retail_batches', 'fx_retail_sources'] as $table) {
            if ($this->db->table($table)->countAllResults() > 0) {
                throw new RuntimeException('Refusing to remove retail pricing history. Disable publishing instead.');
            }
        }
        foreach (['fx_retail_batches', 'fx_retail_sources', 'fx_retail_settings'] as $table) {
            $this->forge->dropTable($table);
        }
        $trigger = $this->db->prefixTable('fx_retail_revision_before_update');
        $this->db->query("DROP TRIGGER `$trigger`");
        $this->forge->dropColumn('sales_items', ['fx_catalog_exempt', 'fx_catalog_revision', 'fx_catalog_price']);
        $this->forge->dropColumn('items', ['fx_retail_revision', 'fx_retail_managed']);
    }
}
