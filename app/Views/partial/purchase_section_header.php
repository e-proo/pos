<?php

use App\Libraries\PurchaseNavigation;
use App\Models\Employee;

$destinations            = PurchaseNavigation::destinations(model(Employee::class), (int) session()->get('person_id'));
$links                   = PurchaseNavigation::sections($sectionKey, $destinations);
[$family, $sectionTitle] = match ($sectionKey) {
    'register', 'quick', 'history'   => ['receiving', lang('Module.receivings')],
    'supplier_directory', 'payables' => ['suppliers', lang('Module.suppliers')],
    'reports', 'report_directory'    => ['reports', lang('Module.reports')],
    default                          => ['items', lang('Module.items')],
};
$actions = $actionsHtml ?? '';
if ($family === 'receiving' && isset($destinations['history'])) {
    // This is a report, not a receiving tab. Show an explicit direct shortcut.
    $actions .= anchor($destinations['history']['href'], esc($destinations['history']['label']), ['class' => 'pw-btn pw-secondary pos-section-external']);
}
$pageTitle ??= $links[$sectionKey]['label'] ?? $sectionTitle;
if ($pageTitle === $sectionTitle) {
    $pageTitle = str_starts_with(current_language_code(), 'ar') ? 'نظرة عامة' : 'Overview';
}
?>
<?= view('partial/pos_section_header', [
    'sectionId'        => $family, 'sectionTitle' => $sectionTitle, 'pageTitle' => $pageTitle,
    'headingId'        => $headingId ?? 'purchase-section-heading', 'activeKey' => $sectionKey,
    'links'            => $links, 'listId' => 'receiving-destinations', 'navClass' => 'recv-section-nav purchase-section-nav',
    'sectionAttribute' => 'data-receiving-section', 'help' => $help ?? '', 'actionsHtml' => $actions,
    'crumbs'           => $crumbs ?? [],
]) ?>
