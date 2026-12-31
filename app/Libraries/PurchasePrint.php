<?php

namespace App\Libraries;

use NumberFormatter;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Throwable;

/** Native read-only supplier and receiving documents. Currency snapshots remain exact. */
final class PurchasePrint
{
    public static function label(string $key): string
    {
        $tag = 'PurchasePrint.' . $key;
        $text = lang($tag);
        return $text === $tag ? lang($tag, [], 'en') : $text;
    }

    private static function plain(mixed $value): string
    {
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Format the stored DECIMAL string without a floating point conversion or rounding. */
    public static function decimal(mixed $value, array $settings): string
    {
        if ($value === null || $value === '') return '—';
        $text = is_float($value) ? number_format($value, 8, '.', '') : (string) $value;
        if (!preg_match('/\A(-?)(\d+)(?:\.(\d+))?\z/D', $text, $parts)) return '—';
        $formatter = new NumberFormatter($settings['number_locale'] ?? 'en_US', NumberFormatter::DECIMAL);
        $integer = ltrim($parts[2], '0') ?: '0';
        $fraction = rtrim($parts[3] ?? '', '0');
        if (!empty($settings['thousands_separator'])) {
            $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', $formatter->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL), $integer);
        }
        return ($integer === '0' && $fraction === '' ? '' : $parts[1]) . $integer .
            ($fraction === '' ? '' : $formatter->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL) . $fraction);
    }

    private static function pairs(array $values, bool $emphasize = false): array
    {
        return ['type'=>'summary','compact'=>true,'values'=>$values,'emphasizeLast'=>$emphasize];
    }

    private static function money(mixed $value, string $currency, array $settings): string
    {
        return self::decimal($value, $settings) . ' ' . $currency;
    }

    private static function currencyTable(array $invoice, array $lines, array $settings, bool $reversal = false): array
    {
        $currency = $invoice['currency_code'];
        $num      = static fn ($value) => self::decimal($value, $settings);
        $rows     = [];

        foreach ($lines as $line) {
            $name = self::plain($line['item_name'] ?? ('#' . $line['item_id']));
            if (!empty($line['location_name'])) {
                $name .= "\n" . self::plain($line['location_name']);
            }
            if (!empty($line['quick_receipt_id'])) {
                $name .= ' · ' . self::label('quick_reference') . ' #' . $line['quick_receipt_id'];
            }
            if ($line['quantity_purchased'] ?? null) {
                $factor = $line['receiving_quantity'] ?? '1';
                if (bccomp((string) $factor, '0', 3) === 0) {
                    $factor = '1';
                }
                $name .= "\n" . self::label('packs') . ': ' . $num($line['quantity_purchased']) . ' ' . self::plain($line['unit_label'] ?? '') . ' × ' . $num($factor);
                if (isset($line['original_measure_price'])) {
                    $name .= "\n" . lang('ItemUnits.price_per') . ' ' . self::plain($line['unit_label'] ?? '') . ': ' . self::money($line['original_measure_price'], $currency, $settings);
                }
            }
            if (bccomp($line['discount_value'], '0', 4) !== 0) {
                $name .= "\n" . lang('Sales.discount') . ': ' . $num($line['discount_value']) .
                    ($line['discount_type'] === 'rate' ? '%' : ' ' . $currency);
            }
            if (bccomp($line['allocated_charges'], '0', 4) !== 0) {
                $name .= "\n" . self::label('charges') . ': ' . self::money($line['allocated_charges'], $currency, $settings);
            }
            if (!empty($line['allocation_reversed_at'])) {
                $name .= "\n" . self::label('allocation_void') . ': ' . self::plain($line['allocation_credit_reference'] ?? '');
            }
            $yer = $reversal ? bcsub('0', $line['historical_yer_total'], 4) : $line['historical_yer_total'];
            $name .= "\n" . self::label('line_yer') . ': ' . self::money($yer, 'YER', $settings);
            $qty = $reversal ? bcsub('0', $line['base_quantity'], 3) : $line['base_quantity'];
            $total = $reversal ? bcsub('0', $line['original_line_total'], 4) : $line['original_line_total'];
            $rows[] = [$name,$num($qty),$num($line['original_unit_price']),$num($total)];
        }
        return ['type'=>'table','columns'=>[lang('Items.item'),self::label('base_units'),self::label('unit_price') . ' (' . $currency . ')',lang('Sales.total') . ' (' . $currency . ')'],
            'thermalColumns'=>[lang('Items.item'),self::label('short_base'),lang('Common.price') . "\n" . $currency,lang('Sales.total') . "\n" . $currency],
            'weights'=>[4,1.15,1.7,1.8],'numeric'=>[1,2,3],'stackedFirst'=>true,'rows'=>$rows,'empty'=>self::label('no_lines')];
    }

