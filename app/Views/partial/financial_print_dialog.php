<?php
use App\Libraries\FinancialPrint;
use App\Libraries\PrintDocument;
use App\Libraries\ReceiptPrint;
$labels = [
    'title'=>PrintDocument::label('title'),'select'=>FinancialPrint::label('scope'),'error'=>FinancialPrint::label('invalid'),
    'preparing'=>ReceiptPrint::label('preparing'),'ready'=>ReceiptPrint::label('ready'),'generate'=>PrintDocument::label('generate'),
    'cancel'=>PrintDocument::label('cancel'),'view'=>PrintDocument::label('view'),'download'=>PrintDocument::label('download'),
];
$printId = $printId ?? 'financial-print';
?>
<button type="button" class="btn btn-primary pw-btn btn-sm print_hide" id="<?= esc($printId . '-launch','attr') ?>">
    <span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?= esc($labels['title']) ?>
</button>
<div hidden data-financial-print-source data-dialog="<?= esc($printId . '-dialog','attr') ?>"
     data-mode="<?= esc($printMode ?? 'static','attr') ?>" data-url="<?= esc($pdfDataUrl,'attr') ?>"
     data-tab="<?= esc($activeSection ?? '','attr') ?>" data-columns="<?= esc(json_encode($allowedColumns ?? []),'attr') ?>"></div>
<?= view('partial/pos_print_dialog', [
    'printId'=>$printId,'launchId'=>$printId.'-launch','pdfDataUrl'=>$pdfDataUrl,'renderer'=>$renderer ?? 'generic',
    'allowExcel'=>($renderer ?? 'generic') !== 'graphical-local','choices'=>$choices ?? [],'selectedScope'=>$selectedScope ?? '', 'labels'=>$labels,'filename'=>$filename ?? 'report.pdf',
], ['saveData'=>false]) ?>
<script src="<?= esc(base_url('js/pos-financial-print.js'),'attr') ?>" defer></script>
