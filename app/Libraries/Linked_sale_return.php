<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/** Invoked by Sale::save_value inside the same transaction as stock and payment.
 * No HTTP-supplied proof, writes through a separate DB connection, or implicit refunds.
 */
final class Linked_sale_return
{
    public static function authorize(BaseConnection $db, int $originalId, int $customerId, array $items, string $total): ?array
    {
        if ($originalId <= 0 || count($items) !== 1
            || !preg_match('/\A[0-9]{1,13}(?:\.[0-9]{1,2}0*|\.0+)?\z/D', $total)
            || bccomp($total, '0', 2) <= 0) {
            return null;
        }
        $sales = $db->protectIdentifiers('sales', true);
        $debt = $db->protectIdentifiers('customer_receivables', true);
        // Lock the parent sale first, as in the collection flow.
        $original = $db->query("SELECT * FROM $sales WHERE sale_id = ? FOR UPDATE", [$originalId])->getRowArray();
        $receivable = $db->query("SELECT * FROM $debt WHERE sale_id = ? FOR UPDATE", [$originalId])->getRowArray();
        if (!$original || (int)$original['sale_status'] !== COMPLETED
            || !in_array((int)$original['sale_type'], [SALE_TYPE_POS, SALE_TYPE_INVOICE], true)
            || (int)($original['customer_id'] ?? NEW_ENTRY) !== $customerId
            || ($receivable && (int)$receivable['customer_id'] !== $customerId)) {
            return null;
        }
        $lines = $db->table('sales_items')->where('sale_id', $originalId)->get()->getResultArray();
        if (count($lines) !== 1 || $db->table('sales_taxes')->where('sale_id', $originalId)->countAllResults() > 0) {
            return null;
        }
        $line = $lines[0];
        $item = array_values($items)[0];
        $qty = (string)($item['quantity'] ?? '');
        $price = (string)($item['price'] ?? '');
        if (!preg_match('/\A-[0-9]{1,9}(?:\.[0-9]{1,3}0*|\.0+)?\z/D', $qty)
            || !preg_match('/\A[0-9]{1,13}(?:\.[0-9]{1,2}0*|\.0+)?\z/D', $price)
            || bccomp($qty,'0',3)>=0
            || (int)$line['item_id'] !== (int)($item['item_id'] ?? 0)
            || (int)$line['item_location'] !== (int)($item['item_location'] ?? -1)
            || (string)$line['serialnumber'] !== (string)($item['serialnumber'] ?? '')
            || bccomp((string)$line['item_unit_price'], $price, 8) !== 0
            || bccomp((string)$line['discount'], '0', 8) !== 0
            || bccomp((string)($item['discount'] ?? '0'), '0', 8) !== 0
            || bccomp((string)$line['quantity_purchased'], '0', 3) <= 0) {
            return null;
        }
        $sourceItem = $db->table('items')->where('item_id',(int)$line['item_id'])->get()->getRowArray();
        if (!$sourceItem || (int)$sourceItem['stock_type'] !== HAS_STOCK || !empty($sourceItem['deleted'])) {
            return null;
        }
        $returnedQty = bcsub('0', $qty, 3);
        $refunded = $db->table('pos_linked_returns')->selectSum('returned_quantity')->selectSum('amount')
            ->where('original_sale_id', $originalId)->get()->getRowArray();
        // Cap both quantity and the amount. No fractional rounding differences
        // or discounted/freely edited price totals enter this first slice.
        $priorQty = (string)($refunded['returned_quantity'] ?? '0');
        $priorAmount = (string)($refunded['amount'] ?? '0');
        $exact = bcmul($returnedQty, $price, 5);
        $gross = bcmul((string)$line['quantity_purchased'], $price, 5);
        if (bccomp($exact, $total, 5) !== 0 || bccomp($gross, bcadd($gross,'0',2),5)!==0
            || bccomp(bcadd($returnedQty,$priorQty,3),(string)$line['quantity_purchased'],3)>0
            || bccomp(bcadd($total,$priorAmount,2),$gross,2)>0) {
            return null;
        }
        $payments = $db->table('sales_payments')->where('sale_id',$originalId)->get()->getResultArray();
        if ($receivable) {
            if ($payments !== [] || $db->table('customer_collection_receipts')->where('sale_id',$originalId)->countAllResults()>0
                || bccomp((string)$receivable['original_due'],$gross,2)!==0) {
                return null;
            }
            $credits = $db->table('customer_return_credits')->selectSum('amount')->where('original_sale_id',$originalId)
                ->get()->getRowArray()['amount'] ?? '0';
            if (bccomp($total,bcsub((string)$receivable['original_due'],(string)$credits,2),2)>0) {
                return null;
            }
            $kind = 'debt_credit';
        } else {
            $cash = '0.00';
            foreach ($payments as $payment) {
                if ($payment['payment_type'] !== lang('Sales.cash') || (int)$payment['cash_adjustment'] !== 0) {
                    return null;
                }
                $cash = bcadd($cash,bcsub((string)$payment['payment_amount'],(string)$payment['cash_refund'],2),2);
            }
            if (bccomp($cash,$gross,2)!==0 || bccomp($cash,'0',2)<=0) {
                return null;
            }
            $kind = 'cash_refund';
        }
        return [
            'original_sale_id'=>$originalId, 'original_line'=>(int)$line['line'],
            'returned_quantity'=>$returnedQty, 'amount'=>bcadd($total,'0',2), 'kind'=>$kind,
        ];
    }
}

