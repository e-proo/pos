<?php

namespace App\Models;

use App\Libraries\ItemUnitMath;
use CodeIgniter\Model;
use DateTimeImmutable;
use DomainException;
use RuntimeException;
use Throwable;

class Inventory_control extends Model
{
    protected $table = 'inventory_control_events';

    public static function parseDate(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    public static function parseReason(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $reason = trim($value);
        return $reason !== '' && mb_strlen($reason) <= 250 ? $reason : null;
    }

    public function window(bool $lock = false): array
    {
        $builder = $this->db->table('inventory_history_window')->where('id', 1);
        $query = $lock ? $this->db->query($builder->getCompiledSelect() . ' FOR UPDATE') : $builder->get();
        $row = $query === false ? null : $query->getRowArray();
        if ($row === null) {
            throw new RuntimeException('Inventory period window is missing.');
        }
        return $row;
    }

    public function permitsHistoricalIntake(string $effective): bool
    {
        $window = $this->window(true);
        return self::parseDate($effective) !== null && $effective < date('Y-m-d')
            && $effective >= date('Y-m-d', strtotime('-7 days'))
            && $window['open_from'] !== null && $effective >= $window['open_from']
            && ($window['closed_through'] === null || $effective > $window['closed_through']);
    }

    public function configureWindow(string $kind, string $date, int $actorId, string $reason): void
    {
        if (!in_array($kind, ['open', 'close'], true) || self::parseDate($date) === null
            || self::parseReason($reason) === null || $date >= date('Y-m-d')
            || ($kind === 'open' && $date < date('Y-m-d', strtotime('-7 days')))) {
            throw new DomainException('Historical date is outside the allowed window.');
        }
        $this->transaction(function () use ($kind, $date, $actorId, $reason) {
            $window = $this->window(true);
            $column = $kind === 'open' ? 'open_from' : 'closed_through';
            if ($kind === 'close' && $window[$column] === $date) {
                return;
            }
            if ($window['closed_through'] !== null && $date <= $window['closed_through']) {
                throw new DomainException('Closed inventory periods cannot be reopened.');
            }
            if ($window[$column] === $date) {
                return;
            }
            if (!$this->db->table('inventory_history_window')->where('id', 1)->update([$column => $date])
                || !$this->storeEvent($kind, $actorId, $reason, $window[$column], $date)) {
                throw new RuntimeException('Cannot store inventory period change.');
            }
        });
    }

    public function countStock(int $itemId, int $locationId, int $actorId, string $quantity, string $expected, string $reason, string $requestKey, ?array $components = null): void
    {
        if (!preg_match('/\A\d{1,12}(?:\.\d{1,3})?\z/D', $quantity)
            || !preg_match('/\A-?\d{1,12}(?:\.\d{1,3})?\z/D', $expected)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $requestKey) || self::parseReason($reason) === null) {
            throw new DomainException('Invalid stock count.');
        }
        $quantity = bcadd($quantity, '0', 3);
        $expected = bcadd($expected, '0', 3);
        $this->transaction(function () use ($itemId, $locationId, $actorId, $quantity, $expected, $reason, $requestKey, $components) {
            $item = model(Item::class);
            if (!$item->exists((string) $itemId) || $item->lockInventoryItem($itemId, true) === null
                                                 || (int) $item->getInfo($itemId)->stock_type !== HAS_STOCK) {
                throw new DomainException('Stock count requires an active inventory item.');
            }
            $evidence = null;
            if ($components !== null) {
                if (!is_string($components['key'] ?? null) || !is_int($components['revision'] ?? null)
                                                           || !is_string($components['factor'] ?? null)) {
                    throw new DomainException('Invalid count unit.');
                }
                $evidence = json_encode([
                    'key'   => $components['key'], 'revision' => $components['revision'], 'factor' => ItemUnitMath::quantity($components['factor']),
                    'packs' => ItemUnitMath::quantity($components['packs'] ?? null, false, true),
                    'loose' => ItemUnitMath::quantity($components['loose'] ?? null),
                ], JSON_THROW_ON_ERROR);
            }
            $lookup   = $this->builder()->where('request_key', $requestKey)->getCompiledSelect();
            $previous = $this->db->query($lookup . ' FOR UPDATE')->getRowArray();
            if ($previous !== null) {
                if ((int) $previous['actor_id'] !== $actorId || (int) $previous['item_id'] !== $itemId
                                                             || (int) $previous['location_id'] !== $locationId || $previous['after_value'] !== $quantity
                                                             || $previous['reason'] !== $reason || bccomp($previous['before_value'], $expected, 3) !== 0
                                                             || ($previous['unit_count_json'] ?? null) !== $evidence) {
                    throw new DomainException('Stock count request has changed.');
                }

                return;
            }
            $profile = model(ItemUnitProfile::class)->forItem($itemId, true);
            if ($components !== null) {
                $info    = $item->getInfo($itemId);
                $primary = ItemUnitProfile::primaryPack($profile, (string) $info->receiving_quantity);
                if ($primary === null || ($components['key'] ?? null) !== $primary['unit_key']
                                      || ($components['revision'] ?? null) !== ($profile['revision'] ?? 0)
                                      || ($components['factor'] ?? null) !== (string) $primary['factor']) {
                    throw new DomainException('Unit configuration changed after the count was opened.');
                }
                $calculated = ItemUnitMath::combine(
                    $components['packs'] ?? null,
                    $components['loose'] ?? null,
                    (string) $primary['factor'],
                    $profile['base_code'] ?? 'kg',
                );
                if (bccomp($quantity, $calculated, 3) !== 0) {
                    throw new DomainException('Count does not match the selected units.');
                }
                $quantity = $calculated;
            }
            if (($profile['base_code'] ?? null) === 'piece') {
                ItemUnitMath::quantity($quantity, false, true);
            }
            $stock  = model(Item_quantity::class);
            $before = $stock->lockForSale($itemId, $locationId);
            if ($before === null) {
                throw new RuntimeException('Cannot lock stock quantity.');
            }
            if (bccomp($before, $expected, 3) !== 0) {
                throw new DomainException('Current stock changed after the count was opened.');
            }
            $delta = bcsub($quantity, $before, 3);
            if (!$this->storeEvent('count', $actorId, $reason, $before, $quantity, $itemId, $locationId, $requestKey, $evidence)) {
                throw new RuntimeException('Cannot store stock count.');
            }
            $eventId = (int) $this->db->insertID();
            if (bccomp($delta, '0', 3) !== 0 && (!$stock->changeQuantity($itemId, $locationId, $delta)
                || !model(Inventory::class)->insert([
                    'trans_date' => date('Y-m-d H:i:s'), 'trans_items' => $itemId, 'trans_user' => $actorId,
                    'trans_location' => $locationId, 'trans_comment' => 'STOCK COUNT ' . $eventId, 'trans_inventory' => $delta,
                ], false))) {
                throw new RuntimeException('Cannot post stock count.');
            }
        });
    }

    private function storeEvent(string $kind, int $actorId, string $reason, ?string $before, string $after, ?int $itemId = null, ?int $locationId = null, ?string $requestKey = null, ?string $unitCountJson = null): bool
    {
        return $this->builder()->insert([
            'kind'         => $kind, 'actor_id' => $actorId, 'reason' => $reason, 'recorded_at' => date('Y-m-d H:i:s'),
            'before_value' => $before, 'after_value' => $after, 'item_id' => $itemId,
            'location_id'  => $locationId, 'request_key' => $requestKey, 'unit_count_json' => $unitCountJson,
        ]);
    }

    private function transaction(callable $work): void
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Cannot start inventory control transaction.');
        }
        try {
            $work();
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Cannot commit inventory control transaction.');
            }
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }
}
