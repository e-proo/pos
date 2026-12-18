<?php

namespace App\Models;

use CodeIgniter\Model;
use RuntimeException;
use Throwable;

class InventoryScopedPolicy extends Model
{
    public const EXCEPTION_PERMISSION = 'sales_stock_exception';
    public const INHERIT = 'inherit';
    protected $table = 'inventory_scoped_policy';

    public function target(string $scope, string $target): ?string
    {
        if ($scope === 'item') {
            $id = filter_var($target, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

            return $id !== false && $this->db->table('items')->where(['item_id' => $id, 'deleted' => 0])->countAllResults() === 1
                ? (string) $id : null;
        }
        if ($scope !== 'category' || trim($target) === '' || mb_strlen($target) > 255) {
            return null;
        }

        $row = $this->db->table('items')->select('category')->where(['category' => trim($target), 'deleted' => 0])->get(1)->getRowArray();

        return $row === null ? null : mb_strtolower(trim($row['category']));
    }

    public static function normalizeLimit(string $value): ?string
    {
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,3})?\z/D', $value)) {
            return null;
        }

        return bcadd($value, '0', 3);
    }

    public function stored(string $scope, string $target, bool $locked = false): array
    {
        $builder = $this->builder()->select('mode, max_deficit')->where(['scope' => $scope, 'target' => $target]);
        $result = $locked ? $this->db->query($builder->getCompiledSelect() . ' LOCK IN SHARE MODE') : $builder->get();
        if ($result === false) {
            throw new RuntimeException('Cannot read effective stock rule.');
        }

        return $result->getRowArray() ?? ['mode' => self::INHERIT, 'max_deficit' => null];
    }

    public function saveRule(string $scope, string $target, string $mode, ?string $maxDeficit, int $actor): bool
    {
        if (!model(Employee::class)->isAdmin($actor) || $this->target($scope, $target) !== $target
            || !in_array($mode, [...Inventory_policy_change::MODES, self::INHERIT], true)
            || ($maxDeficit !== null && ($scope !== 'item' || self::normalizeLimit($maxDeficit) !== $maxDeficit))
            || !$this->db->transBegin()) {
            return false;
        }

        try {
            // A single rule-generation row makes inheritance coherent with in-flight sales,
            // including insertion of an entirely new exception to the general policy.
            $generation = $this->db->query($this->db->table('app_config')->select('value')
                ->where('key', 'inventory_sale_policy')->getCompiledSelect() . ' FOR UPDATE');
            if ($generation === false || $generation->getRowArray() === null) {
                throw new RuntimeException('General inventory policy unavailable.');
            }
            $before = $this->stored($scope, $target, true);
            $after = ['mode' => $mode, 'max_deficit' => $maxDeficit];
            $recordedAt = date('Y-m-d H:i:s');
            if ($before !== $after && (!$this->builder()->upsert([
                'scope' => $scope, 'target' => $target, ...$after, 'updated_by' => $actor, 'updated_at' => $recordedAt,
            ]) || !$this->db->table('inventory_scoped_policy_events')->insert([
                'scope' => $scope, 'target' => $target, 'actor_id' => $actor, 'recorded_at' => $recordedAt,
                'previous_rule' => json_encode($before, JSON_THROW_ON_ERROR), 'new_rule' => json_encode($after, JSON_THROW_ON_ERROR),
            ]))) {
                throw new RuntimeException('Cannot save stock rule and audit.');
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Cannot commit stock rule.');
            }

            return true;
        } catch (Throwable $error) {
            $this->db->transRollback();
            log_message('error', 'Inventory scoped rule: {message}', ['message' => $error->getMessage()]);

            return false;
        }
    }

    public function resolve(int $itemId, string $category, string $general, bool $locked = false): array
    {
        $item = $this->stored('item', (string) $itemId, $locked);
        if ($item['mode'] !== self::INHERIT) {
            return ['mode' => $item['mode'], 'source' => 'item', 'limit' => $item['max_deficit']];
        }

        $name = mb_strtolower(trim($category));
        $categoryRule = $name === '' ? self::INHERIT : $this->stored('category', $name, $locked)['mode'];
        if ($categoryRule !== self::INHERIT) {
            return ['mode' => $categoryRule, 'source' => 'category', 'limit' => $item['max_deficit']];
        }

        return ['mode' => $general, 'source' => 'general', 'limit' => $item['max_deficit']];
    }

    public static function floor(array $rule): ?string
    {
        return $rule['mode'] === 'block' ? '0.000'
            : ($rule['limit'] === null ? null : bcsub('0', (string) $rule['limit'], 3));
    }

    public function mayOverride(int $employeeId, int $locationId): bool
    {
        // Read current grants, not a checkout snapshot that could predate a revocation.
        $permission = $this->db->table('grants')->select('person_id')
            ->where(['person_id' => $employeeId, 'permission_id' => self::EXCEPTION_PERMISSION]);
        $grant = $this->db->query($permission->getCompiledSelect() . ' LOCK IN SHARE MODE');
        if ($grant === false || $grant->getRowArray() === null) {
            return false;
        }

        $location = $this->db->table('stock_locations')
            ->select('stock_locations.location_id')
            ->join('permissions', 'permissions.location_id = stock_locations.location_id')
            ->join('grants', 'grants.permission_id = permissions.permission_id')
            ->where(['grants.person_id' => $employeeId, 'permissions.module_id' => 'sales',
                'stock_locations.location_id' => $locationId, 'stock_locations.deleted' => 0]);
        $result = $this->db->query($location->getCompiledSelect() . ' LOCK IN SHARE MODE');

        return $result !== false && $result->getRowArray() !== null;
    }

    public function saveException(int $saleId, int $employeeId, string $reason, array $override): bool
    {
        return $this->db->table('inventory_sale_exceptions')->insert([
            'sale_id' => $saleId, 'actor_id' => $employeeId, 'reason' => $reason,
            'recorded_at' => date('Y-m-d H:i:s'), ...$override,
        ]);
    }
}