    private static function barcode(string $reference): ?array
    {
        try {
            $generator = new BarcodeGeneratorPNG();
            return ['type'=>'barcode','image'=>'data:image/png;base64,' . base64_encode($generator->getBarcode($reference, $generator::TYPE_CODE_128, 2, 45)), 'text'=>$reference];
        } catch (Throwable) {
            return null;
        }
    }

    public static function invoice(array $invoice, array $lines, array $settings, array $receiving = [], bool $reversal = false): array
    {
        $currency = $invoice['currency_code'];
        $meta = [
            [lang('Suppliers.supplier'), self::plain($invoice['company_name'] ?? $receiving['supplier'] ?? '')],
            [lang('PurchaseFx.invoice_date'), $invoice['invoice_date']],
            [lang('PurchaseFx.invoice_state'), lang('PurchaseFx.invoice_' . $invoice['status'])],
        ];
        if (!empty($receiving['receiving_id'])) $meta[] = [lang('Receivings.receipt_number'), $receiving['receiving_id']];
        elseif (!empty($invoice['receiving_id'])) $meta[] = [lang('Receivings.receipt_number'), 'RECV ' . $invoice['receiving_id']];
        if ($reversal) $meta[] = [self::label('original_receiving'), 'RECV ' . $receiving['reverses_receiving_id']];
        if (!empty($receiving['employee'])) $meta[] = [lang('Employees.employee'), self::plain($receiving['employee'])];
        if (!empty($receiving['effective_date'])) $meta[] = [lang('InventoryControl.effective'), $receiving['effective_date']];
        if (!empty($receiving['control_reason'])) $meta[] = [self::label('reason'), self::plain($receiving['control_reason'])];
        if (!empty($invoice['voided_at'])) {
            $meta[] = [self::label('void_date'), $invoice['voided_at']];
            $meta[] = [self::label('reason'), self::plain($invoice['void_reason'] ?? '')];
            if (!empty($invoice['void_credit_reference'])) $meta[] = [self::label('credit_reference'), self::plain($invoice['void_credit_reference'])];
        }
        $meta[] = [lang('PurchaseFx.preview_rate'), self::decimal($invoice['yer_per_unit'], $settings) . ' YER / ' . $currency];
        $summary = [];
        if ($invoice['status'] === 'draft') {
            $allocated = '0';
            foreach ($lines as $line) {
                if (empty($line['allocation_reversed_at'])) $allocated = bcadd($allocated, $line['original_line_total'], 4);
            }
            $summary[] = [self::label('allocated'), self::money($allocated, $currency, $settings)];
            $summary[] = [self::label('unallocated'), self::money(bcsub($invoice['invoice_total'], $allocated, 4), $currency, $settings)];
        }
        $summary[] = [lang('PurchaseFx.invoice_total'), self::money($invoice['invoice_total'], $currency, $settings)];
        $summary[] = [lang('PurchaseFx.invoice_yer'), self::money($invoice['historical_yer_total'], 'YER', $settings)];
        if ($reversal) {
            $summary[] = [self::label('reversed_value'), self::money(bcsub('0', $invoice['historical_yer_total'], 4), 'YER', $settings)];
        }
        $sections = [self::pairs($meta), self::currencyTable($invoice, $lines, $settings, $reversal),
            ['type' => 'summary', 'compactOnThermal' => true, 'values' => $summary, 'emphasizeLast' => true],
            ['type' => 'text', 'text' => self::label($reversal ? 'reversal_note' : ($invoice['status'] === 'draft' ? 'draft_note' : ($invoice['status'] === 'void' ? 'void_note' : 'invoice_note')))]];
        if (!empty($receiving['receiving_id']) && ($barcode = self::barcode($receiving['receiving_id'])) !== null) {
            $sections[] = $barcode;
        }

        return PrintDocument::document($settings, self::label($reversal ? 'stock_reversal' : 'invoice'), $sections, [
            'subtitle'   => self::plain($invoice['invoice_reference']),
            'scopeLabel' => lang('PurchaseFx.invoice_' . $invoice['status']),
            'period'     => $receiving['transaction_time'] ?? $invoice['invoice_date'],
            'currency'   => $currency, 'paper' => 'a4',
        ]);
    }

