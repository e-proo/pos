<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class ItemUnitAnchorTables extends Migration
{
    public function up(): void
    {
        // Keep the preceding migration intact for existing development
        // installations. Move its anchors into side tables before removing
        // only its two columns, restoring the published prior table shape.
        $this->forge->addField([
            'item_id'         => ['type' => 'INT'],
            'unit_key'        => ['type' => 'VARCHAR', 'constraint' => 12],
            'sale_price_base' => ['type' => 'DECIMAL', 'constraint' => '15,2'],
        ]);
        $this->forge->addKey(['item_id', 'unit_key'], true);
        $this->forge->addForeignKey(['item_id', 'unit_key'], 'pos_item_unit_options', ['item_id', 'unit_key'], 'RESTRICT', 'CASCADE', 'pos_unit_price_anchor_fk');
        if (!$this->forge->createTable('pos_item_unit_price_anchors', false, ['ENGINE' => 'InnoDB'])) {
            throw new RuntimeException('Cannot create relative unit price anchors.');
        }

        $this->forge->addField([
            'sale_id'         => ['type' => 'INT'],
            'item_id'         => ['type' => 'INT'],
            'line'            => ['type' => 'INT'],
            'unit_price_base' => ['type' => 'DECIMAL', 'constraint' => '15,2'],
        ]);
        $this->forge->addKey(['sale_id', 'item_id', 'line'], true);
        $this->forge->addForeignKey(['sale_id', 'item_id', 'line'], 'sales_items', ['sale_id', 'item_id', 'line'], 'RESTRICT', 'CASCADE', 'pos_sale_unit_price_anchor_fk');
        if (!$this->forge->createTable('pos_sale_unit_price_anchors', false, ['ENGINE' => 'InnoDB'])) {
            throw new RuntimeException('Cannot create historical unit price anchors.');
        }

        $units   = $this->db->prefixTable('pos_item_unit_options');
        $anchors = $this->db->prefixTable('pos_item_unit_price_anchors');
        $sales   = $this->db->prefixTable('sales_items');
        $history = $this->db->prefixTable('pos_sale_unit_price_anchors');
        if (!$this->db->query("INSERT INTO `{$anchors}` (item_id, unit_key, sale_price_base)
            SELECT item_id, unit_key, sale_price_base FROM `{$units}` WHERE sale_price_base IS NOT NULL")
            || !$this->db->query("INSERT INTO `{$history}` (sale_id, item_id, line, unit_price_base)
            SELECT sale_id, item_id, line, unit_price_base FROM `{$sales}` WHERE unit_price_base IS NOT NULL")) {
            throw new RuntimeException('Cannot transfer existing package price anchors.');
        }

        // Validate both transfers by exact row identity and value before DDL.
        // The new foreign keys also prevent orphan anchor rows.
        $unitMismatch = $this->db->query("SELECT COUNT(*) AS n FROM `{$units}` u LEFT JOIN `{$anchors}` a
            ON a.item_id = u.item_id AND a.unit_key = u.unit_key WHERE NOT (u.sale_price_base <=> a.sale_price_base)")->getRowArray();
        $saleMismatch = $this->db->query("SELECT COUNT(*) AS n FROM `{$sales}` s LEFT JOIN `{$history}` h
            ON h.sale_id = s.sale_id AND h.item_id = s.item_id AND h.line = s.line
            WHERE NOT (s.unit_price_base <=> h.unit_price_base)")->getRowArray();
        if ((int) $unitMismatch['n'] !== 0 || (int) $saleMismatch['n'] !== 0) {
            throw new RuntimeException('Relative price anchor transfer does not reconcile.');
        }

        if (!$this->forge->dropColumn('pos_item_unit_options', 'sale_price_base')
            || !$this->forge->dropColumn('sales_items', 'unit_price_base')) {
            throw new RuntimeException('Cannot restore published base table shape.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-upgrade backup instead of discarding unit-price anchors.');
    }
}
