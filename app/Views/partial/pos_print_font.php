<?php
use App\Libraries\PrintFontPolicy;
$printFont = PrintFontPolicy::valid($printFont ?? null) ? $printFont : PrintFontPolicy::selected(config('OSPOS')->settings);
?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-print-font.css'), 'attr') ?>">
<script src="<?= esc(base_url('js/pos-print-fonts.js'), 'attr') ?>" defer></script>
<script src="<?= esc(base_url('js/pos-pdf-text.js'), 'attr') ?>" defer></script>
<script src="<?= esc(base_url('js/print-fonts/' . $printFont . '.js'), 'attr') ?>" defer></script>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-print-dialog.css'), 'attr') ?>">
<script src="<?= esc(base_url('js/pos-print-core.js'), 'attr') ?>" defer></script>
<?= view('partial/pos_grid_export', [], ['saveData'=>false]) ?>
