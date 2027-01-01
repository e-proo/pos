<?php

namespace App\Libraries;

use App\Models\ItemUnitProfile;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/** Recalculates the original-invoice settlement using committed amounts.
 * Preview is informational; commit calls the same calculation with locking reads.
 */
final class Linked_sale_return
{
    private static function rows(BaseConnection $db, string $table, string $column, int $id, bool $lock): array
    {
        $query = $db->table($table)->where($column, $id)->getCompiledSelect();
        return $db->query($query . ($lock ? ' FOR UPDATE' : ''))->getResultArray();
    }

    public static function alreadyReturned(BaseConnection $db, int $originalId, bool $lock = false): array
    {
        $header = $db->protectIdentifiers('pos_linked_returns', true);
        $lines = $db->protectIdentifiers('pos_linked_return_lines', true);
        $rows = $db->query("SELECT l.original_line, l.returned_quantity FROM $lines l JOIN $header r ON r.return_sale_id = l.return_sale_id WHERE r.original_sale_id = ?" . ($lock ? ' FOR UPDATE' : ''), [$originalId])->getResultArray();
        $result = [];
        foreach ($rows as $row) {
            $line = (int) $row['original_line'];
            $result[$line] = bcadd($result[$line] ?? '0', $row['returned_quantity'], 3);
        }
        return $result;
    }

