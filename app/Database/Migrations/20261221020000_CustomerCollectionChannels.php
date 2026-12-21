<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CustomerCollectionChannels extends Migration
{
    public function up(): void
    {
        $table = $this->db->protectIdentifiers($this->db->prefixTable('customer_collection_receipts'));
        if (!$this->db->query("ALTER TABLE $table
            ADD channel VARCHAR(4) NOT NULL DEFAULT 'cash',
            ADD reference_code VARCHAR(40) NOT NULL DEFAULT '',
            ADD CONSTRAINT collection_channel_reference CHECK (
                (channel = 'cash' AND reference_code = '')
                OR (channel = 'bank' AND CHAR_LENGTH(TRIM(reference_code)) > 0)
            )")) {
            throw new RuntimeException('Could not add the collection payment channels.');
        }
    }

    public function down(): void
    {
        if ($this->db->table('customer_collection_receipts')->where('channel', 'bank')->countAllResults() > 0) {
            throw new RuntimeException('Bank collection receipts exist; rolling back would lose their channel and reference.');
        }
        $table = $this->db->protectIdentifiers($this->db->prefixTable('customer_collection_receipts'));
        $dropCheck = str_contains(strtolower($this->db->getVersion()), 'mariadb') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        if (!$this->db->query("ALTER TABLE $table $dropCheck collection_channel_reference, DROP channel, DROP reference_code")) {
            throw new RuntimeException('Could not remove the collection payment channels.');
        }
    }
}
