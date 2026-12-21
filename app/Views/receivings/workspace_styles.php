<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
<?= view('partial/pos_workspace_styles') ?>
<script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-receiving.css'), 'attr') ?>">
<?php endif ?>