    public static function authorize(BaseConnection $db, int $originalId, int $customerId, array $items, ?string $total = null, bool $lock = true): ?array
    {
        if ($originalId <= 0 || count($items) === 0
            || ($total !== null && (!preg_match('/\A[0-9]{1,13}(?:\.[0-9]{1,2}0*|\.0+)?\z/D', $total)
            || bccomp($total, '0', 2) <= 0))) {
            return null;
        }
        // Same lock order as customer-level collection/correction: customer,
        // original sale, receivable, then its immutable child transactions.
        if ($lock && $customerId > 0) {
            if (!self::rows($db, 'customers', 'person_id', $customerId, true)) {
                return null;
            }
        }
        $original   = self::rows($db, 'sales', 'sale_id', $originalId, $lock)[0] ?? null;
        $receivable = self::rows($db, 'customer_receivables', 'sale_id', $originalId, $lock)[0] ?? null;
        if (!$original || (int) $original['sale_status'] !== COMPLETED
                       || !in_array((int) $original['sale_type'], [SALE_TYPE_POS, SALE_TYPE_INVOICE], true)
                       || (int) ($original['customer_id'] ?? NEW_ENTRY) !== $customerId
                       || ($receivable && (int) $receivable['customer_id'] !== $customerId)) {
            return null;
        }
        $lines = array_column(self::rows($db, 'sales_items', 'sale_id', $originalId, $lock), null, 'line');
        if (!$lines) {
            return null;
        }
        // Historical package prices now keep their immutable anchor in a
        // separate table. Compare the same complete snapshot as the cart.
        foreach (self::rows($db, 'pos_sale_unit_price_anchors', 'sale_id', $originalId, $lock) as $anchor) {
            $number = (int) $anchor['line'];
            if (!isset($lines[$number]) || (int) $lines[$number]['item_id'] !== (int) $anchor['item_id']) {
                return null;
            }
            $lines[$number]['unit_price_base'] = $anchor['unit_price_base'];
        }
        $salesTaxes = self::rows($db, 'sales_taxes', 'sale_id', $originalId, $lock);
        $itemTaxes  = self::rows($db, 'sales_items_taxes', 'sale_id', $originalId, $lock);
        // Lock affected catalogue rows in numeric order before checking them,
        // matching the parent sale transaction's catalogue/quantity lock order.
        $ids = array_unique(array_map('intval', array_column($items, 'item_id')));
        if (!$ids) {
            return null;
        }
        sort($ids, SORT_NUMERIC);
        $itemQuery = $db->table('items')->select('item_id, stock_type, deleted')
            ->whereIn('item_id', $ids)->orderBy('item_id')->getCompiledSelect();
        $sourceItems     = array_column($db->query($itemQuery . ($lock ? ' LOCK IN SHARE MODE' : ''))->getResultArray(), null, 'item_id');
        $priorQuantities = self::alreadyReturned($db, $originalId, $lock);
        $settledLines    = [];
        $quantityTotal   = '0.000';

        foreach ($items as $item) {
            $source = (int) ($item['return_original_line'] ?? -1);
            $line   = $lines[$source] ?? null;
            $qty    = (string) ($item['quantity'] ?? '');
            $price  = (string) ($item['price'] ?? '');
            if (!$line || isset($settledLines[$source])
                       || !preg_match('/\A-[0-9]{1,9}(?:\.[0-9]{1,3}0*|\.0+)?\z/D', $qty)
                       || !preg_match('/\A[0-9]{1,13}(?:\.[0-9]{1,8}0*|\.0+)?\z/D', $price)
                       || bccomp($qty, '0', 3) >= 0
                       || (int) $line['item_id'] !== (int) ($item['item_id'] ?? 0)
                       || (int) $line['item_location'] !== (int) ($item['item_location'] ?? -1)
                       || (string) $line['serialnumber'] !== (string) ($item['serialnumber'] ?? '')
                       || bccomp((string) $line['item_unit_price'], $price, 8) !== 0
                       || (int) $line['discount_type'] !== (int) ($item['discount_type'] ?? -1)
                       || bccomp((string) ($item['discount'] ?? '0'), (string) $line['discount'], 8) !== 0) {
                return null;
            }
            if (($item['unit_snapshot'] ?? null) !== ItemUnitProfile::storedSnapshot($line)) {
                return null;
            }
            if (isset($item['unit_snapshot'])) {
                try {
                    ItemUnitMath::soldBase($item);
                } catch (DomainException) {
                    return null;
                }
            }
            $sourceItem = $sourceItems[(int) $line['item_id']] ?? null;
            if (!$sourceItem || (int) $sourceItem['stock_type'] !== HAS_STOCK || !empty($sourceItem['deleted'])) {
                return null;
            }
            $returnedQty = bcsub('0', $qty, 3);
            if (bccomp(bcadd($returnedQty, $priorQuantities[$source] ?? '0', 3), $line['quantity_purchased'], 3) > 0) {
                return null;
            }
            $quantityTotal         = bcadd($quantityTotal, $returnedQty, 3);
            $settledLines[$source] = ['original_line' => $source, 'returned_quantity' => $returnedQty, 'cost' => $line['item_cost_price'], 'return_line' => (int) $item['line']];
        }
        $priorAmount   = '0.00';
        $previousScale = null;

        foreach (self::rows($db, 'pos_linked_returns', 'original_sale_id', $originalId, $lock) as $prior) {
            $priorAmount = bcadd($priorAmount, $prior['amount'], 2);
            $scale       = isset($prior['historical_scale']) ? (int) $prior['historical_scale'] : 2;
            if ($previousScale !== null && $previousScale !== $scale) {
                return null;
            }
            $previousScale = $scale;
        }

        $credits = '0.00';

        foreach (self::rows($db, 'customer_return_credits', 'original_sale_id', $originalId, $lock) as $credit) {
            $credits = bcadd($credits, $credit['amount'], 2);
        }
        $collected          = '0.00';
        $collectionPayments = [];

        foreach (self::rows($db, 'customer_collection_receipts', 'sale_id', $originalId, $lock) as $receipt) {
            $collected = bcadd($collected, $receipt['amount'], 2);
            if ($receipt['payment_id'] !== null) {
                $collectionPayments[(int) $receipt['payment_id']] = true;
            }
        }
        $allowed = SaleTenderPolicy::bankTypes();

        foreach (['en', 'ar-EG', 'ar-LB'] as $locale) {
            $allowed[] = lang('Sales.cash', [], $locale);
            $allowed[] = lang('Sales.bank_transfer', [], $locale);
            $allowed[] = lang('Sales.wallet', [], $locale);
        }
        $originalPaid = '0.00';
        foreach (self::rows($db, 'sales_payments', 'sale_id', $originalId, $lock) as $payment) {
            if (isset($collectionPayments[(int)$payment['payment_id']])) continue;
            if (!in_array($payment['payment_type'], $allowed, true) || (int)$payment['cash_adjustment'] !== 0) return null;
            $net = bcsub($payment['payment_amount'], $payment['cash_refund'], 4);
            if (bccomp($net, '0', 4) < 0 || bccomp($net, bcadd($net, '0', 2), 4) !== 0) return null;
            $originalPaid = bcadd($originalPaid, $net, 2);
        }
        $originalDue = (string)($receivable['original_due'] ?? '0.00');
        $gross = bcadd($originalPaid, $originalDue, 2);
        if ($priorQuantities !== []) {
            $priorSelections = [];
            foreach ($priorQuantities as $number=>$quantity) {
                if (!isset($lines[$number])) return null;
                $priorSelections[$number]=['original_line'=>$number,'returned_quantity'=>$quantity,'return_line'=>$number];
            }
            $previous = HistoricalReturnAmounts::calculate($lines,$salesTaxes,$itemTaxes,$priorSelections,[],$gross,$previousScale);
            if ($previous === null || bccomp($previous['amount'],$priorAmount,2)!==0) return null;
        }
        $historical = HistoricalReturnAmounts::calculate($lines, $salesTaxes, $itemTaxes,
            $settledLines, $priorQuantities, $gross, $previousScale);
        if ($historical === null || bccomp($historical['amount'],'0',2)<=0
            || ($total !== null && bccomp($historical['amount'],$total,2)!==0)
            || bccomp(bcadd($historical['amount'],$priorAmount,2),$gross,2)>0) return null;
        $total = $historical['amount'];
        $settledLines = $historical['lines'];
        $remaining = bcsub(bcsub($originalDue, $collected, 2), $credits, 2);
        $refundable = bcsub(bcadd($originalPaid, $collected, 2), bcsub($priorAmount, $credits, 2), 2);
        if (bccomp($remaining, '0', 2) < 0 || bccomp($refundable, '0', 2) < 0 || bccomp($collected, '0', 2) < 0) return null;
        $debt = bccomp($total, $remaining, 2) > 0 ? $remaining : bcadd($total, '0', 2);
        $refund = bcsub($total, $debt, 2);
        if (bccomp($refund, $refundable, 2) > 0) return null;
        ksort($settledLines);
        $result = [
            'original_sale_id' => $originalId,
            'original_line' => (int)array_key_first($settledLines),
            'returned_quantity' => $quantityTotal,
            'amount' => bcadd($total, '0', 2),
            'debt_amount' => $debt,
            'refund_amount' => $refund,
            'remaining' => $remaining,
            'remaining_after' => bcsub($remaining, $debt, 2),
            'lines' => $settledLines,
            'historical_scale' => $historical['scale'],
            'historical' => $historical,
        ];
        $result['review'] = hash('sha256', serialize($result));
        return $result;
    }
}
