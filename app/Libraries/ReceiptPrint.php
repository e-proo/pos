<?php

namespace App\Libraries;

use Picqer\Barcode\BarcodeGeneratorPNG;
use Throwable;

/** Maps committed sale/return/collection records to the shared native PDF contract. */
final class ReceiptPrint
{
    public const PAPER_KEY = 'pos_receipt_paper';
    public const PAPER_DEFAULT = 'thermal-58';
    public const PAPERS = ['thermal-58', 'thermal-80', 'a4'];

    public static function paper(array $settings): string
    {
        $paper = $settings[self::PAPER_KEY] ?? null;
        return in_array($paper, self::PAPERS, true) ? $paper : self::PAPER_DEFAULT;
    }

    /** The office field is optional. A bare negative answer is not a return policy. */
    public static function returnPolicy(mixed $value): string
    {
        $text = trim(self::plain(is_string($value) ? $value : ''));
        return in_array(mb_strtolower($text), ['', 'لا', 'no', 'none', 'لا يوجد', 'test'], true) ? '' : $text;
    }

    public static function label(string $key): string
    {
        $tag = 'ReceiptPrint.' . $key;
        $text = lang($tag);
        return ($text === $tag || $text === '') ? lang($tag, [], 'en') : $text;
    }

    public static function saleSettlement(array $tenders, ?array $receivable): array
    {
        $paid = $change = $legacyDue = $adjustment = '0.0000';
        $methods = [];
        $documented = $receivable !== null;
        $dueTypes = array_unique([lang('Sales.due'), lang('Sales.due', [], 'en'),
            lang('Sales.due', [], 'ar-EG'), lang('Sales.due', [], 'ar-LB')]);
        foreach ($tenders as $tender) {
            $amount = (string) $tender['payment_amount'];
            $refund = (string) ($tender['cash_refund'] ?? '0');
            $type = (string) $tender['payment_type'];
            if (!empty($tender['cash_adjustment'])) {
                $adjustment = bcadd($adjustment, $amount, 4);
                continue;
            }
            $documented = true;
            if (in_array($type, $dueTypes, true)) {
                $legacyDue = bcadd($legacyDue, $amount, 4);
                continue;
            }
            $net = bcsub($amount, $refund, 4);
            $paid = bcadd($paid, $net, 4);
            $change = bcadd($change, $refund, 4);
            $method = explode(':', $type, 2)[0];
            if (in_array($method, SaleTenderPolicy::bankTypes(), true)) {
                $method = lang('SalesCheckout.bank_transfer');
            }
            $methods[$method] = bcadd($methods[$method] ?? '0', $net, 4);
        }
        $due = (string) ($receivable['original_due'] ?? $legacyDue);
        return [
            'paid' => $paid, 'change' => $change, 'due' => $due, 'adjustment' => $adjustment,
            'total' => bcadd($paid, $due, 4), 'methods' => $methods, 'documented' => $documented,
        ];
    }

    /** Shared native PDF / HTML fallback settlement rows, using committed facts. */
    public static function returnSettlement(array $return): array
    {
        $debt = (string)($return['debt_amount'] ?? ($return['kind'] === 'debt_credit' ? $return['amount'] : '0'));
        $refund = (string)($return['refund_amount'] ?? bcsub((string)$return['amount'], $debt, 2));
        $rows = [];
        if (bccomp($debt, '0', 2) > 0) $rows[] = [lang('CustomerActivity.debt_credit'), $debt, true];
        if (bccomp($refund, '0', 2) > 0) {
            $channel = $return['refund_channel'] ?? ($return['kind'] === 'cash_refund' ? 'cash' : '');
            $rows[] = [lang($channel === 'bank' ? 'LinkedReturn.bank_confirm' : 'LinkedReturn.cash_refunded'), $refund, true];
            if ($channel === 'bank' && !empty($return['refund_reference'])) {
                $rows[] = [lang('LinkedReturn.reference'), (string)$return['refund_reference'], false];
            }
        }
        return $rows;
    }

