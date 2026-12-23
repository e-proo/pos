<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class HistoricalReturnLineAmounts extends Migration
{
    public function up(): void
    {
        if (!$this->db->fieldExists('historical_return_net', 'sales_items')) {
            $this->forge->addColumn('sales_items', [
                'historical_return_net' => ['type'=>'DECIMAL','constraint'=>'19,4','null'=>true],
            ]);
        }
        if (!$this->db->fieldExists('historical_scale','pos_linked_returns')) {
            $this->forge->addColumn('pos_linked_returns', [
                'historical_scale'=>['type'=>'TINYINT','null'=>true],
            ]);
        }
    }

    public function down(): void
    {
        if ($this->db->table('sales_items')->where('historical_return_net IS NOT NULL',null,false)->countAllResults()) {
            throw new \RuntimeException('Historical return settlement amounts must be preserved.');
        }
        $this->forge->dropColumn('sales_items','historical_return_net');
        $this->forge->dropColumn('pos_linked_returns','historical_scale');
    }
}
