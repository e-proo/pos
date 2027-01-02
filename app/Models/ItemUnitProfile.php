<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\ItemUnitMath;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;
use DomainException;
use RuntimeException;

class ItemUnitProfile extends Model
{
    protected $table      = 'pos_item_unit_profiles';
    protected $primaryKey = 'item_id';

    public function forItem(int $id, bool $lock = false): ?array
    {
        if ($id < 1) {
            return null;
        }
        if (!$lock) {
            return $this->forItems([$id])[$id] ?? null;
        }
        $query   = $this->builder()->where('item_id', $id)->getCompiledSelect();
        $profile = $this->db->query($query . ' LOCK IN SHARE MODE')->getRowArray();
        if (!$profile) {
            return null;
        }
        $query               = $this->unitOptions()->where('u.item_id', $id)->orderBy('u.unit_key')->getCompiledSelect();
        $profile['units']    = array_column($this->db->query($query . ' LOCK IN SHARE MODE')->getResultArray(), null, 'unit_key');
        $profile['revision'] = (int) $profile['revision'];

        return $profile;
    }

    /**
     * Batched read for stock catalogue, avoiding one query per row.
     */
    public function forItems(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $profiles = [];

        foreach ($this->builder()->whereIn('item_id', $ids)->get()->getResultArray() as $profile) {
            $profile['revision']                 = (int) $profile['revision'];
            $profile['units']                    = [];
            $profiles[(int) $profile['item_id']] = $profile;
        }
        if (!$profiles) {
            return [];
        }

        foreach ($this->unitOptions()->whereIn('u.item_id', array_keys($profiles))->orderBy('u.unit_key')->get()->getResultArray() as $unit) {
            $profiles[(int) $unit['item_id']]['units'][$unit['unit_key']] = $unit;
        }

        return $profiles;
    }

    private function unitOptions(): BaseBuilder
    {
        return $this->db->table('pos_item_unit_options u')
            ->select('u.*, a.sale_price_base')
            ->join('pos_item_unit_price_anchors a', 'a.item_id = u.item_id AND a.unit_key = u.unit_key', 'left');
    }

    public static function parse(mixed $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        if (!is_string($json) || strlen($json) > 16000) {
            throw new DomainException('invalid_profile');
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !in_array($data['base_code'] ?? null, ItemUnitMath::BASE_CODES, true)
                             || !is_int($data['revision'] ?? null) || $data['revision'] < 0
                             || !is_array($data['units'] ?? null) || !array_is_list($data['units']) || count($data['units']) > 12) {
            throw new DomainException('invalid_profile');
        }
        $base     = $data['base_code'];
        $units    = [];
        $labels   = [];
        $barcodes = [];

        foreach ($data['units'] as $unit) {
            if (!is_array($unit) || !is_string($unit['key'] ?? null) || !preg_match('/\Au[1-9][0-9]?\z/D', $unit['key'])
                                 || !is_string($unit['label'] ?? null)) {
                throw new DomainException('invalid_profile');
            }
            $key   = $unit['key'];
            $label = trim($unit['label']);
            if ($label === '' || mb_strlen($label) > 48 || preg_match('/[\x00-\x1f\x7f]/u', $label)
                              || isset($units[$key]) || isset($labels[mb_strtolower($label)])) {
                throw new DomainException('duplicate_unit');
            }
            $factor = ItemUnitMath::factor($unit['factor'] ?? null, $base);
            $price  = $unit['sale_price'] ?? null;
            if ($price === '') {
                $price = null;
            }
            if ($price !== null && (!is_string($price) || !preg_match('/\A\d{1,13}(?:\.\d{1,2})?\z/D', $price))) {
                throw new DomainException('invalid_price');
            }
            $barcode = $unit['barcode'] ?? null;
            if ($barcode === '') {
                $barcode = null;
            }
            if ($barcode !== null && (!is_string($barcode) || !preg_match('/\A[0-9A-Za-z._-]{1,128}\z/D', $barcode)
                                                           || isset($barcodes[strtolower($barcode)]))) {
                throw new DomainException('barcode_conflict');
            }
            if ($barcode !== null) {
                $barcodes[strtolower($barcode)] = true;
            }
            $labels[mb_strtolower($label)] = true;
            $units[$key]                   = ['unit_key' => $key, 'label' => $label, 'factor' => $factor,
                'sale_price'                             => $price === null ? null : bcadd($price, '0', 2), 'barcode' => $barcode, 'price_unchanged' => ($unit['price_unchanged'] ?? false) === true];
        }
        $purchase = $data['purchase_key'] ?? 'base';
        if (!is_string($purchase) || ($purchase !== 'base' && !isset($units[$purchase]))) {
            throw new DomainException('invalid_profile');
        }

        return ['base_code' => $base, 'purchase_key' => $purchase, 'revision' => $data['revision'], 'units' => $units];
    }

