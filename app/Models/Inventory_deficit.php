<?php

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\RawSql;
use CodeIgniter\Model;
use Throwable;

class Inventory_deficit extends Model
{
    public const MAX_MINUTES = 525600;
    protected $table = 'inventory_deficit_periods';

    public function settings(): array
    {
        return $this->db->table('inventory_deficit_settings')->where('id', 1)->get()->getRowArray();
    }

    public function saveSettings(int $due, int $escalation, int $revision, int $employeeId): string
    {
        if ($due < 0 || $due > self::MAX_MINUTES || $escalation < 0 || $escalation > self::MAX_MINUTES
            || ($escalation > 0 && ($due === 0 || $escalation <= $due))) {
            return 'invalid';
        }
        if (!$this->db->transBegin()) {
            return 'failed';
        }
        try {
            $query = $this->db->table('inventory_deficit_settings')->where('id', 1);
            $old = $this->db->query($query->getCompiledSelect(false) . ' FOR UPDATE')->getRowArray();
            if ((int) $old['revision'] !== $revision) {
                $this->db->transRollback();
                return 'stale';
            }
            $ok = true;
            if ((int) $old['due_minutes'] !== $due || (int) $old['escalation_minutes'] !== $escalation) {
                $ok = $query->update([
                    'due_minutes' => $due, 'escalation_minutes' => $escalation, 'revision' => $revision + 1,
                ]) && $this->db->table('inventory_deficit_settings_audit')->insert([
                    'revision' => $revision + 1, 'employee_id' => $employeeId,
                    'old_due_minutes' => $old['due_minutes'], 'old_escalation_minutes' => $old['escalation_minutes'],
                    'due_minutes' => $due, 'escalation_minutes' => $escalation,
                    'recorded_at' => new RawSql('UTC_TIMESTAMP(6)'),
                ]);
            }
            if (!$ok || !$this->db->transStatus() || !$this->db->transCommit()) {
                $this->db->transRollback();
                return 'failed';
            }

            return 'saved';
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }

    public function listPeriods(array $locationIds, string $scope, int $offset, int $limit): array
    {
        if ($locationIds === []) {
            return [];
        }
        $settings = $this->settings();
        $pending = $this->pendingSql((int) $settings['due_minutes'], (int) $settings['escalation_minutes']);
        $base = $this->readBuilder($locationIds)
            ->select("$pending AS pending_stage", false)
            ->join('inventory_deficit_ack AS da', 'da.period_id = p.id AND da.stage = 1', 'left')
            ->join('inventory_deficit_ack AS ea', 'ea.period_id = p.id AND ea.stage = 2', 'left');
        if ($scope === 'closed') {
            $base->where('p.closed_at IS NOT NULL', null, false);
        } else {
            $base->where('p.closed_at IS NULL', null, false);
        }
        if ($scope === 'alerts') {
            $base->where("($pending) > 0", null, false);
        }

        return $base->orderBy('p.id', 'DESC')->limit($limit, $offset)->get()->getResultArray();
    }

    public function getPeriod(int $id, array $locationIds): ?array
    {
        return $locationIds === [] ? null : $this->readBuilder($locationIds)->where('p.id', $id)->get()->getRowArray();
    }

    public function latestMovements(int $itemId, int $locationId): array
    {
        $result = [];
        foreach (['in' => '>', 'out' => '<'] as $direction => $operator) {
            $result[$direction] = $this->db->table('inventory AS i')
                ->select('i.trans_date, i.trans_comment, i.trans_inventory, e.first_name, e.last_name, i.trans_user')
                ->join('people AS e', 'e.person_id = i.trans_user', 'left')
                ->where('i.trans_items', $itemId)->where('i.trans_location', $locationId)
                ->where('i.trans_inventory ' . $operator, '0')
                ->orderBy('i.trans_date', 'DESC')->orderBy('i.trans_id', 'DESC')->get(1)->getRowArray();
        }
        return $result;
    }

    public function recentSettingsChanges(): array
    {
        return $this->db->table('inventory_deficit_settings_audit AS a')
            ->select('a.*, e.first_name, e.last_name')->join('people AS e', 'e.person_id = a.employee_id', 'left')
            ->orderBy('a.revision', 'DESC')->get(20)->getResultArray();
    }

    public function notes(int $id, int $offset, int $limit): array
    {
        return $this->db->table('inventory_deficit_notes AS n')
            ->select('n.*, e.first_name, e.last_name')
            ->join('people AS e', 'e.person_id = n.employee_id', 'left')
            ->where('n.period_id', $id)
            ->orderBy('n.id', 'DESC')->limit($limit, $offset)->get()->getResultArray();
    }

    public function acknowledgements(int $id): array
    {
        return $this->db->table('inventory_deficit_ack AS a')
            ->select('a.*, e.first_name, e.last_name')
            ->join('people AS e', 'e.person_id = a.employee_id', 'left')
            ->where('a.period_id', $id)
            ->orderBy('a.stage', 'ASC')->get()->getResultArray();
    }

    public function addNote(int $id, array $locationIds, int $employeeId, string $reason, string $note): bool
    {
        if ($this->getPeriod($id, $locationIds) === null || $reason === '' || mb_strlen($reason) > 120
            || mb_strlen($note) > 1000) {
            return false;
        }

        return $this->db->table('inventory_deficit_notes')->insert([
            'period_id' => $id, 'employee_id' => $employeeId, 'reason' => $reason, 'note' => $note,
            'recorded_at' => new RawSql('UTC_TIMESTAMP(6)'),
        ]);
    }

    public function acknowledge(int $id, array $locationIds, int $employeeId, int $stage): string
    {
        if (!in_array($stage, [1, 2], true) || $locationIds === [] || !$this->db->transBegin()) {
            return 'failed';
        }

        try {
            $query = $this->db->table('inventory_deficit_periods')->where('id', $id)->whereIn('location_id', $locationIds);
            $period = $this->db->query($query->getCompiledSelect() . ' FOR UPDATE')->getRowArray();
            if ($period === null) {
                $this->db->transRollback();
                return 'missing';
            }
            $acks = $this->db->table('inventory_deficit_ack');
            if ($acks->where('period_id', $id)->where('stage', $stage)->get()->getRowArray() !== null) {
                $this->db->transRollback();
                return 'saved';
            }
            $settings = $this->settings();
            $pending = $this->pendingSql((int) $settings['due_minutes'], (int) $settings['escalation_minutes']);
            $current = $this->readBuilder($locationIds)
                ->select("$pending AS pending_stage", false)
                ->join('inventory_deficit_ack AS da', 'da.period_id = p.id AND da.stage = 1', 'left')
                ->join('inventory_deficit_ack AS ea', 'ea.period_id = p.id AND ea.stage = 2', 'left')
                ->where('p.id', $id)->get()->getRowArray();
            if ((int) ($current['pending_stage'] ?? 0) !== $stage) {
                $this->db->transRollback();
                return 'stale';
            }
            if (!$acks->insert([
                'period_id' => $id, 'stage' => $stage, 'employee_id' => $employeeId,
                'acknowledged_at' => new RawSql('UTC_TIMESTAMP(6)'),
            ]) || !$this->db->transStatus() || !$this->db->transCommit()) {
                $this->db->transRollback();
                return 'failed';
            }
            return 'saved';
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }

    private function readBuilder(array $locationIds): BaseBuilder
    {
        return $this->db->table('inventory_deficit_periods AS p')
            ->select('p.*, items.name, items.item_number, items.pack_name, stock_locations.location_name, q.quantity')
            ->select('TIMESTAMPDIFF(MINUTE, p.started_at, COALESCE(p.closed_at, UTC_TIMESTAMP(6))) AS age_minutes', false)
            ->join('items', 'items.item_id = p.item_id')
            ->join('stock_locations', 'stock_locations.location_id = p.location_id AND stock_locations.deleted = 0')
            ->join('item_quantities AS q', 'q.item_id = p.item_id AND q.location_id = p.location_id', 'left')
            ->whereIn('p.location_id', $locationIds);
    }

    private function pendingSql(int $due, int $escalation): string
    {
        if ($due === 0) {
            return '0';
        }
        // A legacy deficit starts alert observation at discovery, but its actual age remains unknown.
        $elapsed = 'TIMESTAMPDIFF(MINUTE, COALESCE(p.started_at, p.discovered_at), UTC_TIMESTAMP(6))';
        $escalated = $escalation > 0 ? "WHEN $elapsed >= $escalation THEN IF(ea.period_id IS NULL, 2, 0)" : '';
        return "CASE WHEN p.closed_at IS NOT NULL THEN 0 $escalated
                WHEN $elapsed >= $due AND da.period_id IS NULL AND ea.period_id IS NULL THEN 1 ELSE 0 END";
    }
}
