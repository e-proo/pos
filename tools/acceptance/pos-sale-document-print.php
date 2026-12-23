<?php
// Exercise the actual document projection without a database or customer email.
define('FCPATH', dirname(__DIR__, 2) . '/public/');
define('PRINT_YES', 1);
define('FIXED', 1);
function totals_decimals(): int { return 2; }
function current_language_code(): string { return 'ar-EG'; }
function lang(string $key, array $args = [], ?string $locale = null): string {
    [$catalog,$field]=explode('.', $key, 2);
    $file=dirname(__DIR__,2)."/app/Language/".($locale ?? 'ar-EG')."/$catalog.php";
    return is_file($file) ? ((require $file)[$field] ?? $key) : $key;
}
function to_currency(string $value): string { return number_format((float)$value,2) . ' YER'; }
function to_currency_tax(string $value): string { return to_currency($value); }
function to_quantity_decimals(string $value): string { return (string)(float)$value; }
function to_decimals(string $value): string { return (string)(float)$value; }
require dirname(__DIR__,2).'/vendor/autoload.php';
use App\Libraries\SaleDocumentPrint;
$settings=['number_locale'=>'en_US','thousands_separator'=>true,'company'=>'بقالة التجربة','currency_code'=>'YER','pos_print_font'=>'tajawal'];
$data=[
    'sale_id'=>'POS 123','invoice_number'=>'F-123','quote_number'=>'Q-123','work_order_number'=>'W-123','transaction_time'=>'2026-12-23 04:11:33',
    'customer_info'=>"سالم مثال\nالمكلا",'employee'=>'بسام','print_price_info'=>false,'include_hsn'=>true,
    'cart'=>[
        ['print_option'=>PRINT_YES,'item_number'=>'001','hsn_code'=>'555','name'=>'حليب مستورد','quantity'=>'2','price'=>'175','discount'=>'0','discounted_total'=>'350'],
        ['print_option'=>0,'item_number'=>'002','name'=>'مكون مخفي','quantity'=>'2','price'=>'100','discount'=>'0','discounted_total'=>'200'],
    ],
    'subtotal'=>'350','taxes'=>[['tax_rate'=>'10','tax_group'=>'ضريبة','sale_tax_amount'=>'35']], 'total'=>'385','comments'=>'',
];
$financial=['methods'=>['نقدا'=>'100'],'paid'=>'100','due'=>'285','total'=>'385','adjustment'=>'0','change'=>'0','documented'=>true];
function check(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);fwrite(STDERR,"PASS $message\n");}
$docs=[];
foreach (['invoice','tax_invoice','quote','work_order','custom_tax_invoice'] as $type) {
    $doc=SaleDocumentPrint::document($data,$settings,$type,$financial);
    $table=$doc['sections'][1];
    check($doc['paper']==='a4' && $doc['rtl']===true && $doc['printFont']==='tajawal',"$type A4/RTL/font");
    check(count($table['rows'])===1 && $table['rows'][0][2]==='حليب مستورد',"$type authorized printed lines");
    if ($type==='work_order') {
        check(count($table['columns'])===4 && count($doc['sections'])===2 && $doc['currency']==='', 'unpriced work order excludes all monetary data');
    } elseif($type==='quote') {
        check(count($doc['sections'])===3 && $doc['subtitle']==='Q-123','quote estimates have no payment settlement');
    } else {
        check($doc['sections'][3]['values'][2][1] === '285.00 YER' && $doc['subtitle']==='F-123','invoice preserves historical due');
    }
    $docs[$type]=$doc;
}
$data['print_price_info']=true;
$work=SaleDocumentPrint::document($data,$settings,'work_order');
check(count($work['sections'])===3,'priced work order has estimate but no settlement');
if (isset($argv[1])) echo json_encode($docs[$argv[1]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
