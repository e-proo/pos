<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class ReceivingCompletionKey extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('receivings', [
            'request_key' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
        ]);
        $this->forge->addUniqueKey('request_key', 'receivings_request_key_unique');
        $this->forge->processIndexes('receivings');
    }

    public function down(): void
    {
        if ($this->db->table('receivings')->where('request_key IS NOT NULL', null, false)->countAllResults() > 0) {
            throw new RuntimeException('Cannot discard receiving request keys already used.');
        }
        $this->forge->dropKey('receivings', 'receivings_request_key_unique');
        $this->forge->dropColumn('receivings', 'request_key');
    }
}
