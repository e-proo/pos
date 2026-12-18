<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CustomerCollectionFollowups extends Migration
{
    private const PERMISSION = 'collection_followup_edit';

    public function up(): void
    {
        $this->forge->addField([
            'customer_id' => ['type' => 'INT'],
            'revision' => ['type' => 'INT', 'unsigned' => true],
            'contact_at' => ['type' => 'DATETIME'],
            'contact_employee_id' => ['type' => 'INT'],
            'channel' => ['type' => 'VARCHAR', 'constraint' => 20],
            'outcome' => ['type' => 'VARCHAR', 'constraint' => 24],
            'note' => ['type' => 'VARCHAR', 'constraint' => 1000],
            'next_on' => ['type' => 'DATE', 'null' => true],
            'promise_on' => ['type' => 'DATE', 'null' => true],
            'promise_amount' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true],
            'closed' => ['type' => 'TINYINT', 'default' => 0],
        ]);
        $this->forge->addKey('customer_id', true);
        $this->forge->addKey(['closed', 'next_on', 'customer_id']);
        $this->forge->addForeignKey('customer_id', 'customers', 'person_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('contact_employee_id', 'employees', 'person_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('customer_collection_followups', false, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'customer_id' => ['type' => 'INT'],
            'revision' => ['type' => 'INT', 'unsigned' => true],
            'actor_id' => ['type' => 'INT'],
            'actor_name' => ['type' => 'VARCHAR', 'constraint' => 255],
            'event_type' => ['type' => 'VARCHAR', 'constraint' => 12],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 250],
            'changed_at' => ['type' => 'DATETIME'],
            'snapshot' => ['type' => 'TEXT'],
        ]);
        $this->forge->addKey(['customer_id', 'revision'], true);
        $this->forge->addForeignKey('customer_id', 'customer_collection_followups', 'customer_id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('actor_id', 'employees', 'person_id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('customer_collection_followup_events', false, ['ENGINE' => 'InnoDB']);

        if (!$this->db->table('permissions')->insert(['permission_id' => self::PERMISSION, 'module_id' => 'customers'])) {
            throw new RuntimeException('Could not register the collection follow-up permission.');
        }
        // Match the default OSPOS administrator; other employees are granted access explicitly.
        $admin = $this->db->table('employees')->where('person_id', 1)->where('deleted', 0)->countAllResults() > 0;
        if ($admin && !$this->db->table('grants')->insert(['permission_id' => self::PERMISSION, 'person_id' => 1, 'menu_group' => '--'])) {
            throw new RuntimeException('Could not grant the default collection follow-up permission.');
        }
    }

    public function down(): void
    {
        if ($this->db->table('customer_collection_followups')->countAllResults() > 0
            || $this->db->table('customer_collection_followup_events')->countAllResults() > 0) {
            throw new RuntimeException('Cannot discard recorded collection follow-up history.');
        }

        $this->db->table('grants')->where('permission_id', self::PERMISSION)->delete();
        $this->db->table('permissions')->where('permission_id', self::PERMISSION)->delete();
        $this->forge->dropTable('customer_collection_followup_events');
        $this->forge->dropTable('customer_collection_followups');
    }
}
