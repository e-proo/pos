<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class ItemUnitProfiles extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'item_id'      => ['type' => 'INT'],
            'base_code'    => ['type' => 'VARCHAR', 'constraint' => 12],
            'purchase_key' => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'base'],
            'revision'     => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
        ]);
        $this->forge->addKey('item_id', true);
        $this->forge->addForeignKey('item_id', 'items', 'item_id', 'RESTRICT', 'CASCADE', 'item_unit_profile_fk');
        $this->forge->createTable('pos_item_unit_profiles', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'item_id'    => ['type' => 'INT'],
            'unit_key'   => ['type' => 'VARCHAR', 'constraint' => 12],
            'label'      => ['type' => 'VARCHAR', 'constraint' => 48],
            'factor'     => ['type' => 'DECIMAL', 'constraint' => '15,3'],
            'sale_price' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true],
            'barcode'    => ['type' => 'VARCHAR', 'constraint' => 128, 'null' => true],
        ]);
        $this->forge->addKey(['item_id', 'unit_key'], true);
        $this->forge->addUniqueKey('barcode', 'pos_item_unit_barcode_uq');
        $this->forge->addForeignKey('item_id', 'pos_item_unit_profiles', 'item_id', 'RESTRICT', 'CASCADE', 'item_unit_option_fk');
        $this->forge->createTable('pos_item_unit_options', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('pos_item_unit_profiles')->countAllResults() !== 0) {
            throw new RuntimeException('Configured item units must be preserved; restore the previous backup instead.');
        }
        $this->forge->dropTable('pos_item_unit_options', true);
        $this->forge->dropTable('pos_item_unit_profiles', true);
    }
}
