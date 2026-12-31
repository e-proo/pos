<a class="rw-card rw-report-card" href="<?= esc($href($entry), 'attr') ?>" data-report-search="<?= esc($entry['title'] . ' ' . $entry['description'], 'attr') ?>">
    <span class="rw-icon-tile"><?= $icon($entry['icon']) ?></span>
    <div><strong><?= esc($entry['title']) ?></strong><p><?= esc($entry['description']) ?></p><small><?= $icon('table') ?> <?= $tr('جدول', 'Table') ?><?php if ($entry['chart']): ?> · <?= $icon('chart') ?> <?= $tr('رسم بياني', 'Chart') ?><?php endif ?></small></div>
    <?= $icon('chevron') ?>
</a>
