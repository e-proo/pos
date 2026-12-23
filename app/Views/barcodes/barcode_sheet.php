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
    <style>
        body { margin: 0; background: #eff5f2; color: #103d31; font: 16px/1.6 sans-serif; }
        main { max-width: 40rem; padding: 24px; margin: 32px auto; background: white; border-radius: 12px; }
        .barcode-actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .barcode-actions a { padding: 9px 14px; min-height: 26px; background: #12664c; color: white; border-radius: 8px; text-decoration: none; }
        .barcode-actions a[aria-disabled=true] { opacity: .55; }
        @media (max-width: 600px) { main { margin: 12px; padding: 16px; } }
    </style>
</head>
<body>
<main id="barcode-sheet" data-ready="<?= esc($ar ? 'ملف الملصقات جاهز. اطبع بالحجم الفعلي 100٪ دون ملاءمة الصفحة.' : 'Labels ready. Print at Actual Size (100%), not Fit to Page.', 'attr') ?>"
      data-error="<?= esc($ar ? 'تعذر تجهيز الملصقات. تحقق من أكواد الأصناف وإعدادات أبعاد الباركود وعدد الملصقات في الصف.' : 'Unable to prepare labels. Check item codes, barcode dimensions and labels per row.', 'attr') ?>">
    <h1><?= esc($title) ?></h1>
    <p><?= esc($ar ? 'ملصقات الباركود بحجمها المحدد في إعدادات المكتب (A4).' : 'A4 barcode labels at the physical size configured in Office.') ?></p>
    <script type="application/json" id="barcode-model"><?= json_encode($model, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <div class="barcode-actions">
        <a data-open target="_blank" rel="noopener noreferrer" aria-disabled="true"><?= esc($ar ? 'عرض وطباعة PDF' : 'View and print PDF') ?></a>
        <a data-download download="barcode-labels.pdf" aria-disabled="true"><?= esc($ar ? 'تنزيل PDF' : 'Download PDF') ?></a>
    </div>
    <p role="status" aria-live="polite" data-status><?= esc($ar ? 'جارٍ تجهيز الملصقات…' : 'Preparing labels…') ?></p>
    <?php if ($sheet['errors']): ?>
        <ul><?php foreach ($sheet['errors'] as $error): ?><li><?= esc($error) ?></li><?php endforeach ?></ul>
    <?php endif ?>
</main>
</body>
</html>