    /**
     * Legacy receipt without a currency invoice is stock evidence, not a payable or payment voucher.
     */
    public static function receiving(array $data, array $settings): array
    {
        $reversal = !empty($data['reverses_receiving_id']);
        if (!empty($data['purchaseInvoice'])) {
            $invoice = $data['purchaseInvoice'];

            return self::invoice($invoice, $data['purchaseInvoicePrintLines'] ?? $data['purchaseInvoiceLines'], $settings, $data, $reversal);
        }
        $currency = trim((string) ($settings['currency_code'] ?? '')) ?: 'YER';
        $meta     = [];
        if (!empty($data['supplier'])) {
            $meta[] = [lang('Suppliers.supplier'), self::plain($data['supplier'])];
        }
        if (!empty($data['reference'])) {
            $meta[] = [lang('Receivings.reference'), self::plain($data['reference'])];
        }
        $meta[] = [lang('Employees.employee'), self::plain($data['employee'] ?? '')];
        if (!empty($data['effective_date'])) {
            $meta[] = [lang('InventoryControl.effective'), $data['effective_date']];
        }
        if (!empty($data['control_reason'])) {
            $meta[] = [self::label('reason'), self::plain($data['control_reason'])];
        }
        if ($reversal) {
            $meta[] = [self::label('original_receiving'), 'RECV ' . $data['reverses_receiving_id']];
        }
        $rows     = [];
        $negative = $positive = false;

        foreach (array_reverse($data['cart'], true) as $item) {
            $name = self::plain(($item['name'] ?? '') . ' ' . ($item['attribute_values'] ?? ''));
            if (!empty($item['stock_name'])) {
                $name .= "\n" . self::plain($item['stock_name']);
            }
            if (!empty($item['serialnumber'])) {
                $name .= "\n" . self::plain($item['serialnumber']);
            }
            $quantity = (string) $item['quantity'];
            $negative = $negative || bccomp($quantity, '0', 3) < 0;
            $positive = $positive || bccomp($quantity, '0', 3) > 0;
            $factor   = (string) ($item['receiving_quantity'] ?? '1');
            if (bccomp($factor, '0', 3) === 0) {
                $factor = '1';
            }
            $name .= "\n" . self::label('packs') . ': ' . self::decimal($quantity, $settings) . ' × ' . self::decimal($factor, $settings);
            if (isset($item['pack_price'])) {
                $name .= "\n" . lang('ItemUnits.price_per') . ' ' . self::plain($item['unit_snapshot']['label'] ?? '') . ': ' . self::money($item['pack_price'], $currency, $settings);
            }
            if (bccomp((string) ($item['discount'] ?? '0'), '0', 4) !== 0) {
                $name .= "\n" . lang('Sales.discount') . ': ' .
                    self::decimal($item['discount'], $settings) . ((int) $item['discount_type'] === PERCENT ? '%' : ' ' . $currency);
            }
            $rows[] = [$name, self::decimal(bcmul($quantity, $factor, 3), $settings), self::decimal($item['price'], $settings), self::decimal($item['total'], $settings)];
        }
        $transfer = ($negative && $positive) || ($data['mode'] ?? '') === 'requisition';
        $title    = $reversal ? self::label('stock_reversal') : ($transfer ? lang('Receivings.requisition') : ($negative ? lang('Receivings.return') : lang('Receivings.receipt')));
        $sections = [self::pairs($meta), ['type' => 'table', 'columns' => [lang('Items.item'), self::label('base_units'), self::label('unit_price'), lang('Sales.total')],
            'thermalColumns'                     => [lang('Items.item'), self::label('short_base'), lang('Common.price'), lang('Sales.total')], 'weights' => [4, 1, 1.6, 1.8], 'numeric' => [1, 2, 3], 'stackedFirst' => true, 'rows' => $rows, 'empty' => self::label('no_lines')]];
        $summary = [[lang('Sales.total'), self::money($data['total'], $currency, $settings)]];
        if (!$transfer && !empty($data['payment_type'])) {
            $summary[] = [self::label('recorded_method'), self::plain($data['payment_type'])];
        }
        if (!$transfer && isset($data['amount_tendered'])) {
            $summary[] = [lang('Sales.amount_tendered'), self::money($data['amount_tendered'], $currency, $settings)];
            $summary[] = [lang('Sales.change_due'), self::plain($data['amount_change'] ?? '')];
        }
        $sections[] = self::pairs($summary, true);
        $sections[] = ['type' => 'text', 'text' => self::label('legacy_note')];
        if (($barcode = self::barcode($data['receiving_id'])) !== null) {
            $sections[] = $barcode;
        }

        return PrintDocument::document($settings, $title, $sections, ['subtitle' => $data['receiving_id'], 'period' => $data['transaction_time'], 'currency' => $currency, 'paper' => 'a4']);
    }

