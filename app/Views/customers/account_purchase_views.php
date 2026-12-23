<?php
$l = static fn (string $key) => esc(lang('CustomerAccountWorkspace.' . $key));
$link = static fn (array $options) => esc($statementUrl . '?' . http_build_query($periodOptions + ['tab'=>'purchases'] + $options), 'attr');
$views = [
    'table' => ['items' => 1, 'layout' => 'table'] + ($flatOptions ?? []),
    'invoices' => ['items' => 1, 'layout' => 'invoices'],
    'documents' => ['view' => 'documents', 'kind' => 'sales'],
];
?>
<div class="account-purchase-views print_hide" role="group" aria-label="<?= $l('view') ?>">
    <span class="account-view-label"><?= $l('view') ?></span>
    <div class="account-view-buttons">
        <?php foreach ($views as $key => $params): ?>
            <a class="pw-btn pw-secondary" data-account-view="<?= $key ?>" href="<?= $link($params) ?>"<?= $purchaseView === $key ? ' aria-current="page"' : '' ?>><?= $l($key === 'table' ? 'items' : $key) ?></a>
        <?php endforeach ?>
    </div>
</div>
