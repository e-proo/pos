<?php
/** Shared link-based workspace navigation; destinations retain their own permissions. */
$current = $links[$active] ?? null;
?>
<nav class="<?= esc($navClass, 'attr') ?> print_hide" aria-label="<?= esc($navLabel, 'attr') ?>">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off' && $current): ?>
        <button type="button" class="pw-switch" aria-controls="<?= esc($listId, 'attr') ?>" aria-expanded="false">
            <span><?= esc($switchLabel) ?></span>
            <?= esc($current['label']) ?>
        </button>
    <?php endif ?>
    <ul id="<?= esc($listId, 'attr') ?>" class="pw-tabs">
        <?php foreach ($links as $key => $link): ?>
            <li><a href="<?= esc($link['href'], 'attr') ?>"<?php if (!empty($sectionAttribute)): ?> <?= esc($sectionAttribute, 'attr') ?>="<?= esc($key, 'attr') ?>"<?php endif ?><?php if (!empty($link['customerOrigin'])): ?> data-customer-origin="<?= (int) $link['customerOrigin'] ?>" <?= view('customers/navigation_context') ?><?php endif ?><?php if (!empty($link['accountTab'])): ?> data-account-tab="<?= esc($link['accountTab'], 'attr') ?>"<?php endif ?><?= $key === $active ? ' aria-current="' . esc($currentType ?? 'page', 'attr') . '"' : '' ?>><?= esc($link['label']) ?></a></li>
        <?php endforeach ?>
    </ul>
</nav>
