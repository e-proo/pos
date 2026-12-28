<?php

use App\Libraries\Barcode_lib;
use App\Libraries\PrintFontPolicy;

$settings = config('OSPOS')->settings;
$locale = current_language_code();
$rtl = preg_match('/^(ar|fa|he|ur|ckb)(-|$)/i', $locale) === 1;
$ar = str_starts_with($locale, 'ar');
$printFont = PrintFontPolicy::selected($settings);
$title = lang('Items.generate_barcodes');
$sheet = (new Barcode_lib())->print_sheet($items, $barcode_config);
$model = ['version' => 1, 'sections' => [], 'title' => $title, 'storeName' => $settings['company'] ?? '', 'rtl' => $rtl, 'paper' => 'a4', 'printFont' => $printFont, 'receiptStyle' => true, 'sheet' => $sheet, 'incompleteSelection' => !empty($incomplete_selection)];
?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $rtl ? 'rtl' : 'ltr' ?>" data-pos-print-font="<?= esc($printFont, 'attr') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title) ?></title>
    <?php foreach (['jspdf-*.umd.js','bidi-*.min.js'] as $pattern):
        $assets=glob(FCPATH.'resources/js/'.$pattern) ?: [];
        if ($assets !== []): ?>
            <script src="<?= esc(base_url('resources/js/'.basename($assets[0])),'attr') ?>" defer></script>
        <?php endif;
    endforeach ?>
    <?= view('partial/pos_print_font', ['printFont' => $printFont]) ?>
    <script src="<?= esc(base_url('js/pos-barcode-sheet.js'), 'attr') ?>" defer></script>
    <link rel="stylesheet" href="<?= esc(base_url('css/pos-barcode-sheet.css'), 'attr') ?>">
</head>
<body class="pos-barcode-standalone">
<main id="barcode-sheet" data-ready="<?= esc($ar ? 'ملف الملصقات جاهز. اطبع بالحجم الفعلي 100٪ دون ملاءمة الصفحة.' : 'Labels ready. Print at Actual Size (100%), not Fit to Page.', 'attr') ?>"
      data-error="<?= esc($ar ? 'تعذر تجهيز الملصقات. تحقق من أكواد الأصناف وإعدادات أبعاد الباركود وعدد الملصقات في الصف.' : 'Unable to prepare labels. Check item codes, barcode dimensions and labels per row.', 'attr') ?>">
    <h1 class="barcode-heading"><?= esc($title) ?></h1>
    <p class="barcode-description"><?= esc($ar ? 'ملصقات الباركود تُطبع بالمقاس المحدد في إعدادات المكتب على ورق A4.' : 'A4 barcode labels use the physical size configured in Office.') ?></p>
    <div class="barcode-summary">
        <div><span><?= esc($ar ? 'عدد الملصقات' : 'Labels') ?></span><strong><?= count($sheet['labels']) ?></strong></div>
        <div><span><?= esc($ar ? 'حجم الورق' : 'Paper size') ?></span><strong>A4</strong></div>
        <div><span><?= esc($ar ? 'ملصقات في الصف' : 'Labels per row') ?></span><strong><?= (int) $sheet['columns'] ?></strong></div>
    </div>
    <script type="application/json" id="barcode-model"><?= json_encode($model, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <div class="barcode-actions">
        <a data-open target="_blank" rel="noopener noreferrer" aria-disabled="true" tabindex="-1"><?= esc($ar ? 'عرض وطباعة PDF' : 'View and print PDF') ?></a>
        <a data-download download="barcode-labels.pdf" aria-disabled="true" tabindex="-1"><?= esc($ar ? 'تنزيل PDF' : 'Download PDF') ?></a>
    </div>
    <p class="barcode-status" role="status" aria-live="polite" data-status><?= esc($ar ? 'جارٍ تجهيز الملصقات…' : 'Preparing labels…') ?></p>
    <?php if ($sheet['errors']): ?>
        <div class="barcode-error">
            <strong><?= esc($ar ? 'أصناف تحتاج إلى تصحيح الباركود' : 'Items requiring barcode correction') ?></strong>
            <ul><?php foreach ($sheet['errors'] as $error): ?><li><?= esc($error) ?></li><?php endforeach ?></ul>
        </div>
    <?php endif ?>
    <?php if (!empty($sheet['labels']) && empty($sheet['errors']) && empty($incomplete_selection)): ?>
        <section class="barcode-preview" data-preview hidden>
            <h2><?= esc($ar ? 'معاينة الملصقات' : 'Label preview') ?></h2>
            <p><?= esc($ar ? 'عينة من الملصقات؛ المقاس الفعلي محفوظ في ملف PDF.' : 'A sample of the labels; the PDF preserves the actual dimensions.') ?></p>
            <div class="barcode-preview-grid">
                <?php foreach (array_slice($sheet['labels'], 0, 6) as $label): ?>
                    <div class="barcode-preview-label">
                        <div><?= esc($label['rows'][0]) ?></div>
                        <svg aria-hidden="true" viewBox="<?= -10 ?> 0 <?= (int) $label['modules'] + 20 ?> <?= (int) $label['height'] ?>" preserveAspectRatio="none">
                            <?php foreach ($label['bars'] as [$x, $y, $w, $h]): ?>
                                <rect x="<?= (int) $x ?>" y="<?= (int) $y ?>" width="<?= (int) $w ?>" height="<?= (int) $h ?>"/>
                            <?php endforeach ?>
                        </svg>
                        <div><?= esc($label['rows'][1]) ?></div>
                        <div><?= esc($label['rows'][2]) ?></div>
                    </div>
                <?php endforeach ?>
            </div>
            <?php if (count($sheet['labels']) > 6): ?>
                <p><?= esc($ar ? 'يحتوي ملف PDF على جميع الملصقات المختارة، وليس العينة فقط.' : 'The PDF contains all selected labels, not just this sample.') ?></p>
            <?php endif ?>
        </section>
    <?php endif ?>
    <footer dir="ltr" style="margin: 1.5rem auto 1rem; text-align: center;">
        <a href="https://opensourcepos.org" target="_blank" rel="noopener noreferrer">Open Source Point of Sale</a>
    </footer>
</main>
</body>
</html>
