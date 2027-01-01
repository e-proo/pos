<?php

namespace App\Models\Reports;

use App\Models\FxRetail;
use App\Models\Item;
use App\Models\ItemUnitProfile;
use App\Models\Stock_location;

/**
 * @property Item item
 */
class Inventory_summary extends Report
{
    /**
     * @return list<array>
     */
    public function getDataColumns(): array
    {
        return [
            ['item_name' => lang('Reports.item_name')],
            ['item_number' => lang('Reports.item_number')],
            ['category' => lang('Reports.category')],
            ['quantity' => lang('Reports.quantity')],
            ['low_sell_quantity' => lang('Reports.low_sell_quantity')],
            ['reorder_level' => lang('Reports.reorder_level')],
            ['location_name' => lang('Reports.stock_location')],
            ['cost_price' => lang('Reports.cost_price'), 'sorter' => 'number_sorter'],
            ['unit_price' => lang('Reports.unit_price'), 'sorter' => 'number_sorter'],
            ['subtotal' => lang('Reports.sub_total_value'), 'sorter' => 'number_sorter'],
        ];
    }

    public function getData(array $inputs): array
    {
        $item             = model(Item::class);
        $allowedLocations = array_keys(model(Stock_location::class)->get_allowed_locations());
        if ($allowedLocations === []) {
            return [];
        }

        $builder = $this->db->table('items');
        $builder->select(
            str_replace('items.', $this->db->prefixTable('items') . '.', $item->get_item_name('name')) . ',
            items.item_id, item_quantities.location_id, items.receiving_quantity,
            items.item_number,
            items.category,
            item_quantities.quantity,
            items.reorder_level,
            stock_locations.location_name,
            items.cost_price,
            items.unit_price',
        );
        $itemsTable      = $this->db->prefixTable('items');
        $quantitiesTable = $this->db->prefixTable('item_quantities');
        $builder->select("({$quantitiesTable}.quantity * {$itemsTable}.qty_per_pack) AS low_sell_quantity, ({$itemsTable}.cost_price * {$quantitiesTable}.quantity) AS sub_total_value", false);
        $builder->join('item_quantities', 'items.item_id = item_quantities.item_id');
        $builder->join('stock_locations', 'item_quantities.location_id = stock_locations.location_id');
        $builder->where('items.deleted', 0);
        $builder->where('items.stock_type', 0);
        $builder->where('stock_locations.deleted', 0);
        $builder->whereIn('stock_locations.location_id', $allowedLocations);

        // Should be corresponding to the values Inventory_summary::getItemCountDropdownArray() returns
        if ($inputs['item_count'] === 'zero_and_less') {
            $builder->where('item_quantities.quantity <=', 0);
        } elseif ($inputs['item_count'] === 'more_than_zero') {
            $builder->where('item_quantities.quantity >', 0);
        }

        if ($inputs['location_id'] !== 'all') {
            $builder->where('stock_locations.location_id', $inputs['location_id']);
        }

        $builder->orderBy('items.name');
        $builder->orderBy('items.qty_per_pack');

        $rows     = $builder->get()->getResultArray();
        $profiles = model(ItemUnitProfile::class)->forItems(array_column($rows, 'item_id'));

        foreach ($rows as &$row) {
            $row['quantity_display'] = ItemUnitProfile::displayQuantity((string) $row['quantity'], $profiles[(int) $row['item_id']] ?? null, (string) $row['receiving_quantity']);
        }
        unset($row);

        return $rows;
    }

    /**
     * calculates the total value of the given inventory summary by summing all sub_total_values (see Inventory_summary::getData())
     *
     * @param array $inputs expects the reports-data-array which Inventory_summary::getData() returns
     */
    public function getSummaryData(array $inputs): array
    {
        $return = [
            'total_inventory_value'   => 0,
            'total_quantity'          => 0,
            'total_low_sell_quantity' => 0,
            'total_retail'            => 0,
        ];

        foreach ($inputs as $input) {
            $return['total_inventory_value'] += $input['sub_total_value'];
            $return['total_quantity'] += $input['quantity'];
            $return['total_low_sell_quantity'] += $input['low_sell_quantity'];
            $return['total_retail'] += $input['unit_price'] * $input['quantity'];
        }

        return $return;
    }