    /**
     * Caller owns the item transaction and its write lock. No stock/financial rows are changed here.
     */
    public function saveProfile(int $id, array $profile, object $item, ?string $previousBasePrice = null): void
    {
        $old = $this->forItem($id, true);
        if (($old['revision'] ?? 0) !== $profile['revision']) {
            throw new DomainException('stale_profile');
        }
        if ((int) $item->item_type !== ITEM || (int) $item->stock_type !== HAS_STOCK || (bool) $item->is_serialized
                                            || bccomp((string) $item->qty_per_pack, '1', 3) !== 0
                                            || !in_array((int) $item->low_sell_item_id, [0, $id], true)) {
            throw new DomainException('legacy_or_nonstock');
        }
        if ($old && $old['base_code'] !== $profile['base_code']) {
            throw new DomainException('base_locked');
        }
        if ($profile['base_code'] === 'piece') {
            foreach ($this->db->table('item_quantities')->select('quantity')->where('item_id', $id)->get()->getResultArray() as $row) {
                ItemUnitMath::quantity($row['quantity'], true, true);
            }
        }

        foreach ($profile['units'] as $unit) {
            if ($unit['barcode'] !== null && ($this->db->table('items')->where('item_number', $unit['barcode'])->countAllResults()
                || $this->db->table('item_kits')->where('item_kit_number', $unit['barcode'])->countAllResults()
                || $this->db->table('pos_item_unit_options')->where('barcode', $unit['barcode'])->where('item_id !=', $id)->countAllResults())) {
                throw new DomainException('barcode_conflict');
            }
        }
        $basePrice = (string) $item->unit_price;
        $previousBasePrice ??= $basePrice;

        foreach ($profile['units'] as $key => &$unit) {
            $unchanged = $unit['price_unchanged'] ?? false;
            unset($unit['price_unchanged']);
            $unit['sale_price_base'] = null;
            $prior                   = $old['units'][$key] ?? null;
            if ($unit['sale_price'] !== null) {
                if ($prior && $prior['sale_price'] !== null && $prior['factor'] === $unit['factor']
                    && ($unchanged || bccomp($unit['sale_price'], ItemUnitMath::sellingPrice($previousBasePrice, self::snapshot($old, $key)), 2) === 0)) {
                    $unit['sale_price']      = $prior['sale_price'];
                    $unit['sale_price_base'] = $prior['sale_price_base'];
                }
                if ($unit['sale_price_base'] === null && bccomp($basePrice, '0', 2) > 0) {
                    $unit['sale_price_base'] = $basePrice;
                }
            }
        }
        unset($unit);
        self::validatePrices($profile, $basePrice);
        if ($old && $old['purchase_key'] === $profile['purchase_key']) {
            $oldUnits = array_map(static fn ($unit) => array_intersect_key($unit, array_flip(['unit_key', 'label', 'factor', 'sale_price', 'barcode', 'sale_price_base'])), $old['units']);
            $newUnits = $profile['units'];
            ksort($oldUnits);
            ksort($newUnits);

            foreach ($oldUnits as &$unit) {
                ksort($unit);
            }
            unset($unit);

            foreach ($newUnits as &$unit) {
                ksort($unit);
            }
            unset($unit);
            if ($oldUnits === $newUnits) {
                return;
            }
        }
        $header = ['base_code' => $profile['base_code'], 'purchase_key' => $profile['purchase_key'],
            'revision'         => $profile['revision'] + 1];
        $ok = $old ? $this->builder()->where('item_id', $id)->update($header)
            : $this->builder()->insert(['item_id' => $id] + $header);
        if (!$ok || !$this->db->table('pos_item_unit_options')->where('item_id', $id)->delete()) {
            throw new RuntimeException('Cannot save item unit profile');
        }
        // Cascading foreign keys remove the previous anchors with their options.
        // Both sets are recreated in the same item transaction.
        $options = [];
        $anchors = [];

        foreach ($profile['units'] as $unit) {
            if ($unit['sale_price_base'] !== null) {
                $anchors[] = ['item_id' => $id, 'unit_key' => $unit['unit_key'], 'sale_price_base' => $unit['sale_price_base']];
            }
            unset($unit['sale_price_base']);
            $options[] = ['item_id' => $id] + $unit;
        }
        if (($options && !$this->db->table('pos_item_unit_options')->insertBatch($options))
            || ($anchors && !$this->db->table('pos_item_unit_price_anchors')->insertBatch($anchors))) {
            throw new RuntimeException('Cannot save item units and price anchors');
        }
    }

