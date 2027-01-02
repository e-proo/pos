<?php

use App\Libraries\BuiltAssetTags;
use App\Libraries\ReportWorkspace as RW;

$groups       = RW::groups();
$catalog      = $workspaceCatalog;
$report       = $workspaceReport;
$group        = $report['group'] ?? $workspaceGroup;
$root         = site_url('reports');
$isHome       = $workspaceView === 'listing' && $group === '';
$isDirectory  = $workspaceView === 'listing' && !$isHome;
$tr           = static fn (string $ar, string $en): string => esc(RW::text($ar, $en));
$icon         = static fn (string $name): string => '<svg class="rw-icon" aria-hidden="true"><use href="#rw-icon-' . esc($name, 'attr') . '"/></svg>';
$href         = static fn (array $entry): string => RW::url($entry, $workspaceDates, $workspaceTime);
$groupEntries = static fn (string $key): array => array_filter($catalog, static fn (array $entry): bool => $entry['group'] === $key);
$heading      = $isHome ? RW::text('نظرة عامة على المحل', 'Store overview') : ($isDirectory ? $groups[$group][0] : $report['title']);
$desc         = $isHome ? RW::text('تابع المبيعات والربح الإجمالي، ثم انتقل مباشرة إلى التقرير الذي تحتاجه.', 'Track sales and gross profit, then open the report you need.') : ($isDirectory ? $groups[$group][2] : $report['description']);
$periods      = ['today' => RW::text('اليوم', 'Today'), 'yesterday' => RW::text('أمس', 'Yesterday'), 'week' => RW::text('آخر 7 أيام', 'Last 7 days'), 'month' => RW::text('هذا الشهر', 'This month')];
?>
<?= view('partial/header', ['reportsLayout' => true]) ?>
<link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-reports-workspace.css'), 'attr') ?>">
<script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-reports-workspace.js'), 'attr') ?>" defer></script>
<?= view('reports/workspace_icons') ?>
<div class="rw-app<?= $workspaceView === 'listing' ? ' pos-report-directory' : '' ?>" id="reportWorkspace">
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
    <main class="rw-main">
        <?php
        $crumbs = [['label' => lang('Module.reports'), 'href' => $root]];
        if ($report) {
            $crumbs[] = ['label' => $groups[$group][0], 'href' => $root . '?group=' . $group . '&period=' . $workspacePeriod];
        }
        $crumbs[] = ['label' => $isHome ? RW::text('نظرة عامة', 'Overview') : $heading];
        ?>
        <?= view('partial/pos_breadcrumb', ['crumbs' => $crumbs, 'breadcrumbClass' => 'rw-crumb']) ?>
        <div class="rw-heading"><div><h1><?= esc($heading) ?></h1><p><?= esc($desc) ?></p></div>
        <?php if ($workspaceView === 'listing'): ?>
            <label class="rw-search"><?= $icon('search') ?><input id="rw-search" type="search" placeholder="<?= $tr('ابحث في التقارير...', 'Find a report...') ?>" aria-label="<?= $tr('ابحث في التقارير', 'Find a report') ?>"></label>
        <?php else: ?>
            <div class="rw-top-actions" id="rw-top-actions"><?php if ($report['chart']): ?>
            <div class="rw-mode" role="group" aria-label="<?= $tr('طريقة العرض', 'View') ?>">
                <?php foreach ([false, true] as $chart): ?>
                <a class="<?= $workspaceGraph === $chart ? 'active' : '' ?>" href="<?= esc(site_url('reports/' . ($chart ? 'graphical_' : '') . $report['route']), 'attr') ?>" data-rw-mode="<?= $chart ? 'chart' : 'table' ?>"<?= $workspaceGraph === $chart ? ' aria-current="page"' : '' ?>><?= $icon($chart ? 'chart' : 'table') ?><?= $chart ? $tr('الرسم البياني', 'Chart') : $tr('الجدول', 'Table') ?></a>
                <?php endforeach ?>
            </div><?php endif ?></div>
        <?php endif ?>
        </div>
        <?php if ($isHome): ?>
            <div class="rw-period-overview"><div class="rw-periods"><?php foreach ($periods as $id => $label): ?><a class="<?= $workspacePeriod === $id ? 'active' : '' ?>" href="<?= esc($root . '?period=' . $id, 'attr') ?>"><?= esc($label) ?></a><?php endforeach ?><?php if (isset($catalog['summary_sales'])): ?><a href="<?= esc(site_url('reports/summary_sales'), 'attr') ?>"><?= $tr('مخصص', 'Custom') ?></a><?php endif ?></div><span><?= $icon('calendar') ?> <bdi><?= esc(implode(' – ', $workspaceDates)) ?></bdi></span></div>
            <?php if ($workspaceOverview): ?>
                <?php $overviewSummary         = $workspaceOverview['summary'];
                $overviewSummary['operations'] = array_sum(array_column($workspaceOverview['rows'], 'sales')); ?>
                <?= view('reports/workspace_kpis', ['values' => $overviewSummary, 'overview' => true, 'workspaceReport' => null]) ?>
            <?php endif ?>
            <div class="rw-overview-grid">
                <?php if ($workspaceOverview): ?><section class="rw-card rw-chart-card"><div class="rw-section-title"><div><h2><?= $tr('حركة المبيعات', 'Sales activity') ?></h2><p><?= $tr('المبيعات ومجمل الربح في الفترة المختارة', 'Sales and gross profit for the selected period') ?></p></div><a href="<?= esc($href($catalog['summary_sales']), 'attr') ?>"><?= $tr('فتح التقرير', 'Open report') ?> <?= $icon('chevron') ?></a></div><?= view('reports/workspace_trend', ['trendRows' => $workspaceOverview['rows']]) ?></section><?php endif ?>
                <section class="rw-card rw-quick"><h2><?= $tr('تقارير سريعة', 'Quick reports') ?></h2><p><?= $tr('الأكثر استخدامًا في العمل اليومي', 'Frequently used reports') ?></p><?php foreach (['summary_sales', 'detailed_sales', 'inventory_low', 'summary_payments'] as $key): if (!isset($catalog[$key])) {
                    continue;
                } $entry = $catalog[$key]; ?><a class="rw-quick-row" href="<?= esc($href($entry), 'attr') ?>"><span class="rw-icon-tile"><?= $icon($entry['icon']) ?></span><span><strong><?= esc($entry['title']) ?></strong><small><?= esc($entry['description']) ?></small></span><?= $icon('chevron') ?></a><?php endforeach ?></section>
            </div>
            <h2 class="rw-directory-title"><?= $tr('كل التقارير', 'All reports') ?></h2>
            <div class="rw-groups" id="rw-groups"><?php foreach ($groups as $key => $g): $count = count($groupEntries($key));
                if (!$count) {
                    continue;
                } ?><a class="rw-card rw-group" href="<?= esc($root . '?group=' . $key . '&period=' . $workspacePeriod, 'attr') ?>"><span class="rw-icon-tile"><?= $icon($g[1]) ?></span><div><strong><?= esc($g[0]) ?></strong><small><?= $count ?> <?= $tr('تقارير', 'reports') ?> · <?= esc($g[2]) ?></small></div><?= $icon('chevron') ?></a><?php endforeach ?></div>
            <div class="rw-directory" id="rw-search-results" hidden><?php foreach ($catalog as $entry): ?><?= view('reports/workspace_report_card', compact('entry', 'href', 'icon', 'tr')) ?><?php endforeach ?></div>
        <?php elseif ($isDirectory): ?>
            <div class="rw-group-summary"><?= $icon($groups[$group][1]) ?><div><strong><?= esc($groups[$group][0]) ?></strong><p><?= esc($groups[$group][2]) ?></p></div><span><?= count($groupEntries($group)) ?> <?= $tr('تقارير', 'reports') ?></span></div>
            <div class="rw-directory" id="rw-search-results"><?php foreach ($groupEntries($group) as $entry): ?><?= view('reports/workspace_report_card', compact('entry', 'href', 'icon', 'tr')) ?><?php endforeach ?></div>
        <?php else: ?>
            <?= view('reports/workspace_filters', ['report' => $report, 'periods' => $periods, 'icon' => $icon, 'tr' => $tr]) ?>
            <?php if (!$workspaceInput): ?>
                <?php $values = $workspaceMetrics ?? ($workspaceGraph ? $summary_data_1 : ($overall_summary_data ?? $summary_data ?? [])); ?>
                <?= view('reports/workspace_kpis', ['values' => $values, 'overview' => false, 'workspaceReport' => $report]) ?>
                <?php if (isset($inventoryCurrencyBreakdown)): ?>
                    <?= view('reports/inventory_currency_breakdown', ['breakdown' => $inventoryCurrencyBreakdown]) ?>
                <?php endif ?>
                <div class="rw-card rw-result"><div class="rw-result-heading"><h2><?= $tr('نتائج التقرير', 'Report results') ?></h2><small id="rw-result-count"></small></div>
                <?= view('reports/' . $workspaceView, ['workspaceEmbedded' => true]) ?>
                </div>
            <?php else: ?>
                <section class="rw-card rw-empty"><?= $icon('filter') ?><h2><?= $tr('اختر نطاق التقرير', 'Choose a report scope') ?></h2><p><?= $tr('حدد الخيارات أعلاه لعرض البيانات الفعلية.', 'Select the options above to load actual data.') ?></p></section>
            <?php endif ?>
        <?php endif ?>
        <p class="rw-no-results" id="rw-no-results" hidden><?= $tr('لم يتم العثور على تقرير مطابق.', 'No matching report.') ?></p>
    </main>
</div>
<?= view('partial/footer') ?>
