<?php

namespace App\Models;

use CodeIgniter\Model;
use Config\OSPOS;
use Throwable;

class Inventory_policy_change extends Model
{
    public const MODES = ['block', 'warn', 'silent'];
    protected $table = 'inventory_policy_changes';

    public function setMode(string $mode, int $employeeId): bool
    {
        if (!in_array($mode, self::MODES, true) || !$this->db->transBegin()) {
            return false;
        }

        try {
            $config = $this->db->table('app_config')->where('key', 'inventory_sale_policy');
            $query = $this->db->query($config->getCompiledSelect(false) . ' FOR UPDATE');
            $old = $query === false ? null : $query->getRow('value');
            $valid = $old !== null && ($old === $mode || (
                $config->update(['value' => $mode]) && $this->builder()->insert([
                    'previous_mode' => $old,
                    'new_mode' => $mode,
                    'employee_id' => $employeeId,
                    'changed_at' => date('Y-m-d H:i:s'),
                ])
            ));
            if (!$valid || !$this->db->transStatus() || !$this->db->transCommit()) {
                $this->db->transRollback();

                return false;
            }
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }

        config(OSPOS::class)->update_settings();
        return true;
    }

    public function modeForSale(): ?string
    {
        $builder = $this->db->table('app_config')->select('value')->where('key', 'inventory_sale_policy');
        $query = $this->db->query($builder->getCompiledSelect() . ' LOCK IN SHARE MODE');
        $mode = $query === false ? null : $query->getRow('value');

        return in_array($mode, self::MODES, true) ? $mode : null;
    }
}
