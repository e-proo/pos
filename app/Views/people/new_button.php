<?php $newLabel = lang(ucfirst($controller) . '.new'); ?>
<button type="button" class="<?= !empty($primary) ? 'pw-btn' : 'btn btn-info btn-sm pull-right' ?> modal-dlg"
        data-btn-submit="<?= esc(lang('Common.submit'), 'attr') ?>"
        data-href="<?= esc($controller . '/view', 'attr') ?>" title="<?= esc($newLabel, 'attr') ?>">
    <span class="glyphicon glyphicon-user" aria-hidden="true"></span> <?= esc($newLabel) ?>
</button>
