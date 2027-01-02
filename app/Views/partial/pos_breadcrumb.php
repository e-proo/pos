<?php if (count($crumbs) > 1): ?>
<nav class="pos-breadcrumb print_hide<?= !empty($breadcrumbClass) ? ' ' . esc($breadcrumbClass, 'attr') : '' ?>" aria-label="<?= esc(str_starts_with(current_language_code(), 'ar') ? 'مسار التنقل' : 'Breadcrumb', 'attr') ?>">
    <ol>
        <?php foreach (array_values($crumbs) as $index => $crumb): ?>
            <li>
                <?php if ($index === count($crumbs) - 1): ?>
                    <span aria-current="page"><?= esc($crumb['label']) ?></span>
                <?php elseif (!empty($crumb['href'])): ?>
                    <a href="<?= esc($crumb['href'], 'attr') ?>"><?= esc($crumb['label']) ?></a>
                <?php else: ?>
                    <span><?= esc($crumb['label']) ?></span>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ol>
</nav>
<?php endif ?>
