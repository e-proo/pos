<?php

namespace App\Libraries;

use InvalidArgumentException;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Throwable;

/** A4 sales documents: separate business semantics from thermal receipts. */
final class SaleDocumentPrint
{
    public const TYPES = ['invoice', 'tax_invoice', 'quote', 'work_order'];

    public static function type(string $type): string
    {
        return match ($type) {
            'custom_tax_invoice' => 'tax_invoice',
            'custom_invoice' => 'invoice',
            default => in_array($type, self::TYPES, true) ? $type : throw new InvalidArgumentException('Invalid sales document'),
        };
    }

    private static function plain(mixed $value): string
    {
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function document(array $data, array $settings, string $type, ?array $financial = null): array
    {
        $type = self::type($type);
        $invoice = in_array($type, ['invoice', 'tax_invoice'], true);
        $priced = $type !== 'work_order' || !empty($data['print_price_info']);
        $title = lang('Sales.' . $type);
        $referenceKey = ($invoice ? 'invoice' : $type) . '_number';
        $reference = self::plain($data[$referenceKey] ?? '');
        if ($reference === '') $reference = (string) ($data['sale_id'] ?? '');
        $money = static fn ($value): string => to_currency((string) $value);
        $meta = [[lang('Sales.' . $referenceKey), $reference], [lang('Common.date'), (string) ($data['transaction_time'] ?? $data['transaction_date'] ?? '')]];
        if (!empty($data['customer_info'])) $meta[] = [lang('Customers.customer'), self::plain($data['customer_info'])];
        elseif (!empty($data['customer'])) $meta[] = [lang('Customers.customer'), self::plain($data['customer'])];
        if (!empty($data['employee'])) $meta[] = [lang('Employees.employee'), self::plain($data['employee'])];
        foreach (['account_number','tax_id'] as $key) if (!empty($settings[$key])) $meta[] = [lang('Sales.' . $key), self::plain($settings[$key])];

        $columns = [lang('Sales.item_number')];
        $weights = [1.3];
        if (!empty($data['include_hsn'])) { $columns[] = lang('Sales.hsn'); $weights[] = 1; }
        $columns[] = lang('Sales.item_name'); $weights[] = 3.4;
        $numeric = [count($columns)]; $columns[] = lang('Sales.quantity'); $weights[] = 1;
        if ($priced) {
            $numeric = array_merge($numeric, [count($columns),count($columns)+1,count($columns)+2]);
            array_push($columns,lang('Sales.price'),lang('Sales.discount'),lang('Sales.total'));
            array_push($weights,1.4,1.1,1.5);
        }

        $rows = [];
        foreach ($data['cart'] ?? [] as $item) {
            if ((int) ($item['print_option'] ?? PRINT_YES) !== PRINT_YES) continue;
            $name = trim(self::plain(($item['name'] ?? '') . ' ' . ($item['attribute_values'] ?? '')));
            if ((!empty($item['is_serialized']) || !empty($item['allow_alt_description'])) && !empty($item['description'])) $name .= "\n" . self::plain($item['description']);
            if (!empty($item['is_serialized']) && !empty($item['serialnumber'])) $name .= "\n" . self::plain($item['serialnumber']);
            $row = [self::plain($item['item_number'] ?? '')];
            if (!empty($data['include_hsn'])) $row[] = self::plain($item['hsn_code'] ?? '');
            $row[] = $name;
            $row[] = to_quantity_decimals((string) $item['quantity']);
            if ($priced) {
                $row[] = $money($item['price']);
                $row[] = (int) ($item['discount_type'] ?? 0) === FIXED ? $money($item['discount']) : to_decimals((string) ($item['discount'] ?? '0')) . '%';
                $row[] = $money($item['discounted_total']);
            }
            $rows[] = $row;
        }
        $sections = [
            ['type'=>'summary','compact'=>true,'values'=>$meta],
            ['type'=>'table','columns'=>$columns,'rows'=>$rows,'numeric'=>$numeric,'weights'=>$weights,'empty'=>FinancialPrint::label('empty')],
        ];
        if ($priced) {
            $values = [[lang('Sales.sub_total'),$money($data['subtotal'])]];
            foreach ($data['taxes'] ?? [] as $tax) $values[] = [(float) $tax['tax_rate'] . '% ' . self::plain($tax['tax_group']),to_currency_tax((string) $tax['sale_tax_amount'])];
            if ($invoice && $financial !== null && bccomp($financial['adjustment'],'0',4) !== 0) $values[] = [lang('Sales.cash_adjustment'),$money($financial['adjustment'])];
            $values[] = [lang('Sales.total'),$money($invoice && !empty($financial['documented']) ? $financial['total'] : $data['total'])];
            $sections[] = ['type'=>'summary','compact'=>true,'values'=>$values,'emphasizeLast'=>true];
            // Quotes and work orders are not financial settlements.
            if ($invoice && $financial !== null && $financial['documented']) {
                $paid = [];
                foreach ($financial['methods'] as $method=>$amount) $paid[] = [self::plain($method),$money($amount)];
                $paid[] = [lang('SalesCheckout.paid'),$money($financial['paid'])];
                $paid[] = [lang('SalesCheckout.unpaid'),$money($financial['due'])];
                if (bccomp($financial['change'],'0',4)>0) $paid[] = [lang('SalesCheckout.change'),$money($financial['change'])];
                $sections[] = ['type'=>'summary','compact'=>true,'values'=>$paid,'emphasizeLast'=>true];
            }
        }
        if (!empty($data['comments'])) $sections[] = ['type'=>'text','text'=>lang('Sales.comments') . ': ' . self::plain($data['comments'])];
        $notes = $invoice ? [$settings['payment_message'] ?? '', $settings['invoice_default_comments'] ?? '', ReceiptPrint::returnPolicy($settings['return_policy'] ?? '')] : ($type==='quote'?[$settings['quote_default_comments'] ?? '']:[]);
        foreach ($notes as $note) if (trim((string)$note) !== '') $sections[] = ['type'=>'text','text'=>self::plain($note)];
        if ($invoice) {
            $sections[] = ['type'=>'text','text'=>lang('Sales.authorized_signature') . ': ____________________'];
            if (!empty($data['sale_id'])) {
                try {
                    $generator = new BarcodeGeneratorPNG();
                    $image = $generator->getBarcode((string)$data['sale_id'], $generator::TYPE_CODE_128, 2, 45);
                    $sections[] = ['type'=>'barcode','image'=>'data:image/png;base64,' . base64_encode($image),'text'=>(string)$data['sale_id']];
                } catch (Throwable) {
                    // Printed reference remains usable even if the barcode cannot be generated.
                }
            }
        }
        return PrintDocument::document($settings,$title,$sections,[
            'subtitle'=>$reference,'currency'=>$priced?(string)($settings['currency_code'] ?? $settings['currency_symbol'] ?? ''):'',
            'paper'=>'a4','orientation'=>count($columns)>6?'landscape':'portrait',
        ]) + ['exactPreview'=>true];
    }
}
