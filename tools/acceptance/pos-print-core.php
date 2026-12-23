<?php

// Exercise the real presentation contract without accessing a shop database.
define('FCPATH', dirname(__DIR__, 2) . '/public/');
function totals_decimals(): int { return 2; }
function current_language_code(): string { return $GLOBALS['locale'] ?? 'ar-EG'; }
function lang(string $key, array $args = [], ?string $locale = null): string
{
    [$catalog, $field] = explode('.', $key, 2);
    $locale ??= current_language_code();
    $file = dirname(__DIR__, 2) . "/app/Language/$locale/$catalog.php";
    return is_file($file) ? ((require $file)[$field] ?? $key) : $key;
}
foreach (['PrintFontPolicy', 'PrintDocument'] as $class) {
    require dirname(__DIR__, 2) . "/app/Libraries/$class.php";
}
use App\Libraries\PrintDocument;

$settings = [
    'company' => 'بقالة التجربة', 'address' => 'المكلا - حي السلام', 'phone' => '77777777',
    'company_logo' => '../../.env', 'number_locale' => 'en_US',
    'thousands_separator' => true, 'currency_symbol' => 'YER', 'pos_print_font' => 'wrong',
];
$format = PrintDocument::formatter($settings);
$doc = PrintDocument::document($settings, 'سند تجريبي', [
    ['type' => 'table', 'title' => 'الأصناف', 'columns' => ['الصنف', 'الكمية', 'الإجمالي'],
        'weights' => [3, 1, 2], 'numeric' => [1, 2],
        'rows' => [['حليب مستورد طويل الاسم', '2', $format('1234.50')], ['سالم مثال', '1', $format('-10.00')]]],
    ['type' => 'summary', 'title' => 'الملخص', 'values' => [['الإجمالي', $format('1224.50')]], 'emphasizeLast' => true],
    ['type' => 'text', 'text' => 'المدفوع بالكامل'],
], ['currency' => 'YER', 'subtitle' => 'سالم مثال', 'period' => '2026-12-23 01:02:03']);
function check(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
    fwrite(STDERR, "PASS $message\n");
}
check($doc['version'] === 1 && $doc['rtl'] === true, 'version and Arabic direction');
check($doc['printFont'] === 'tajawal', 'invalid font falls back to Tajawal');
check($doc['logo'] === 'data:image/png;base64,' . base64_encode(file_get_contents(FCPATH . 'images/logo.png')), 'traversal rejected and local logo embedded');
$remote = $settings;
$remote['company_logo'] = 'https://example.invalid/logo.png';
check(PrintDocument::branding($remote, 'Report')['logo'] === $doc['logo'], 'remote logo rejected');
check($format(null) === '—' && $format('0') === '0.00' && $format('-10.00') === '-10.00', 'currency precision, zero, negative and unknown');
check(PrintDocument::document($settings, 'wide', [['type'=>'table','columns'=>array_fill(0,8,'field')]])['orientation'] === 'landscape', 'wide report defaults to landscape');
$GLOBALS['locale'] = 'en';
check(PrintDocument::branding($settings, 'Report')['rtl'] === false, 'English direction');
echo json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
