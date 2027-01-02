    <button type="button" class="rw-mobile-menu" id="rw-menu" aria-controls="rw-sidebar" aria-expanded="false"><?= $icon('menu') ?> <?= $tr('مركز التقارير', 'Reports center') ?></button>
    <button type="button" class="rw-overlay" id="rw-overlay" aria-label="<?= $tr('إغلاق القائمة', 'Close menu') ?>" hidden></button>
    <aside class="rw-sidebar" id="rw-sidebar">
        <div class="rw-side-title"><strong><?= $tr('مركز التقارير', 'Reports center') ?></strong><small><?= $tr('متابعة وتحليل أعمال المحل', 'Your business at a glance') ?></small></div>
        <nav aria-label="<?= $tr('التقارير حسب النشاط', 'Reports by activity') ?>">
            <small class="rw-nav-caption"><?= $tr('نظرة عامة', 'Overview') ?></small>
            <a href="<?= esc($root, 'attr') ?>" class="rw-nav-link<?= $isHome ? ' active' : '' ?>"<?= $isHome ? ' aria-current="page"' : '' ?>><?= $icon('grid') ?><strong><?= $tr('نظرة عامة', 'Overview') ?></strong></a>
            <small class="rw-nav-caption"><?= $tr('التقارير حسب النشاط', 'Reports by activity') ?></small>
            <?php foreach ($groups as $key => $g): $count = count($groupEntries($key));
                if (!$count) {
                    continue;
                } ?>
                <a href="<?= esc($root . '?group=' . $key . '&period=' . $workspacePeriod, 'attr') ?>" class="rw-nav-link<?= $group === $key ? ' active' : '' ?>"<?= $group === $key ? ' aria-current="page"' : '' ?>><?= $icon($g[1]) ?><strong><?= esc($g[0]) ?></strong><small><?= $count ?></small></a>
            <?php endforeach ?>
        </nav>
        <div class="rw-side-note"><?= $icon('lock') ?><?= $tr('عرض البيانات حسب الصلاحيات. لا يغير التقرير السجلات المالية.', 'Access follows your permissions. Reports do not change financial records.') ?></div>
    </aside>
