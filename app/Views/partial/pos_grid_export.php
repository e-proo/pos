<?php
use App\Libraries\FinancialPrint;
use App\Libraries\PrintDocument;
use App\Libraries\ReceiptPrint;
use App\Libraries\TableExportPolicy;

$settings = config('OSPOS')->settings;
$doc = PrintDocument::document($settings, '', [], ['currency'=>(string)($settings['currency_code'] ?? '')]);
$label = static fn(string $key): string => FinancialPrint::label($key);
$gridLabels = [
    'export'=>$label('export_grid'), 'excel'=>'Excel', 'pdf'=>'PDF',
    'all'=>$label('all_matching'), 'page'=>$label('current_page_only'),
    'empty'=>$label('empty'), 'limit'=>$label('limit'), 'invalid'=>$label('invalid'),
    'preparing'=>ReceiptPrint::label('preparing'), 'ready'=>ReceiptPrint::label('ready'),
    'sheet'=>$label('data_sheet'), 'summary'=>$label('summary_heading'), 'metadata'=>$label('report_info'),
    'search'=>$label('search'), 'filters'=>$label('filter'), 'saved'=>$label('export_ready'),
];
?>
<script type="application/json" id="pos-grid-export-config"><?= json_encode([
    'base'=>$doc, 'labels'=>$gridLabels, 'numberLocale'=>$settings['number_locale'] ?? 'en_US',
    'currencySymbol'=>$settings['currency_symbol'] ?? '', 'extra'=>TableExportPolicy::showsExtraFormats(),
], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<template id="pos-grid-export-template">
    <button type="button" id="pos-grid-export-launch" hidden></button>
    <?= view('partial/pos_print_dialog', [
        'printId'=>'pos-grid-export','launchId'=>'pos-grid-export-launch','renderer'=>'grid-export',
        'pdfDataUrl'=>current_url(),'choices'=>[],'filename'=>'table.pdf',
        'labels'=>['title'=>$label('export_grid'),'error'=>$label('invalid'),'preparing'=>ReceiptPrint::label('preparing'),
            'ready'=>ReceiptPrint::label('ready'),'generate'=>PrintDocument::label('generate'),'cancel'=>PrintDocument::label('cancel'),
            'view'=>PrintDocument::label('view'),'download'=>PrintDocument::label('download')],
    ], ['saveData'=>false]) ?>
</template>
<script src="<?= esc(base_url('js/pos-grid-export.js'),'attr') ?>" defer></script>