    public static function quick(array $receipt, array $lines, string $supplier, string $item, string $location, array $settings): array
    {
        $state = self::label('quick_' . $receipt['state']);
        $meta  = [
            [self::label('quick_state'), $state],
            [lang('Suppliers.supplier'), self::plain($supplier)],
            [lang('Items.item'), self::plain($item)],
            [self::label('location'), self::plain($location)],
            [self::label('packs'), self::decimal($receipt['units_received'], $settings) . ' × ' . self::decimal($receipt['pack_factor'], $settings)],
            [self::label('base_units'), self::decimal($receipt['base_quantity'], $settings) . ' ' . self::plain($receipt['base_unit'])],
            [self::label('provisional_cost'), $receipt['provisional_unit_cost'] === null ? self::label('unknown') : self::money($receipt['provisional_unit_cost'], 'YER', $settings)],
            [self::label('recorded_at'), $receipt['recorded_at']],
        ];
        if (!empty($receipt['authorised_at'])) {
            $meta[] = [self::label('posted_at'), $receipt['authorised_at']];
        }
        if (!empty($receipt['historical_reason'])) {
            $meta[] = [self::label('reason'), self::plain($receipt['historical_reason'])];
        }
        if (!empty($receipt['reversed_at'])) {
            $meta[] = [self::label('void_date'), $receipt['reversed_at']];
            $meta[] = [self::label('reason'), self::plain($receipt['reversal_reason'])];
        }
        $sections = [self::pairs($meta)];
        if ($lines !== []) {
            $rows = [];

            foreach ($lines as $line) {
                $currency = $line['currency_code'] ?? 'YER';
                $name     = self::plain($line['invoice_reference']) . ' · ' . $line['effective_at'];
                if (!empty($line['reversed_at'])) {
                    $name .= "\n" . self::label('allocation_void') . ': ' . self::plain($line['credit_reference'] ?? '');
                } elseif ($line['currency_code'] !== null) {
                    $name .= "\n" . lang('PurchaseFx.invoice_' . $line['invoice_status']);
                }
                if ($line['currency_code'] !== null) {
                    $name .= "\n" . self::label('line_yer') . ': ' . self::money($line['historical_yer_total'], 'YER', $settings);
                    $total = $line['original_line_total'];
                } else {
                    $total = bcmul($line['base_quantity'], $line['net_unit_price'], 4);
                }
                $rows[] = [$name, self::decimal($line['base_quantity'], $settings),
                    self::money($line['original_unit_price'] ?? $line['net_unit_price'], $currency, $settings),
                    self::money($total, $currency, $settings)];
            }
            $sections[] = ['type' => 'table', 'title' => self::label('allocations'), 'columns' => [lang('SupplierPayables.invoice_ref'), self::label('base_units'), self::label('unit_price'), lang('Sales.total')], 'thermalColumns' => [lang('Items.item'), self::label('short_base'), lang('Common.price'), lang('Sales.total')], 'weights' => [4, 1, 1.6, 1.8], 'numeric' => [1, 2, 3], 'stackedFirst' => true, 'rows' => $rows];
        }
        $sections[] = ['type' => 'text', 'text' => self::label('quick_' . $receipt['state'] . '_note')];

        return PrintDocument::document($settings, self::label('quick_receipt'), $sections, [
            'subtitle'   => '#' . $receipt['quick_receipt_id'] . ' · ' . self::plain($receipt['receiving_reference']),
            'scopeLabel' => $state, 'period' => $receipt['effective_at'], 'paper' => 'a4',
        ]);
    }

