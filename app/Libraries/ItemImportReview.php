<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\ItemUnitProfile;
use App\Models\PurchaseFxRate;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Validation\FormatRules;
use DateTimeImmutable;
use DomainException;

/**
 * Read-only, bounded catalogue preflight. The transactional importer remains
 * authoritative and revalidates on commit.
 */
final class ItemImportReview
{
    public const ISSUE_LIMIT = 2000;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function analyze(array $rows, array $locations, bool $extended, bool $admin, bool $fxEnabled, bool $allowDuplicate, array $attributes = []): array
    {
        $uses        = [];
        $ids         = [];
        $blocked     = [];
        $issues      = [];
        $issueCount  = 0;
        $sample      = [];
        $new         = 0;
        $updates     = 0;
        $supplierIds = [];
        $rates       = [];
        $now         = new DateTimeImmutable();
        $add         = static function (int $line, array $row, string $key, string $field = '', string $barcode = '', array $conflict = []) use (&$blocked, &$issues, &$issueCount): void {
            $blocked[$line] = true;
            $issueCount++;
            if (count($issues) < self::ISSUE_LIMIT) {
                $issues[] = [
                    'row'      => $line,
                    'name'     => mb_substr(trim((string) ($row['Item Name'] ?? '')), 0, 255),
                    'barcode'  => mb_substr($barcode !== '' ? $barcode : trim((string) ($row['Barcode'] ?? '')), 0, 128),
                    'field'    => $field,
                    'message'  => lang('ItemImport.' . $key),
                    'conflict' => $conflict,
                ];
            }
        };

        // Collect all identifiers first. Both rows in a duplicate pair are
        // marked, not merely whichever one happened to occur second.
        foreach ($rows as $index => $row) {
            $line  = $index + 2;
            $rawId = trim((string) ($row['Id'] ?? ''));
            $id    = ctype_digit($rawId) && strlen($rawId) <= 10 && (int) $rawId <= 2147483647 ? (int) $rawId : 0;
            if ($rawId !== '' && $rawId !== '0' && $id === 0) {
                $add($line, $row, 'invalid_id', 'Id');
            }
            if ($id > 0) {
                $ids[$id][] = $line;
            }
            $supplier = trim((string) ($row['Supplier ID'] ?? ''));
            if ($extended && $supplier !== '' && ctype_digit($supplier) && (int) $supplier > 0) {
                $supplierIds[(int) $supplier] = true;
            }

            foreach ($row as $field => $value) {
                if ($field !== 'Barcode' && !preg_match('/\AUnit (?:[1-9]|1[0-2]) Barcode\z/D', $field)) {
                    continue;
                }
                $barcode = trim((string) $value);
                if ($barcode === '') {
                    continue;
                }
                $valid = $field === 'Barcode'
                    ? mb_strlen($barcode) <= 128 && (new FormatRules())->alpha_numeric_punct($barcode)
                    : preg_match('/\A[0-9A-Za-z._-]{1,128}\z/D', $barcode) === 1;
                if (!$valid) {
                    $add($line, $row, 'barcode', $field, $barcode);

                    continue;
                }
                $uses[mb_strtolower($barcode)][] = ['line' => $line, 'id' => $id, 'field' => $field, 'barcode' => $barcode, 'row' => $row];
            }
        }

        $items    = [];
        $profiles = [];

        foreach (array_chunk(array_keys($ids), 250) as $chunk) {
            foreach ($this->db->table('items')->whereIn('item_id', $chunk)->get()->getResultArray() as $item) {
                $items[(int) $item['item_id']] = $item;
            }
            if ($extended && $admin) {
                $profiles += model(ItemUnitProfile::class)->forItems($chunk);
            }
        }
        $suppliers = [];

        foreach (array_chunk(array_keys($supplierIds), 250) as $chunk) {
            foreach ($this->db->table('suppliers')->select('person_id')->whereIn('person_id', $chunk)->get()->getResultArray() as $supplier) {
                $suppliers[(int) $supplier['person_id']] = true;
            }
        }

        foreach ($ids as $id => $lines) {
            foreach ($lines as $line) {
                $row = $rows[$line - 2];
                if (!isset($items[$id]) || (int) $items[$id]['deleted'] !== 0) {
                    $add($line, $row, 'invalid_id', 'Id');
                }
                if (count($lines) > 1) {
                    $add($line, $row, 'duplicate_id', 'Id', '', ['rows' => array_slice($lines, 0, 8), 'count' => count($lines)]);
                }
            }
        }

        foreach ($uses as $entries) {
            if (count($entries) < 2) {
                continue;
            }
            $other    = array_values(array_unique(array_column($entries, 'line')));
            $conflict = ['rows' => array_slice($other, 0, 8), 'count' => count($entries)];

            foreach ($entries as $entry) {
                $add($entry['line'], $entry['row'], 'duplicate', $entry['field'], $entry['barcode'], $conflict);
            }
        }

        // Indexed, batched lookups across all three barcode namespaces.
        foreach (array_chunk(array_map('strval', array_keys($uses)), 250) as $codes) {
            $catalog  = $this->db->table('items')->select('item_id, item_number AS barcode, name, deleted')->whereIn('item_number', $codes)->get()->getResultArray();
            $packages = $this->db->table('pos_item_unit_options u')->select('u.item_id, u.barcode, i.name, u.label AS unit')
                ->join('items i', 'i.item_id = u.item_id')->whereIn('u.barcode', $codes)->get()->getResultArray();
            $kits = $this->db->table('item_kits')->select('item_kit_id, item_kit_number AS barcode, name')->whereIn('item_kit_number', $codes)->get()->getResultArray();

            foreach (['item' => $catalog, 'unit' => $packages, 'kit' => $kits] as $kind => $owners) {
                foreach ($owners as $owner) {
                    $code = mb_strtolower((string) $owner['barcode']);

                    foreach ($uses[$code] ?? [] as $entry) {
                        $base = $entry['field'] === 'Barcode';
                        if ($kind === 'item' && $base && ($allowDuplicate || (int) $owner['deleted'] === 1 || $entry['id'] === (int) $owner['item_id'])) {
                            continue;
                        }
                        if ($kind === 'unit' && !$base && $entry['id'] === (int) $owner['item_id']) {
                            continue;
                        }
                        $add($entry['line'], $entry['row'], 'barcode_existing', $entry['field'], $entry['barcode'], [
                            'name'    => $owner['name'],
                            'id'      => (int) ($owner['item_id'] ?? $owner['item_kit_id'] ?? 0),
                            'kind'    => $kind,
                            'unit'    => $owner['unit'] ?? '',
                            'deleted' => (bool) ($owner['deleted'] ?? false),
                        ]);
                    }
                }
            }
        }

        foreach ($rows as $index => $row) {
            $line     = $index + 2;
            $id       = (int) ($row['Id'] ?? 0);
            $name     = trim((string) ($row['Item Name'] ?? ''));
            $cost     = trim((string) ($row['Cost Price'] ?? ''));
            $price    = trim((string) ($row['Unit Price'] ?? ''));
            $foreign  = null;
            $existing = $items[$id] ?? [];
            $profile  = $profiles[$id] ?? null;
            if ($extended) {
                try {
                    $foreign = ItemImportProfile::foreign($row);
                    if (($foreign !== null || ItemImportProfile::hasUnits($row)) && !$admin) {
                        $add($line, $row, 'review_permission');
                    }
                    if ($foreign !== null && !$fxEnabled) {
                        $add($line, $row, 'foreign_cost');
                    } elseif ($foreign !== null && $cost === '') {
                        $currency = $foreign[0];
                        if (!array_key_exists($currency, $rates)) {
                            try {
                                $rates[$currency] = model(PurchaseFxRate::class)->snapshot($currency, $now, $now)['yer_per_unit'];
                            } catch (DomainException $error) {
                                $rates[$currency] = null;
                            }
                        }
                        if ($rates[$currency] === null) {
                            $add($line, $row, 'foreign_cost');
                        }
                    }
                } catch (DomainException $error) {
                    $add($line, $row, 'foreign_cost');
                }
            }
            if ($id <= 0) {
                foreach (['Item Name' => $name, 'Unit Price' => $price] as $field => $value) {
                    if ($value === '') {
                        $add($line, $row, 'required', $field);
                    }
                }
                if ($extended && $cost === '' && $foreign === null) {
                    $add($line, $row, 'required', 'Cost Price');
                }
            }

            foreach (['Item Name', 'Category', 'Description', 'HSN'] as $field) {
                $value = trim((string) ($row[$field] ?? ''));
                if (mb_strlen($value) > ($field === 'HSN' ? 32 : 255) || preg_match('/[\x00-\x1f\x7f]/u', $value)) {
                    $add($line, $row, 'format', $field);
                }
            }
            $image = trim((string) ($row['Image'] ?? ''));
            if ($image !== '' && !SafeMedia::validReference($image, true)) {
                $add($line, $row, 'format', 'Image');
            }
            if ($extended) {
                $supplier = trim((string) ($row['Supplier ID'] ?? ''));
                if ($supplier !== '' && (!ctype_digit($supplier) || !isset($suppliers[(int) $supplier]))) {
                    $add($line, $row, 'invalid_id', 'Supplier ID');
                }

                foreach (['Allow Alt Description', 'Item has Serial Number'] as $field) {
                    $value = trim((string) ($row[$field] ?? ''));
                    if ($value !== '' && !in_array($value, ['0', '1'], true)) {
                        $add($line, $row, 'number', $field);
                    }
                }
                $taxNames = [];

                foreach ([1, 2] as $slot) {
                    $taxName    = trim((string) ($row["Tax {$slot} Name"] ?? ''));
                    $taxPercent = trim((string) ($row["Tax {$slot} Percent"] ?? ''));
                    if (($taxName === '') !== ($taxPercent === '') || mb_strlen($taxName) > 255 || preg_match('/[<>\x00-\x1f\x7f]/u', $taxName)
                                                                   || ($taxName !== '' && isset($taxNames[$taxName]))) {
                        $add($line, $row, 'format', "Tax {$slot} Name");
                    }
                    if ($taxName !== '') {
                        $taxNames[$taxName] = true;
                    }
                }
            }

            foreach ($attributes as $nameKey => $attribute) {
                $field = 'attribute_' . $nameKey;
                $value = (string) ($row[$field] ?? '');
                if ($value === '' || strcasecmp($value, '_DELETE_') === 0) {
                    continue;
                }
                $type = $attribute['definition_type'];
                if (($type === DROPDOWN && !in_array($value, $attribute['dropdown_values'] ?? [], true))
                    || ($type === DECIMAL && !is_numeric($value))
                    || ($type === DATE && !isValidDate($value))) {
                    $add($line, $row, 'review_attribute', $field);
                }
            }
            $numeric = ['Cost Price', 'Unit Price', 'Reorder Level', 'Tax 1 Percent', 'Tax 2 Percent'];

            foreach ($locations as $location) {
                $numeric[] = 'location_' . $location;
            }

            foreach ($numeric as $field) {
                $value = trim((string) ($row[$field] ?? ''));
                if ($value === '') {
                    continue;
                }

                try {
                    if ($extended) {
                        $quantity = str_starts_with($field, 'location_') || $field === 'Reorder Level';
                        $tax      = str_starts_with($field, 'Tax ');
                        ItemImportProfile::number($value, $tax ? 3 : ($quantity ? 12 : 13), $tax ? 4 : ($quantity ? 3 : 2));
                    } elseif (!is_numeric($value)) {
                        throw new DomainException('number');
                    }
                } catch (DomainException $error) {
                    $add($line, $row, 'number', $field);
                }
            }
            if ($extended && $admin && (ItemImportProfile::hasUnits($row) || $profile !== null)) {
                try {
                    $basePrice = $price !== '' ? $price : (string) ($existing['unit_price'] ?? '0');
                    $units     = ItemImportProfile::units($row, ItemUnitProfile::effectiveForBase($profile, (string) ($existing['unit_price'] ?? '0'))) ?? $profile;
                    if ($units !== null) {
                        ItemUnitProfile::validatePrices($units, ItemUnitProfile::canonicalCatalogPrice($basePrice));

                        foreach ($locations as $location) {
                            $quantity = trim((string) ($row['location_' . $location] ?? ''));
                            if ($quantity !== '') {
                                ItemUnitMath::quantity($quantity, false, $units['base_code'] === 'piece');
                            }
                        }
                    }
                } catch (DomainException $error) {
                    $add($line, $row, 'unit_fields');
                }
            }
            if (!isset($blocked[$line])) {
                if ($id > 0) {
                    $updates++;
                } else {
                    $new++;
                }
                if (count($sample) < 12) {
                    $sample[] = ['row' => $line, 'name' => $name !== '' ? $name : ($existing['name'] ?? ''), 'barcode' => $row['Barcode'] ?? '', 'operation' => $id > 0 ? 'update' : 'new'];
                }
            }
        }

        return [
            'total'       => count($rows),
            'ready'       => $new + $updates,
            'new'         => $new,
            'updates'     => $updates,
            'blocked'     => count($blocked),
            'issue_count' => $issueCount,
            'issues'      => $issues,
            'sample'      => $sample,
            'can_import'  => $rows !== [] && $blocked === [],
        ];
    }
}
