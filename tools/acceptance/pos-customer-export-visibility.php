<?php

declare(strict_types=1);

// Standalone rendering check: php tools/acceptance/pos-customer-export-visibility.php
if (!extension_loaded('intl') || !extension_loaded('bcmath')) {
    throw new RuntimeException('intl and bcmath are required');
}

$root = dirname(__DIR__, 2);
require $root . '/app/Libraries/CustomerStatementExport.php';
require $root . '/app/Libraries/TableExportPolicy.php';
require $root . '/app/Libraries/PrintDocument.php';
require $root . '/app/Libraries/CustomerStatementPrint.php';
require $root . '/app/Libraries/CustomerStatementFlat.php';

$flag = null;

function env(string $name, mixed $default = null): mixed
{
    return $name === 'POS_EXTRA_EXPORT_FORMATS' ? ($GLOBALS['flag'] ?? $default) : $default;
}

function esc(mixed $value, string $context = 'html'): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function view(string $name, array $data = []): string
{
    // Render the real chain that owns the export and print actions, including
    // the shared section header. Only unrelated app shell controls are stubbed.
    return in_array($name, [
        'customers/account_workspace_header', 'customers/workspace_nav',
        'partial/pos_section_header', 'partial/pos_workspace_nav', 'partial/pos_breadcrumb',
        'customers/statement_pdf_dialog', 'partial/pos_print_dialog',
    ], true)
        ? render($name, $data) : '';
}
function lang(string $name, array $args = [], string $locale = ''): string { return $name; }
function site_url(string $route): string { return '/' . $route; }
function base_url(string $route): string { return '/' . $route; }
function current_language_code(): string { return 'ar-EG'; }
function totals_decimals(): int { return 2; }
function config(string $name): object
{
    return (object) ['settings' => ['number_locale' => 'en_US', 'currency_symbol' => 'ر.ي']];
}

function render(string $viewName, array $data): string
{
    extract($data, EXTR_SKIP);
    ob_start();
    require $GLOBALS['root'] . '/app/Views/' . $viewName . '.php';
    return ob_get_clean();
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

set_error_handler(static function (int $code, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $code, $file, $line);
});
$hasExcel = class_exists(ZipArchive::class);
$zeroes = array_fill_keys(['invoice', 'opening_entry', 'collection', 'return'], '0.00');

foreach ([null, 'off', 'on'] as $flag) {
    $csv = $flag === 'on';
    $mode = $flag ?? 'unset';

    $statement = render('customers/statement_print', [
        'all' => false, 'from' => '2026-12-01', 'to' => '2026-12-21', 'today' => '2026-12-21',
        'customerId' => 7, 'customerName' => 'عميل تجريبي', 'storeName' => '', 'currencyCode' => 'YER',
        'xlsxEnabled' => $hasExcel, 'itemized' => false,
        'purchases' => [], 'flat' => null, 'layout' => 'invoices',
        'columns' => \App\Libraries\CustomerStatementFlat::columns(''),
        'search' => '', 'sort' => 'date', 'direction' => 'asc',
        'accountTab' => 'summary', 'splitWorkspace' => true, 'purchaseSummary' => null,
        'page' => 1, 'receiptPage' => 1, 'ledgerPage' => 1,
        'period' => ['opening' => '0.00', 'closing' => '0.00', 'totals' => $zeroes, 'entries' => []],
    ]);
    check(str_contains($statement, 'from=2026-12-01&amp;to=2026-12-21&amp;items=0&amp;tab=summary&amp;format=csv') === $csv, "$mode: statement CSV");
    check(str_contains($statement, 'from=2026-12-01&amp;to=2026-12-21&amp;items=0&amp;tab=summary&amp;format=xlsx') === $hasExcel, "$mode: statement Excel");
    check(str_contains($statement, 'id="print-statement"') && str_contains($statement, 'id="statement-pdf-dialog"'), "$mode: real statement print action and dialog");

    $debtors = render('customers/receivables', [
        'today' => '2026-12-21', 'search' => 'demo', 'filter' => 'overdue', 'sort' => 'outstanding',
        'buckets' => [], 'rows' => [], 'count' => 0, 'page' => 1, 'page_size' => 25,
    ]);
    $debtPrefix = 'q=demo&amp;filter=overdue&amp;sort=outstanding&amp;format=';
    check(str_contains($debtors, $debtPrefix . 'csv') === $csv, "$mode: filtered debtors CSV");
    check(str_contains($debtors, $debtPrefix . 'xlsx') === $hasExcel, "$mode: filtered debtors Excel");

    $peopleData = ['table_headers' => '[]', 'config' => ['lines_per_page' => 20]];
    $contacts = render('people/manage', ['controller_name' => 'customers'] + $peopleData);
    check(str_contains($contacts, 'id="customer-contact-export"') === ($csv || $hasExcel), "$mode: contacts export availability");
    check(str_contains($contacts, 'value="csv"') === $csv, "$mode: contacts CSV");
    check(str_contains($contacts, 'value="xlsx"') === $hasExcel, "$mode: contacts Excel");
    check(str_contains($contacts, 'customers/csvImport'), "$mode: CSV import remains available");
    if ($hasExcel && $csv) {
        check(strpos($contacts, '<option value="xlsx">') < strpos($contacts, '<option value="csv">'), "$mode: contacts Excel defaults");
    }
    $suppliers = render('people/manage', ['controller_name' => 'suppliers'] + $peopleData);
    check(!str_contains($suppliers, 'id="customer-contact-export"'), "$mode: non-customer view unchanged");
    echo "PASS $mode; ZipArchive=" . ($hasExcel ? 'on' : 'off') . PHP_EOL;
}