    public static function voucher(array $invoice, array $payment, array $history, array $settings): array
    {
        $reverse = $payment['reversal_of_id'] !== null;
        $money = static fn ($value,$currency) => self::money($reverse ? bcsub('0',$value,4) : $value,$currency,$settings);
        $meta = [
            [lang('SupplierPayables.supplier'),self::plain($invoice['company_name'])],
            [lang('SupplierPayables.invoice_ref'),self::plain($invoice['invoice_reference'])],
            [lang('SupplierPayables.invoice_date'),$invoice['invoice_date']],
            [lang('PurchaseFx.preview_rate'),self::decimal($invoice['yer_per_unit'],$settings) . ' YER / ' . $invoice['currency_code']],
            [lang('SupplierPayables.method'),lang('SupplierPayables.' . $payment['payment_method'])],
            [lang('SupplierPayables.reference'),self::plain($payment['reference'])],
            [lang('Employees.employee'),'#' . $payment['employee_id']],
        ];
        if (!empty($payment['cash_up_id'])) $meta[] = [lang('SupplierPayables.drawer'),'#' . $payment['cash_up_id']];
        $scope = '';
        if ($reverse) {
            $meta[] = [lang('SupplierPayables.original_voucher'),'#' . $payment['reversal_of_id']];
            $meta[] = [lang('SupplierPayables.reason'),self::plain($payment['reason'])];
            $scope = self::label('reversal_voucher_note');
        } else {
            foreach ($history as $row) {
                if ((int) ($row['reversal_of_id'] ?? 0) === (int) $payment['payment_id']) {
                    $scope = lang('SupplierPayables.already_reversed') . ' #' . $row['payment_id'];
                    break;
                }
            }
        }
        $difference = bcsub($payment['actual_yer_amount'],$payment['historical_yer_amount'],4);
        $summary = [
            [lang('SupplierPayables.invoice_amount'),$money($payment['invoice_amount'],$invoice['currency_code'])],
            [lang('SupplierPayables.payment_amount'),$money($payment['payment_amount'],$payment['payment_currency'])],
            [lang('PurchaseSupplierReports.historical_yer'),$money($payment['historical_yer_amount'],'YER')],
            [lang('SupplierPayables.actual_yer_voucher'),$money($payment['actual_yer_amount'],'YER')],
            [lang('PurchaseSupplierReports.realized'),$money($difference,'YER')],
        ];
        return PrintDocument::document($settings,lang('SupplierPayables.' . ($reverse ? 'reversal' : 'voucher')), [
            self::pairs($meta),['type'=>'summary','compactOnThermal'=>true,'emphasizeLast'=>true,'values'=>$summary],
            ['type'=>'text','text'=>self::label('voucher_note')],
        ], ['subtitle'=>'#' . $payment['payment_id'],'scopeLabel'=>$scope,'period'=>$payment['payment_date'],'currency'=>$invoice['currency_code'],'paper'=>'a4']);
    }
}