    /**
     * Older form/import writers accept more than two decimal places. Validate
     * exactly the rounded DECIMAL(15,2) value MariaDB will store.
     */
    public static function canonicalCatalogPrice(mixed $value): string
    {
        $raw = trim((string) $value);
        if (!preg_match('/\A\d{1,13}(?:\.\d+)?\z/D', $raw)) {
            throw new DomainException('invalid_price');
        }
        $price = bcadd($raw, '0.005', 2);
        if (!preg_match('/\A\d{1,13}\.\d{2}\z/D', $price)) {
            throw new DomainException('invalid_price');
        }

        return $price;
    }

    public static function validatePrices(array $profile, string $basePrice): void
    {
        foreach (array_keys($profile['units']) as $key) {
            ItemUnitMath::sellingPrice($basePrice, self::snapshot($profile, $key));
        }
    }

    /**
     * Project present prices for item editing/import without mutating catalogue anchors.
     */
    public static function effectiveForBase(?array $profile, string $basePrice): ?array
    {
        if ($profile !== null) {
            foreach ($profile['units'] as $key => &$unit) {
                if ($unit['sale_price'] !== null) {
                    $unit['anchor_price'] = $unit['sale_price'];
                    $unit['sale_price']   = ItemUnitMath::sellingPrice($basePrice, [
                        'factor'     => $unit['factor'], 'fixed_price' => $unit['sale_price'],
                        'price_base' => $unit['sale_price_base'],
                    ]);
                }
            }
            unset($unit);
        }

        return $profile;
    }

    public static function primaryPack(?array $profile, string $legacyFactor = '1'): ?array
    {
        if (!$profile) {
            return bccomp($legacyFactor, '1', 3) > 0 ? ['unit_key' => 'legacy', 'factor' => $legacyFactor, 'label' => lang('ItemUnits.pack')] : null;
        }
        $default = $profile['units'][$profile['purchase_key']] ?? null;
        if ($default && bccomp($default['factor'], '1', 3) > 0) {
            return $default;
        }
        $primary = null;

        foreach ($profile['units'] as $unit) {
            if (bccomp($unit['factor'], '1', 3) > 0 && (!$primary || bccomp($unit['factor'], $primary['factor'], 3) > 0)) {
                $primary = $unit;
            }
        }

        return $primary;
    }

    public static function purchaseFactor(array $profile): string
    {
        return $profile['purchase_key'] === 'base' ? '1.000' : $profile['units'][$profile['purchase_key']]['factor'];
    }

