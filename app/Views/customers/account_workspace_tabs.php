<?php
$l = static fn ($key) => esc(lang('CustomerAccountWorkspace.' . $key));
$link = static fn (array $options) => esc($statementUrl . '?' . http_build_query($periodOptions + $options), 'attr');
$main = [
    'summary' => ['tab' => 'summary', 'items' => 0],
    'purchases' => ['tab' => 'purchases', 'items' => 1, 'layout' => 'table'],
    'collections' => ['tab' => 'collections'],
];
?>
<nav class="account-workspace-tabs print_hide" aria-label="<?= esc(lang('Receivables.statement'), 'attr') ?>">
    <?php foreach ($main as $key => $target): ?>
        <?php $active = $accountTab === $key || ($accountTab === 'aging' && $key === 'summary'); ?>
        <a class="account-workspace-tab" data-account-tab="<?= $key ?>" href="<?= $link($target) ?>"<?= $active ? ' aria-current="page"' : '' ?>>
            <span class="glyphicon <?= ['summary'=>'glyphicon-stats','purchases'=>'glyphicon-list-alt','collections'=>'glyphicon-credit-card'][$key] ?>" aria-hidden="true"></span><span><?= $l($key) ?></span>
        </a>
    <?php endforeach ?>
</nav>
