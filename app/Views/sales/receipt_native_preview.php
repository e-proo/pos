<?php
/** @var array $document Authorized committed receipt model, shared with PDF. */
$paper = $document['paper'] ?? 'thermal-58';
$fontSize = max(8, min(13, (float) ($document['receiptFontSize'] ?? 9)));
$width = match ($paper) { 'thermal-80'=>80, 'a4'=>210, default=>58 };
?>
<div id="receipt_wrapper_58" class="receipt_wrapper_58 thermal-receipt pos-classic-receipt"
     data-receipt-preview
     data-pdf-module="<?= esc(base_url('js/vendor/pdfjs/pdf.min.js'),'attr') ?>"
     data-pdf-worker="<?= esc(base_url('js/vendor/pdfjs/pdf.worker.min.js'),'attr') ?>"
     data-pdf-ready="false" data-paper="<?= esc($paper,'attr') ?>" dir="<?= $document['rtl'] ? 'rtl' : 'ltr' ?>"
     style="--thermal-paper-width:<?= $width ?>mm;--thermal-font-size:<?= $fontSize ?>pt;">
    <div class="pos-receipt-pdf-preview" data-receipt-pdf-preview hidden aria-hidden="true"></div>
    <div data-receipt-text-preview>
    <header class="thermal-heading">
        <div class="thermal-title"><?= esc($document['title']) ?></div>
        <?php if ($document['storeName'] !== ''): ?><div class="thermal-shop"><?= esc($document['storeName']) ?></div><?php endif ?>
        <?php if ($document['address'] !== ''): ?><div><?= nl2br(esc($document['address'])) ?></div><?php endif ?>
        <?php if ($document['phone'] !== ''): ?><div class="thermal-phone"><bdi><?= esc($document['phone']) ?></bdi></div><?php endif ?>
        <?php if ($document['scopeLabel'] !== ''): ?><div><?= esc($document['scopeLabel']) ?></div><?php endif ?>
        <?php if ($document['currency'] !== ''): ?><small><bdi><?= esc($document['currency']) ?></bdi></small><?php endif ?>
    </header>
    <?php foreach ($document['sections'] as $index=>$section): ?>
        <?php if ($section['type']==='summary'): ?>
            <dl <?= $index===0?'id="receipt_general_info"':'' ?> class="<?= $index===0?'thermal-details':($index===2?'thermal-summary':'thermal-payment') ?>">
                <?php foreach($section['values'] as $i=>[$label,$value]):
                    $emphasis=!empty($section['emphasizeLast']) && $i===count($section['values'])-1; ?>
                    <div class="thermal-line<?= $emphasis?($index===2?' thermal-grand-total':' thermal-balance'):'' ?>">
                        <dt><?= esc($label) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd>
                    </div>
                <?php endforeach ?>
            </dl>
        <?php elseif ($section['type']==='table'): ?>
            <table class="thermal-items" data-columns="<?= count($section['columns']) ?>">
                <colgroup>
                    <col class="thermal-col-item"><col class="thermal-col-qty">
                    <?php for ($i=2;$i<count($section['columns']);$i++): ?><col class="thermal-col-money"><?php endfor ?>
                </colgroup>
                <thead><tr><?php foreach ($section['columns'] as $label): ?><th scope="col"><?= esc($label) ?></th><?php endforeach ?></tr></thead>
                <tbody><?php foreach ($section['rows'] as $row): ?>
                    <tr class="thermal-item"><?php foreach ($row as $i=>$value): ?>
                        <td><bdi class="<?= $i===0?'thermal-product-name':'thermal-number' ?>"><?= esc($value) ?></bdi></td>
                    <?php endforeach ?></tr>
                <?php endforeach ?></tbody>
            </table>
        <?php elseif ($section['type']==='text'): ?>
            <div class="thermal-footnote"><?= nl2br(esc($section['text'])) ?></div>
        <?php elseif ($section['type']==='barcode'): ?>
            <div class="thermal-barcode"><img src="<?= esc($section['image'],'attr') ?>" alt=""><bdi><?= esc($section['text']) ?></bdi></div>
        <?php endif ?>
    <?php endforeach ?>
    </div>
</div>
