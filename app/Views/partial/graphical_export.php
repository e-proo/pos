<?php
use App\Libraries\FinancialPrint;
use App\Libraries\PrintDocument;

$graphKind = basename($chart_type);
$isHorizontal = $graphKind === 'hbar';
$axes = [
    $isHorizontal ? ($yaxis_title ?? lang('Reports.name')) : ($xaxis_title ?? lang('Reports.name')),
    $isHorizontal ? ($xaxis_title ?? lang('Reports.total')) : ($yaxis_title ?? lang('Reports.total')),
];
$points = [];
foreach ($labels_1 as $index => $label) {
    $entry = $series_data_1[$index] ?? null;
    $value = is_array($entry) ? ($entry['value'] ?? null) : $entry;
    if (!is_numeric($value) || !is_finite((float)$value)) continue;
    // Plain labels come from the same authorized report model as the chart,
    // not from the DOM, and remain literal data (including spreadsheet cells).
    $points[] = [(string)$label, (string)$value, $show_currency ? to_currency($value) : (string)$value];
}
$summary = [];
foreach ($summary_data_1 as $key => $value) {
    if (is_numeric($value) && is_finite((float)$value)) {
        $summary[] = [lang('Reports.' . $key), (string)$value, to_currency($value), (string)$key];
    }
}
$document = PrintDocument::document($config, $title, [], [
    'subtitle' => $subtitle,
    'currency' => $show_currency ? ($config['currency_code'] ?? '') : '',
]);
$payload = [
    'document' => $document,
    'kind' => $graphKind, 'columns' => $axes, 'points' => $points, 'summary' => $summary,
    'labels' => [
        'empty' => FinancialPrint::label('empty'),
        'limit' => FinancialPrint::label('limit'),
        'summary' => FinancialPrint::label('summary_heading'),
        'details' => FinancialPrint::label('details'),
        'chart' => $title,
        'index' => lang('Common.id'),
        'error' => FinancialPrint::label('invalid'),
    ],
];
?>
<?= view('partial/financial_print_dialog', [
    'printId' => 'graphical-print', 'renderer' => 'graphical-local', 'printMode' => 'local',
    'filename' => 'graphical-report.pdf', 'pdfDataUrl' => current_url(),
], ['saveData'=>false]) ?>
<button type="button" id="graphical-excel" class="btn btn-default btn-sm print_hide">Excel (XLSX)</button>
<span id="graphical-export-status" role="status" aria-live="polite" class="print_hide"></span>
<script type="application/json" id="graphical-export-model"><?= json_encode($payload, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="<?= esc(base_url('js/pos-graphical-export.js'), 'attr') ?>" defer></script>
