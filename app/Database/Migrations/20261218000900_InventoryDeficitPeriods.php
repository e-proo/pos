<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class InventoryDeficitPeriods extends Migration
{
    public function up(): void
    {
        $periods = $this->name('inventory_deficit_periods');
        $stock = $this->name('item_quantities');
        $notes = $this->name('inventory_deficit_notes');
        $acks = $this->name('inventory_deficit_ack');
        $settings = $this->name('inventory_deficit_settings');
        $audit = $this->name('inventory_deficit_settings_audit');

        $this->runSql("CREATE TABLE $periods (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            item_id INT NOT NULL,
            location_id INT NOT NULL,
            started_at DATETIME(6) NULL,
            discovered_at DATETIME(6) NOT NULL,
            closed_at DATETIME(6) NULL,
            opening_quantity DECIMAL(15,3) NULL,
            closing_quantity DECIMAL(15,3) NULL,
            open_slot TINYINT GENERATED ALWAYS AS (IF(closed_at IS NULL,1,NULL)) STORED,
            UNIQUE KEY deficit_open_once (item_id, location_id, open_slot),
            KEY deficit_location_closed (location_id, closed_at, id)
        ) ENGINE=InnoDB");
        $this->runSql("CREATE TABLE $notes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            period_id BIGINT UNSIGNED NOT NULL,
            employee_id INT NOT NULL,
            reason VARCHAR(120) NOT NULL,
            note VARCHAR(1000) NOT NULL,
            recorded_at DATETIME(6) NOT NULL,
            KEY deficit_note_period (period_id, id),
            FOREIGN KEY (period_id) REFERENCES $periods (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB");
        $this->runSql("CREATE TABLE $acks (
            period_id BIGINT UNSIGNED NOT NULL,
            stage TINYINT UNSIGNED NOT NULL,
            employee_id INT NOT NULL,
            acknowledged_at DATETIME(6) NOT NULL,
            PRIMARY KEY (period_id, stage),
            FOREIGN KEY (period_id) REFERENCES $periods (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB");
        $this->runSql("CREATE TABLE $settings (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            due_minutes INT UNSIGNED NOT NULL,
            escalation_minutes INT UNSIGNED NOT NULL,
            revision INT UNSIGNED NOT NULL
        ) ENGINE=InnoDB");
        $this->runSql("INSERT INTO $settings VALUES (1,0,0,0)");
        $this->runSql("CREATE TABLE $audit (
            revision INT UNSIGNED NOT NULL PRIMARY KEY,
            employee_id INT NOT NULL,
            old_due_minutes INT UNSIGNED NOT NULL, old_escalation_minutes INT UNSIGNED NOT NULL,
            due_minutes INT UNSIGNED NOT NULL, escalation_minutes INT UNSIGNED NOT NULL,
            recorded_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB");

        // Migrate under maintenance, then establish crossing evidence before reopening writers.
        // Existing negative rows have a known discovery time, not an invented crossing.
        $this->runSql("INSERT INTO $periods (item_id,location_id,discovered_at)
            SELECT item_id,location_id,UTC_TIMESTAMP(6) FROM $stock WHERE quantity < 0");

        $open = "INSERT INTO $periods (item_id,location_id,started_at,discovered_at,opening_quantity)
            VALUES (NEW.item_id,NEW.location_id,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),NEW.quantity);";
        $close = "UPDATE $periods SET closed_at=UTC_TIMESTAMP(6), closing_quantity=NEW.quantity
            WHERE item_id=OLD.item_id AND location_id=OLD.location_id AND open_slot=1;";
        $closeRemoved = "UPDATE $periods SET closed_at=UTC_TIMESTAMP(6), closing_quantity=NULL
            WHERE item_id=OLD.item_id AND location_id=OLD.location_id AND open_slot=1;";
        $this->runSql('CREATE TRIGGER ' . $this->name('inventory_deficit_quantity_insert')
            . " AFTER INSERT ON $stock FOR EACH ROW BEGIN
                IF NEW.quantity < 0 THEN $open END IF;
            END");
        $this->runSql('CREATE TRIGGER ' . $this->name('inventory_deficit_quantity_update')
            . " AFTER UPDATE ON $stock FOR EACH ROW BEGIN
                IF NEW.item_id <> OLD.item_id OR NEW.location_id <> OLD.location_id THEN
                    IF OLD.quantity < 0 THEN $closeRemoved END IF;
                    IF NEW.quantity < 0 THEN $open END IF;
                ELSEIF OLD.quantity >= 0 AND NEW.quantity < 0 THEN $open
                ELSEIF OLD.quantity < 0 AND NEW.quantity >= 0 THEN $close
                END IF;
            END");
        $this->runSql('CREATE TRIGGER ' . $this->name('inventory_deficit_quantity_delete')
            . " AFTER DELETE ON $stock FOR EACH ROW BEGIN
                IF OLD.quantity < 0 THEN $closeRemoved END IF;
            END");
    }

    public function down(): void
    {
        if ($this->db->table('inventory_deficit_periods')->countAllResults() > 0
            || $this->db->table('inventory_deficit_settings_audit')->countAllResults() > 0) {
            throw new RuntimeException('Deficit history exists; retain the schema.');
        }

        foreach (['insert', 'update', 'delete'] as $operation) {
            $this->runSql('DROP TRIGGER ' . $this->name('inventory_deficit_quantity_' . $operation));
        }
        foreach (['inventory_deficit_ack', 'inventory_deficit_notes', 'inventory_deficit_periods',
            'inventory_deficit_settings_audit', 'inventory_deficit_settings'] as $table) {
            $this->forge->dropTable($table);
        }
    }

    private function name(string $name): string
    {
        return $this->db->escapeIdentifiers($this->db->prefixTable($name));
    }

    private function runSql(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            throw new RuntimeException('Failed to install or remove the inventory deficit schema.');
        }
    }
}
