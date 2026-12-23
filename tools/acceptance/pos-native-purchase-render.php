<?php
define('FCPATH', dirname(__DIR__, 2) . '/public/');
function totals_decimals(): int { return 2; }
function current_language_code(): string { return 'ar-EG'; }
function lang(string $key, array $args = [], ?string $locale = null): string {
    [$catalog,$field]=explode('.', $key, 2);
    $file=dirname(__DIR__,2)."/app/Language/".($locale ?? 'ar-EG')."/$catalog.php";
    return is_file($file) ? ((require $file)[$field] ?? $key) : $key;
}
foreach (['PrintFontPolicy','PrintDocument','PurchasePrint'] as $class) require dirname(__DIR__,2)."/app/Libraries/$class.php";
use App\Libraries\PurchasePrint;
$settings=['number_locale'=>'en_US','thousands_separator'=>true,'company'=>'بقالة التجربة','currency_code'=>'YER'];
if (PurchasePrint::decimal('999999999999999.12345678',$settings)!=='999,999,999,999,999.12345678') throw new RuntimeException('lost decimal precision');
if (PurchasePrint::decimal('-0.0001',$settings)!=='-0.0001') throw new RuntimeException('lost sign');
$invoice=['invoice_reference'=>'NPRINT-AR','invoice_date'=>'2026-12-23','status'=>'posted','currency_code'=>'SAR',
    'company_name'=>'مورد سالم مثال','yer_per_unit'=>'413.12345678','invoice_total'=>'100.1234','historical_yer_total'=>'41363.3257'];
$lines=[['item_id'=>1,'item_name'=>'حليب مستورد طويل الاسم','location_name'=>'المخزن','base_quantity'=>'2.000','original_unit_price'=>'0.12345678','discount_type'=>'rate','discount_value'=>'0.0000','allocated_charges'=>'0.0000','original_line_total'=>'0.2469','historical_yer_total'=>'101.9982'],
    ['item_id'=>2,'item_name'=>'سكر تجربة','base_quantity'=>'1','original_unit_price'=>'99.8765','discount_type'=>'fixed','discount_value'=>'0.0000','allocated_charges'=>'0.0000','original_line_total'=>'99.8765','historical_yer_total'=>'41261.3275']];
echo json_encode(PurchasePrint::invoice($invoice,$lines,$settings),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