    private static function plain(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function receiptReference(array $receipt): string
    {
        if (!empty($receipt['opening_id'])) {
            return lang('OpeningBalances.record') . ' ' . ($receipt['source_ref'] ?? $receipt['invoice_number'] ?? ('#' . $receipt['opening_id']));
        }
        return $receipt['invoice_number'] ?: ('POS ' . $receipt['sale_id']);
    }

    private static function pairs(array $values, bool $emphasize = false): array
    {
        return ['type' => 'summary', 'values' => $values, 'compact' => true, 'emphasizeLast' => $emphasize];
    }

    public static function sale(array $data, array $settings, array $tenders, ?array $receivable, ?array $return): array
    {
        $isReturn  = !empty($data['receipt_is_return']);
        $financial = self::saleSettlement($tenders, $receivable);
        $due       = $financial['due'];
        $credit    = !$isReturn && bccomp($due, '0', 4) > 0;
        $template  = $data['receipt_template_view'] ?? 'receipt_default';
        $compact   = $template === 'receipt_58mm';
        $short     = $template === 'receipt_short';
        $money     = static fn ($value): string => to_currency_no_money((string) $value);
        $currency  = trim((string) ($settings['currency_code'] ?? '')) ?: (string) ($settings['currency_symbol'] ?? '');
        $title     = $isReturn ? self::label('return_receipt') : lang($credit ? 'SalesCheckout.credit_receipt' : 'SalesCheckout.thermal_sale_receipt');
        $meta      = [[lang('Sales.id'), (string) $data['sale_id']], [lang('Sales.date'), (string) $data['transaction_time']]];
        if (!empty($data['customer'])) {
            $meta[] = [lang('Customers.customer'), self::plain((string) $data['customer'])];
        }
        if (!empty($data['invoice_number'])) {
            $meta[] = [lang('Sales.invoice_number'), self::plain((string) $data['invoice_number'])];
        }
        if ($isReturn && !empty($return['original_sale_id'])) {
            $meta[] = [lang('Receivables.original_receipt'), 'POS ' . $return['original_sale_id']];
        }
        $meta[]       = [lang('Employees.employee'), self::plain((string) ($data['employee'] ?? ''))];
        $rows         = [];
        $qty          = '0';
        $showDiscount = !$isReturn && !empty($settings['receipt_show_total_discount']);

        foreach ($data['cart'] as $item) {
            if (!$compact && !$short && (int) ($item['print_option'] ?? PRINT_YES) !== PRINT_YES) {
                continue;
            }
            $name = self::plain(trim($item['name'] . ' ' . ($item['attribute_values'] ?? '')));
            // A customer's receipt shows the product name and selected attributes,
            // not internal item/catalog descriptions (including demo notes).
            if (!empty($settings['receipt_show_serialnumber']) && !empty($item['serialnumber'])) {
                $name .= "\n" . self::plain($item['serialnumber']);
            }
            if (!empty($settings['receipt_show_tax_ind']) && !empty($item['taxed_flag'])) {
                $name .= ' ' . $item['taxed_flag'];
            }
            if (bccomp((string) ($item['discount'] ?? '0'), '0', 4) > 0) {
                $name .= "\n" . lang('Sales.discount') . ' ' . ((int) $item['discount_type'] === FIXED
                    ? $money($item['discount']) : to_decimals((string) $item['discount']) . '%');
                if ($showDiscount) {
                    $name .= ' · ' . lang('Sales.total') . ' ' . $money($item['discounted_total']);
                }
            }
            $qty   = bcadd($qty, (string) $item['quantity'], 4);
            $total = $money($item[$showDiscount ? 'total' : 'discounted_total']);
            $row   = [$name, isset($item['unit_snapshot']) ? ItemUnitMath::compact((string) $item['quantity']) : to_quantity_decimals((string) $item['quantity'])];
            if (!$short) {
                $row[] = $money($item['price']);
            }
            $row[]  = $total;
            $rows[] = $row;
        }
        $columns = [lang('SalesCheckout.thermal_item'), lang('Sales.quantity')];
        if (!$short) {
            $columns[] = lang('Items.unit_price');
        }
        $columns[] = lang('Sales.total');
        $summary   = [[lang('SalesCheckout.thermal_quantity_total'), to_quantity_decimals($qty)]];
        if ($showDiscount && bccomp((string) ($data['discount'] ?? '0'), '0', 4) > 0) {
            $summary[] = [lang('Sales.sub_total'), $money($data['prediscount_subtotal'])];
            $summary[] = [lang('Sales.discount'), $money(bcsub('0', (string) $data['discount'], 4))];
        }
        if (!empty($settings['receipt_show_taxes']) || ($isReturn && !empty($data['taxes']))) {
            $summary[] = [lang('Sales.sub_total'), $money($data['subtotal'])];
            foreach ($data['taxes'] as $tax) {
                $summary[] = [(float) $tax['tax_rate'] . '% ' . self::plain($tax['tax_group']), to_currency_tax((string) $tax['sale_tax_amount'])];
            }
        }
        if (!$isReturn && bccomp($financial['adjustment'], '0', 4) !== 0) {
            $summary[] = [lang('Sales.cash_adjustment'), $money($financial['adjustment'])];
        }
        // Return value and its settlement are the committed linked-return amounts.
        // Non-linked historical returns must not be represented as confirmed refunds.
        $total = $isReturn ? ($return['amount'] ?? ltrim((string) $data['total'], '-'))
            : ($financial['documented'] ? $financial['total'] : (string) $data['total']);
        $summary[] = [$isReturn ? ($return === null ? lang('Sales.total') : lang('CustomerActivity.return_total')) : lang('SalesCheckout.thermal_final_total'), $money($total)];
        $settlement = [];
        if ($isReturn) {
            if ($return === null) {
                $settlement[] = [self::label('settlement'), lang('CustomerActivity.unknown')];
            } else {
                foreach (self::returnSettlement($return) as [$label, $amount, $isMoney]) {
                    $settlement[] = [$label, $isMoney ? $money($amount) : $amount];
                }
            }
        } else {
            if (count($financial['methods']) === 1) {
                $settlement[] = [lang('SalesCheckout.thermal_payment_method'), self::plain((string) array_key_first($financial['methods']))];
            } else {
                foreach ($financial['methods'] as $method => $amount) $settlement[] = [self::plain($method), $money($amount)];
            }
            $settlement[] = [lang('SalesCheckout.paid'), $money($financial['paid'])];
            if ($credit) $settlement[] = [lang('SalesCheckout.unpaid'), $money($due)];
            if (bccomp($financial['change'], '0', 4) > 0) $settlement[] = [lang('SalesCheckout.change'), $money($financial['change'])];
            if (isset($data['cur_giftcard_value']) && array_key_exists(lang('Sales.giftcard'), $financial['methods'])) {
                $settlement[] = [lang('Sales.giftcard_balance'), $money($data['cur_giftcard_value'])];
            }
        }
        $sections = [self::pairs($meta), ['type'=>'table','columns'=>$columns,'rows'=>$rows,
            'weights'=>$short ? [6,1.5,2.5] : [5.5,1.3,1.6,1.6],
            'numeric'=>$short ? [1,2] : [1,2,3]], self::pairs($summary, true), self::pairs($settlement, true)];
        $policy = self::returnPolicy($settings['return_policy'] ?? '');
        if ($policy !== '') $sections[] = ['type'=>'text','text'=>$policy];
        // Standard receipt templates historically contain a receipt barcode. Keep
        // the sale reference scannable; the compact template never printed it.
        if (!$compact) {
            try {
                $generator = new BarcodeGeneratorPNG();
                $png = $generator->getBarcode($data['sale_id'], $generator::TYPE_CODE_128, 2, 45);
                $sections[] = ['type'=>'barcode','image'=>'data:image/png;base64,' . base64_encode($png),'text'=>(string) $data['sale_id']];
            } catch (Throwable $error) {
                // The already printed POS reference remains usable if the image cannot be generated.
            }
        }
        if (empty($settings['receipt_show_company_name'])) $settings['company'] = '';
        return array_replace(PrintDocument::document($settings, $title, $sections, [
            'subtitle'=>(string) $data['sale_id'], 'period'=>(string) $data['transaction_time'],
            'scopeLabel'=>$isReturn ? '' : ($credit ? lang(bccomp($financial['paid'], '0', 4) > 0 ? 'CustomerActivity.mixed' : 'SalesCheckout.full_credit') : ''),
            'currency'=>$currency, 'paper'=>self::paper($settings),
        ]), ['logo'=>'', 'receiptStyle'=>true, 'receiptMeta'=>true, 'receiptFontSize'=>max(8, min(13, (float) ($settings['receipt_font_size'] ?? 12) * .75))]);
    }

    public static function collection(array $receipt, array $settings): array
    {
        $money = PrintDocument::formatter($settings);
        $customer = self::plain(trim(($receipt['first_name'] ?? '') . ' ' . ($receipt['last_name'] ?? '')));
        $meta = [[lang('ReceivableAging.name'), $customer]];
        $correction = $receipt['correction_of'] ?? null;
        $reversed = bccomp($receipt['amount'], '0', 2) < 0;
        if ($correction) {
            $meta[] = [lang('CollectionCorrections.original'), '#' . $correction['original_receipt_id']];
            $meta[] = [lang('CollectionCorrections.scope'), lang('CollectionCorrections.' . ($correction['scope'] === 'refund' ? 'payout' : $correction['scope']))];
        }
        if (!empty($receipt['corrected_by'])) {
            $meta[] = [lang('CollectionCorrections.corrected'), '#' . $receipt['corrected_by']['reversal_receipt_id']];
        }
        if (!isset($receipt['allocations'])) $meta[] = [lang('ReceivableStatement.reference'), self::receiptReference($receipt)];
        $meta[] = [lang('Collections.channel'), lang(($receipt['channel'] ?? 'cash') === 'bank' ? 'SalesCheckout.bank_transfer' : 'Sales.cash')];
        if (($receipt['channel'] ?? 'cash') === 'bank') $meta[] = [lang('Collections.reference'), (string) ($receipt['reference_code'] ?? '')];
        $meta[] = [lang('Collections.collector'), '#' . $receipt['employee_id']];
        $sections = [self::pairs($meta), ['type'=>'summary', 'compactOnThermal'=>true, 'emphasizeLast'=>true, 'values'=>[
            [lang('CustomerCollectionWorkspace.before'), $money(bcadd($receipt['balance_after'], $receipt['amount'], 2))],
            [lang($reversed ? 'CollectionCorrections.' . (($correction['mode'] ?? '') === 'refund' ? 'refund_amount' : 'reversed_amount') : 'Collections.amount'), $money($receipt['amount'])],
            [lang('CustomerCollectionWorkspace.after'), $money($receipt['balance_after'])],
        ]]];
        if (isset($receipt['allocations'])) {
            $rows = array_map(static fn ($part) => [self::receiptReference($part), $money($part['amount']), $money($part['balance_after'])], $receipt['allocations']);
            $sections[] = ['type'=>'table','title'=>lang('AccountPayment.distribution'),
                'columns'=>[lang('ReceivableStatement.reference'),lang('Collections.amount'),lang('Receivables.remaining')],
                'weights'=>[3,2,2],'numeric'=>[1,2],'rows'=>$rows,'stackedFirst'=>true];
        }
        return PrintDocument::document($settings, lang($reversed ? 'CollectionCorrections.' . (($correction['mode'] ?? '') === 'refund' ? 'returned' : 'reversal')
            : ($correction ? 'CollectionCorrections.replacement' : 'Collections.receipt')), $sections, [
            'subtitle'=>'#' . $receipt['receipt_id'], 'period'=>$receipt['received_at'],
            'currency'=>trim((string) ($settings['currency_code'] ?? '')) ?: (string) ($settings['currency_symbol'] ?? ''), 'paper'=>'a4',
        ]);
    }
}
