<?php
// Standalone projection regression, no framework, database or real data.
define('FCPATH', dirname(__DIR__, 2) . '/public/');
function totals_decimals(): int { return 2; }
function current_language_code(): string { return 'ar-EG'; }
function lang(string $tag, array $args = [], ?string $locale = null): string {
    static $cache = [];
    [$domain, $key] = explode('.', $tag, 2);
    $locale ??= 'ar-EG';
    $file = dirname(__DIR__, 2) . "/app/Language/$locale/$domain.php";
    $cache[$file] ??= is_file($file) ? require $file : [];
    return $cache[$file][$key] ?? $tag;
}
foreach (['CustomerStatementFlat', 'CustomerStatementExport', 'CustomerStatementPrint', 'PrintDocument', 'PrintFontPolicy', 'SaleTenderPolicy'] as $class) {
    require dirname(__DIR__, 2) . "/app/Libraries/$class.php";
}
use App\Libraries\CustomerStatementFlat as Flat;
use App\Libraries\CustomerStatementPrint as PDF;
function check(bool $ok, string $description): void {
    if (!$ok) throw new RuntimeException($description);
    fwrite(STDERR, "PASS $description\n");
}
function line(string $name, string $subtotal, string $tax = '0', string $added = '0', string $quantity = '1'): array {
    return ['product'=>$name, 'quantity'=>$quantity, 'price'=>$subtotal, 'discount'=>'0%', 'subtotal'=>$subtotal, 'tax'=>$tax, 'added_tax'=>$added];
}
function sale(int $id, string $total, string $paid, string $due, array $lines, string $class = 'mixed'): array {
    return ['kind'=>'sales', 'id'=>$id, 'reference'=>'TEST-'.$id, 'occurred_at'=>'2026-12-19 12:00:00',
        'invoice_total'=>$total, 'paid_at_sale'=>$paid, 'original_due'=>$due, 'payment_class'=>$class,
        'tenders'=>[lang('Sales.cash')], 'lines'=>$lines];
}
$period = ['opening'=>'1000.00','closing'=>'1650.00','totals'=>['invoice'=>'750.00','opening_entry'=>'0.00','collection'=>'100.00','return'=>'0.00'],'entries'=>[]];
$docs = [sale(1,'1000','250','750',[line('حليب سالم','600'),line('سكر','400')])];
$receipts=[['id'=>30,'occurred_at'=>'2026-12-20 09:15:00','channel'=>'bank','amount'=>'100.00']];
$flat = Flat::matrix($docs,$receipts,$period,Flat::columns());
check(array_column($flat['rows'],'paid')===['150.00','100.00'], 'two lines allocate 250 in proportion 150/100');
check(array_column($flat['rows'],'due')===['450.00','300.00'], 'original due stays 750 despite later collection');
check(count($flat['collections'])===1 && $flat['collections'][0][3]==='100.00', 'actual later collection separate');
check(end($flat['summary'])[1]==='1650.00', 'authoritative closing balance');
check(Flat::allocate('0.02',['1','1','1'],2)===['0.01','0.00','0.01'], 'minor unit allocation exact');
check(Flat::allocate('-0.02',['1','1','1'],2)===['-0.01','0.00','-0.01'], 'signed minor units exact');
$taxed=sale(2,'110.00','60.00','50.00',[line('شامل','50','5','0'),line('مضاف','50','10','10')]);
$x=Flat::matrix([$taxed],[],$period,Flat::columns('product,tax,total,paid,due'));
check(array_column($x['rows'],'tax')===['5','10'] && array_column($x['rows'],'total')===['50.00','60.00'], 'inclusive tax not added twice and external tax included');
foreach ($x['rows'] as $row) check(bcadd($row['paid'],$row['due'],2)===$row['total'],'row paid plus due equals net total');
$return=['kind'=>'returns','id'=>3,'reference'=>'RET-1','occurred_at'=>'2026-12-21 09:00:00','return_total'=>'100','cash_refunded'=>'0','debt_credit'=>'100','lines'=>[line('مرتجع حليب','-100','0','0','-1')]];
$x=Flat::matrix([$return],[],$period,Flat::columns());
check($x['rows'][0]['total']==='-100.00' && $x['rows'][0]['due']==='-100.00' && $x['rows'][0]['paid']==='0.00','debt return signed; not cash refund');
$return['return_total']=$return['cash_refunded']=$return['debt_credit']=null;
$x=Flat::matrix([$return],[],$period,Flat::columns());
check($x['rows'][0]['total']==='-100.00' && $x['rows'][0]['paid']===null && $x['rows'][0]['due']===null,'unverified legacy settlement not invented');
$x=Flat::matrix($docs,$receipts,$period,Flat::columns('product,total,invoice,invalid'),'سكر','total','desc');
check(count($x['rows'])===1 && count($x['collections'])===1 && end($x['summary'])[1]==='1650.00','search only affects item rows');
check(array_keys(Flat::columns('product,total,invoice,invalid',true))===['product','total'],'print excludes invoice and unsupported fields');
$cash=sale(4,'100','100','0',[line('عصير','100')],'paid');
$x=Flat::matrix([$cash],[],$period,Flat::columns());
check($x['rows'][0]['payment']==='نقدي','original cash tender label');
$cash['tenders']=[lang('Sales.bank_transfer')];
$x=Flat::matrix([$cash],[],$period,Flat::columns());
check($x['rows'][0]['payment']==='محافظ وبنوك','bank tender not mislabeled cash');

// Render a compact, representative 13-item report and 1 collection.
$docs=[];
for ($i=1;$i<=13;$i++) $docs[]=sale($i,'1000','250','750',[line('صنف تجربة '.$i,'1000')]);
$period['totals']['invoice']='9750.00';
$period['closing']='10650.00';
$settings=['number_locale'=>'en_US','thousands_separator'=>true,'currency_symbol'=>'YER','company_logo'=>'','pos_print_font'=>'tajawal'];
$base=['period'=>$period,'purchases'=>$docs,'search'=>'','storeName'=>'بقالة التجربة','customerName'=>'سالم مثال','all'=>false,'from'=>'2026-12-19','to'=>'2026-12-22','currencyCode'=>'YER'];
$base['flat']=Flat::matrix($docs,$receipts,$period,Flat::columns());
$payload=PDF::payload($base,$settings,'details');
check(count($payload['details']['rows'])===13 && !in_array('invoice',$payload['details']['fields'],true),'13 rows in one flat table with no invoice field');
if (isset($argv[1])) file_put_contents($argv[1],json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$base['flat']=Flat::matrix($docs,$receipts,$period,Flat::columns(implode(',',Flat::FIELDS)));
$payload=PDF::payload($base,$settings,'details');
check($payload['orientation']==='landscape' && in_array('tax',$payload['details']['fields'],true),'all columns print in landscape');
if (isset($argv[2])) file_put_contents($argv[2],json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
