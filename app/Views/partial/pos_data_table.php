<?php
// Callers supply escaped column labels and escaped text or trusted view markup in each cell.
?>
<div class="table-responsive pos-data-viewport">
<table class="table table-striped table-hover table-bordered pos-data-table"
       <?php if (isset($id)): ?>id="<?= esc($id, 'attr') ?>"<?php endif ?>
       <?php if (isset($labelledBy)): ?>aria-labelledby="<?= esc($labelledBy, 'attr') ?>"<?php endif ?>
       data-pos-grid="<?= esc($mode ?? 'local', 'attr') ?>"
       <?php if (!empty($exportUrl)): ?>data-export-url="<?= esc($exportUrl, 'attr') ?>"<?php endif ?>
       <?php if (!empty($noExport)): ?>data-no-export<?php endif ?>>
    <thead><tr>
        <?php foreach ($headers as $key => $heading): ?>
            <th scope="col" data-pos-field="<?= esc($key, 'attr') ?>" <?= $key === 'actions' || in_array($key, $essential ?? [], true) ? 'data-pos-essential' : '' ?>
                <?= $key === 'actions' ? 'data-pos-nosort data-export-exclude' : '' ?>><?= $heading ?></th>
        <?php endforeach ?>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <tr>
            <?php foreach ($headers as $key => $heading): ?>
                <?php $cell = $row[$key] ?? '—'; ?>
                <td<?= is_array($cell) ? ' data-sort-value="' . esc((string) $cell['sort'], 'attr') . '"' : '' ?>>
                    <?= is_array($cell) ? $cell['html'] : $cell ?>
                </td>
            <?php endforeach ?>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>
</div>
