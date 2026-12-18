<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class PriceSourceInvoiceLink extends Migration
{
    public function up(): void
    {
        if (!$this->forge->addColumn('fx_retail_sources', [
            'source_invoice_line_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
        ])) {
            throw new RuntimeException('Could not add the optional supplier document link.');
        }
    }

    public function down(): void
    {
        if ($this->db->table('fx_retail_sources')->where('source_invoice_line_id IS NOT NULL')->countAllResults() > 0) {
            throw new RuntimeException('Refusing to remove approved document links.');
        }
        $this->forge->dropColumn('fx_retail_sources', 'source_invoice_line_id');
    }
}
