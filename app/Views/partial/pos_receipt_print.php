<?php
use App\Libraries\PrintDocument;
use App\Libraries\ReceiptPrint;

$autoDownload = in_array($autoPrint ?? false, [true, 1, '1', 'true'], true);
?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-receipt-print.css'), 'attr') ?>">
<div class="pos-native-receipt print_hide" data-pos-native-receipt
     data-auto="<?= $autoDownload ? '1' : '0' ?>"
     data-preparing="<?= esc(ReceiptPrint::label('preparing'), 'attr') ?>"
     data-ready="<?= esc(ReceiptPrint::label('ready'), 'attr') ?>"
     data-auto-ready="<?= esc(ReceiptPrint::label('auto_ready'), 'attr') ?>"
     data-preview-error="<?= esc(ReceiptPrint::label('preview_error'), 'attr') ?>"
     data-error="<?= esc($errorText ?? ReceiptPrint::label('error'), 'attr') ?>">
    <script type="application/json" data-receipt-model><?= json_encode($nativeReceipt ?? null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <div class="pos-native-receipt-controls">
        <?php if (!empty($nativeReceipt)): ?>
            <a class="btn btn-primary btn-sm" id="show_print_button" data-receipt-open target="_blank" rel="noopener noreferrer" aria-disabled="true">
                <span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?= esc(PrintDocument::label('title')) ?>
            </a>
            <a class="btn btn-default btn-sm" data-receipt-download download="<?= esc($filename, 'attr') ?>" aria-disabled="true"><?= esc(PrintDocument::label('download')) ?></a>
            <?php if (empty($nativeReceipt['receiptStyle']) && empty($fixedPaper)): ?>
            <label class="pos-receipt-paper">
                <span><?= esc(ReceiptPrint::label('paper')) ?></span>
                <select data-receipt-paper class="form-control input-sm">
                    <?php foreach (['thermal-58'=>ReceiptPrint::label('thermal_58'), 'thermal-80'=>ReceiptPrint::label('thermal_80'), 'a4'=>'A4'] as $paper => $label): ?>
                        <option value="<?= esc($paper, 'attr') ?>"<?= $paper === $nativeReceipt['paper'] ? ' selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <?php endif ?>
            <button type="button" class="btn btn-default btn-sm" data-receipt-retry hidden><?= esc(ReceiptPrint::label('retry')) ?></button>
        <?php endif ?>
    </div>
    <p class="pos-native-receipt-status" role="status" aria-live="polite" data-receipt-status><?= esc(empty($nativeReceipt) ? ($errorText ?? ReceiptPrint::label('error')) : ReceiptPrint::label('preparing')) ?></p>
</div>
<script src="<?= esc(base_url('js/pos-receipt-print.js'), 'attr') ?>" defer></script>