    /**
     * Historical accounting values remain in YER; foreign estimates use only
     * validated original-cost references, never today's exchange rate.
     */
    public function getCurrencyBreakdown(array $rows): array
    {
        if ($rows === []) {
            return self::summarizeCurrencies([], [], [], []);
        }
        $ids        = array_values(array_unique(array_column($rows, 'item_id')));
        $locations  = array_values(array_unique(array_column($rows, 'location_id')));
        $references = model(FxRetail::class)->inventoryDisplayData($ids);
        $sources    = [];
        if ($this->db->tableExists('fx_retail_sources')) {
            $sources = array_column($this->db->table('fx_retail_sources')->select('item_id,currency_code,margin_kind')
                ->whereIn('item_id', $ids)->get()->getResultArray(), null, 'item_id');
        }
        $history = [];
        if ($this->db->tableExists('purchase_currency_invoice_lines') && $this->db->tableExists('purchase_currency_invoices')
            && $this->db->tableExists('quick_invoice_line_reversals')) {
            $currencies = $this->db->table('purchase_currency_invoice_lines l')
                ->select('l.item_id,l.location_id,h.currency_code')->distinct()
                ->join('purchase_currency_invoices h', 'h.invoice_id = l.invoice_id')
                ->join('quick_invoice_line_reversals qr', 'qr.invoice_line_id = l.quick_invoice_line_id', 'left')
                ->where('h.status', 'posted')->where('qr.invoice_line_id', null)
                ->where('l.base_quantity >', 0)->whereIn('l.item_id', $ids)->whereIn('l.location_id', $locations)
                ->get()->getResultArray();

            foreach ($currencies as $currency) {
                $history[$currency['item_id']][$currency['location_id']][] = $currency['currency_code'];
            }
        }

        return self::summarizeCurrencies($rows, $references, $sources, $history);
    }

    /**
     * Classification follows the currently recorded purchase currency, not
     * its historical invoices or retail-price review state. Foreign estimates
     * require a compatible validated reference; missing values are explicit.
     */
    public static function summarizeCurrencies(array $rows, array $references, array $sources, array $history): array
    {
        $result = [
            'YER'     => ['accounting' => '0', 'documented' => '0', 'undocumented' => '0'],
            'SAR'     => ['accounting' => '0', 'estimate' => '0', 'missing_accounting' => '0', 'missing_count' => 0],
            'USD'     => ['accounting' => '0', 'estimate' => '0', 'missing_accounting' => '0', 'missing_count' => 0],
            'unknown' => ['accounting' => '0'],
        ];

        foreach ($rows as $row) {
            $id         = $row['item_id'];
            $location   = $row['location_id'];
            $reference  = $references[$id] ?? [];
            $currency   = $reference['original_currency'] ?? null;
            $source     = $sources[$id] ?? null;
            $observed   = array_values(array_unique($history[$id][$location] ?? []));
            $value      = (string) $row['sub_total_value'];
            $group      = 'unknown';
            $documented = false;

            // A foreign reference and its rounded accounting cost in YER
            // are two values of the same item, not competing currencies.
            $recordedCurrency = $source['currency_code'] ?? null;
            if (in_array($currency, ['YER', 'SAR', 'USD'], true)) {
                $group      = $currency;
                $documented = $currency === 'YER';
            } elseif (in_array($recordedCurrency, ['SAR', 'USD'], true) && ($source['margin_kind'] ?? '') !== 'manual') {
                $group = $recordedCurrency;
            } elseif ($recordedCurrency === 'YER') {
                $group      = 'YER';
                $documented = $source['margin_kind'] !== 'manual' || $observed === ['YER'];
            } elseif ($source === null) {
                if (count($observed) === 1 && in_array($observed[0], ['YER', 'SAR', 'USD'], true)) {
                    $group      = $observed[0];
                    $documented = $group === 'YER';
                } elseif ($observed === []) {
                    $group = 'YER';
                }
            }

            $result[$group]['accounting'] = bcadd($result[$group]['accounting'], $value, 12);
            if ($group === 'YER') {
                $key                  = $documented ? 'documented' : 'undocumented';
                $result[$group][$key] = bcadd($result[$group][$key], $value, 12);
            } elseif ($group === 'SAR' || $group === 'USD') {
                if ($currency === $group && isset($reference['original_cost'])) {
                    $estimate                   = bcmul((string) $reference['original_cost'], (string) $row['quantity'], 12);
                    $result[$group]['estimate'] = bcadd($result[$group]['estimate'], $estimate, 12);
                } elseif (bccomp((string) $row['quantity'], '0', 12) !== 0) {
                    $result[$group]['missing_accounting'] = bcadd($result[$group]['missing_accounting'], $value, 12);
                    $result[$group]['missing_count']++;
                }
            }
        }

        return $result;
    }

    /**
     * returns the array for the dropdown-element item-count in the form for the inventory summary-report
     */
    public function getItemCountDropdownArray(): array
    {
        return [
            'all'            => lang('Reports.all'),
            'zero_and_less'  => lang('Reports.zero_and_less'),
            'more_than_zero' => lang('Reports.more_than_zero'),
        ];
    }
}