    public static function baseLabel(?array $profile): string
    {
        return $profile ? lang('ItemUnits.' . $profile['base_code']) : lang('ItemUnits.base_generic');
    }

    public static function snapshot(array $profile, string $key): array
    {
        $unit = $profile['units'][$key] ?? null;
        if ($key !== 'base' && $unit === null) {
            throw new DomainException('stale_profile');
        }

        return [
            'key'      => $key, 'label' => $unit['label'] ?? self::baseLabel($profile),
            'factor'   => $unit['factor'] ?? '1.000', 'base_code' => $profile['base_code'],
            'revision' => (int) $profile['revision'], 'fixed_price' => $unit['sale_price'] ?? null, 'price_base' => $unit['sale_price_base'] ?? null,
        ];
    }

    public static function storedSnapshot(array|object $row): ?array
    {
        $row = (array) $row;
        if (empty($row['unit_key'])) {
            return null;
        }

        return ['key'  => $row['unit_key'], 'label' => $row['unit_label'],
            'factor'   => $row['unit_factor'] ?? $row['receiving_quantity'], 'base_code' => $row['unit_base_code'],
            'revision' => (int) $row['unit_revision'], 'fixed_price' => $row['unit_fixed_price'] ?? null, 'price_base' => $row['unit_price_base'] ?? null];
    }

    public static function snapshotColumns(?array $snapshot): array
    {
        return $snapshot === null ? [] : ['unit_label' => $snapshot['label'], 'unit_key' => $snapshot['key'],
            'unit_base_code'                           => $snapshot['base_code'], 'unit_revision' => $snapshot['revision']];
    }

    /** The explicit token is generated only by our autocomplete. Scanned aliases
     * must be unambiguous; collisions with ordinary item identities fail closed. */
    public function resolveSelection(string $input): ?array
    {
        if (preg_match('/\AUNIT:([1-9][0-9]{0,9}):(base|u[1-9][0-9]?)\z/D', $input, $m)) {
            $id      = (int) $m[1];
            $profile = $this->forItem($id);
            if (!$profile) {
                throw new DomainException('stale_profile');
            }
            $item = $this->db->table('items')->where('item_id', $id)->where('deleted', 0)->get()->getRowArray();
            if (!$item || (int) $item['stock_type'] !== HAS_STOCK || (int) $item['item_type'] !== ITEM) {
                throw new DomainException('stale_profile');
            }

            return ['item_id' => $id, 'snapshot' => self::snapshot($profile, $m[2])];
        }
        if (str_starts_with($input, 'UNIT:')) {
            throw new DomainException('invalid_profile');
        }
        $alias = $this->db->table('pos_item_unit_options')->where('barcode', $input)->get()->getRowArray();
        if (!$alias) {
            return null;
        }
        $conflicts = $this->db->table('items')->where('deleted', 0)->groupStart()->where('item_number', $input);
        if (ctype_digit($input) && !str_starts_with($input, '0') && strlen($input) <= 10) {
            $conflicts->orWhere('item_id', (int) $input);
        }
        if ($conflicts->groupEnd()->countAllResults() || $this->db->table('item_kits')->where('item_kit_number', $input)->countAllResults()) {
            throw new DomainException('barcode_conflict');
        }

        return $this->resolveSelection('UNIT:' . $alias['item_id'] . ':' . $alias['unit_key']);
    }

