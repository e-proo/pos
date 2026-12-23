<?php
// Real label geometry, no application/DB bootstrap.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
function helper($name): void {}
function esc($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function character_limiter($value, $length): string { return mb_substr($value, 0, $length); }
function lang($key): string { return $key === 'Items.unit_price' ? 'سعر البيع' : $key; }
function to_currency($value): string { return $value . ' ريال'; }
require_once dirname(__DIR__, 2) . '/app/Libraries/Barcode_lib.php';
$library = new App\Libraries\Barcode_lib();
$config = [
    'barcode_content'=>'number','barcode_type'=>'EAN13','barcode_width'=>250,'barcode_height'=>50,
    'barcode_font_size'=>10,'barcode_num_in_row'=>2,'barcode_page_width'=>100,'barcode_page_cellspacing'=>20,
    'barcode_first_row'=>'name','barcode_second_row'=>'item_code','barcode_third_row'=>'unit_price',
];
$item = ['item_id'=>1,'item_number'=>'5901234123457','name'=>'حليب مستورد','unit_price'=>'150'];
$data = $library->print_sheet([$item],$config);
$label = $data['labels'][0];
if ($data['errors'] || $label['modules'] !== 95 || $label['rows'] !== ['حليب مستورد','5901234123457','سعر البيع 150 ريال']) {
    throw new RuntimeException('Label data or EAN-13 geometry wrong ' . json_encode($data, JSON_UNESCAPED_UNICODE));
}
$bad = $library->print_sheet([array_replace($item,['item_number'=>''])],$config);
if ($bad['labels'] || count($bad['errors']) !== 1) {
    throw new RuntimeException('Invalid label not rejected');
}
$kit = $library->print_sheet([array_replace($item,['item_id'=>'KIT 1','item_number'=>'KIT 1'])],array_replace($config,['barcode_type'=>'C128']));
if ($kit['errors'] || !$kit['labels'][0]['bars']) {
    throw new RuntimeException('Kit barcode geometry missing');
}
echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
