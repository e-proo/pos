<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;

class LinkedCustomerReturns extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'return_sale_id'=>['type'=>'INT'],
            'original_sale_id'=>['type'=>'INT'],
            'original_line'=>['type'=>'INT'],
            'returned_quantity'=>['type'=>'DECIMAL','constraint'=>'15,3'],
            'amount'=>['type'=>'DECIMAL','constraint'=>'15,2'],
            'kind'=>['type'=>'VARCHAR','constraint'=>20],
            'request_key'=>['type'=>'CHAR','constraint'=>32],
        ]);
        $this->forge->addKey('return_sale_id',true);
        $this->forge->addUniqueKey('request_key');
        $this->forge->addKey('original_sale_id');
        $this->forge->addForeignKey('return_sale_id','sales','sale_id','RESTRICT','RESTRICT');
        $this->forge->addForeignKey('original_sale_id','sales','sale_id','RESTRICT','RESTRICT');
        $this->forge->createTable('pos_linked_returns',false,['ENGINE'=>'InnoDB']);
        $this->forge->addField([
            'return_sale_id'=>['type'=>'INT'],
            'original_sale_id'=>['type'=>'INT'],
            'amount'=>['type'=>'DECIMAL','constraint'=>'15,2'],
        ]);
        $this->forge->addKey('return_sale_id',true);
        $this->forge->addKey('original_sale_id');
        $this->forge->addForeignKey('return_sale_id','pos_linked_returns','return_sale_id','RESTRICT','RESTRICT');
        $this->forge->addForeignKey('original_sale_id','customer_receivables','sale_id','RESTRICT','RESTRICT');
        $this->forge->createTable('customer_return_credits',false,['ENGINE'=>'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->table('pos_linked_returns')->countAllResults()>0) {
            throw new \RuntimeException('Linked return history exists and must not be removed.');
        }
        $this->forge->dropTable('customer_return_credits');
        $this->forge->dropTable('pos_linked_returns');
    }
}