    public function suggestions(array $baseSuggestions, string $query): array
    {
        // Exact aliases are resolved before expanding ordinary item matches.
        // A full carton barcode must select that carton, not the base or another
        // package of the product (or disappear behind the 40-result limit).
        if ($query !== '') {
            $alias = $this->db->table('pos_item_unit_options AS u')
                ->select('u.item_id,u.unit_key,u.label,i.name')
                ->join('items AS i', 'i.item_id=u.item_id')
                ->where('i.deleted', 0)->where('i.item_type', ITEM)->where('i.stock_type', HAS_STOCK)
                ->where('u.barcode', $query)->get()->getRowArray();
            if ($alias !== null) {
                try {
                    $selection = $this->resolveSelection($query);
                    if ($selection !== null) {
                        return [['value' => 'UNIT:' . $alias['item_id'] . ':' . $alias['unit_key'], 'label' => $alias['name'] . ' · ' . $alias['label']]];
                    }
                } catch (DomainException) {
                    // An ambiguous scan stays rejected by resolveSelection; allow
                    // the operator to choose an explicit entry from normal results.
                }
            }
        }
        $ids = [];

        foreach ($baseSuggestions as $entry) {
            if (is_array($entry) && isset($entry['value']) && ctype_digit((string) $entry['value'])) {
                $ids[] = (int) $entry['value'];
            }
        }
        if ($query !== '') {
            foreach ($this->db->table('pos_item_unit_options AS u')->select('u.item_id')
                ->join('items AS i', 'i.item_id=u.item_id')->where('i.deleted', 0)->like('u.barcode', $query)
                ->limit(15)->get()->getResultArray() as $matched) {
                $ids[] = (int) $matched['item_id'];
            }
        }
        $ids      = array_values(array_unique($ids));
        $profiles = $this->forItems($ids);
        if (!$profiles) {
            return $baseSuggestions;
        }
        $items = array_column($this->db->table('items')->select('item_id,name,item_number')->where('deleted', 0)
            ->whereIn('item_id', array_keys($profiles))->get()->getResultArray(), null, 'item_id');
        $names       = array_column($items, 'name', 'item_id');
        $results     = [];
        $represented = [];

        foreach ($baseSuggestions as $entry) {
            $id = (int) ($entry['value'] ?? 0);
            if (!isset($profiles[$id])) {
                $results[] = $entry;

                continue;
            }
            if (isset($represented[$id])) {
                continue;
            }
            $represented[$id] = true;
            $results[]        = ['value' => 'UNIT:' . $id . ':base', 'label' => $names[$id] . ' · ' . self::baseLabel($profiles[$id])];

            // A complete base barcode identifies the base measure. Name and
            // partial searches still expose every configured measure.
            if ($query !== '' && strcasecmp((string) $items[$id]['item_number'], $query) === 0) {
                continue;
            }

            foreach ($profiles[$id]['units'] as $u) {
                $results[] = ['value' => 'UNIT:' . $id . ':' . $u['unit_key'], 'label' => $names[$id] . ' · ' . $u['label']];
            }
        }

        foreach ($profiles as $id => $profile) {
            if (isset($represented[$id]) || !isset($names[$id])) {
                continue;
            }

            foreach ($profile['units'] as $u) {
                if ($u['barcode'] !== null && str_contains(strtolower($u['barcode']), strtolower($query))) {
                    $results[] = ['value' => 'UNIT:' . $id . ':' . $u['unit_key'], 'label' => $names[$id] . ' · ' . $u['label']];
                }
            }
        }

        return array_slice($results, 0, 40);
    }

    public static function displayQuantity(string $quantity, ?array $profile, string $legacyFactor = '1'): string
    {
        if (!$profile && bccomp($legacyFactor, '1', 3) <= 0) {
            return to_quantity_decimals($quantity);
        }
        $base    = self::baseLabel($profile);
        $total   = ItemUnitMath::compact(ItemUnitMath::quantity($quantity, true));
        $primary = self::primaryPack($profile, $legacyFactor);
        if (!$primary) {
            return $total . ' ' . $base;
        }
        $parts = ItemUnitMath::split($quantity, $primary['factor']);
        if ($parts['packs'] === '0') {
            return $total . ' ' . $base;
        }

        return ($parts['negative'] ? '−' : '') . $parts['packs'] . ' ' . $primary['label']
            . (bccomp($parts['loose'], '0', 3) === 0 ? '' : ' + ' . ItemUnitMath::compact($parts['loose']) . ' ' . $base)
            . ' (' . $total . ' ' . $base . ')';
    }
}
