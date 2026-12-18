<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Models\PurchaseSupplierReport;
use CodeIgniter\Database\Migration;
use RuntimeException;

final class PurchaseSupplierReportsPermission extends Migration
{
    public function up(): void
    {
        if (!$this->db->table('permissions')->insert([
            'permission_id' => PurchaseSupplierReport::PERMISSION, 'module_id' => 'receivings',
        ])) {
            throw new RuntimeException('Could not register purchase supplier reports permission.');
        }
    }

    public function down(): void
    {
        $this->db->table('grants')->where('permission_id', PurchaseSupplierReport::PERMISSION)->delete();
        $this->db->table('permissions')->where('permission_id', PurchaseSupplierReport::PERMISSION)->delete();
    }
}
