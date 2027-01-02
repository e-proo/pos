<?php

use App\Models\Employee;

$arabic       = str_starts_with(current_language_code(), 'ar');
$sectionTitle = lang('Module.' . $module);
$pageTitle    = $arabic ? 'الإدارة والسجلات' : 'Manage records';
$active       = $module;
$links        = [];
if (in_array($module, ['expenses', 'expenses_categories'], true)) {
    $sectionTitle = lang('Module.expenses');
    $employee     = model(Employee::class);
    $person       = (int) session()->get('person_id');

    foreach (['expenses', 'expenses_categories'] as $key) {
        if ($employee->has_module_grant($key, $person)) {
            $links[$key] = ['href' => site_url($key), 'label' => lang('Module.' . $key)];
        }
    }
    $pageTitle = $links[$module]['label'] ?? $sectionTitle;
} elseif ($module === 'cashups') {
    $sectionTitle = lang('CashDrawers.title');
    $pageTitle    = lang('CashDrawers.history');
} elseif ($module === 'messages') {
    $pageTitle = lang('Messages.sms_send');
}
?>
<script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
<?= view('partial/pos_section_header', [
    'sectionId'    => in_array($module, ['expenses', 'expenses_categories'], true) ? 'expenses' : $module,
    'sectionTitle' => $sectionTitle, 'pageTitle' => $pageTitle, 'headingId' => $headingId ?? 'management-section-heading',
    'activeKey'    => $active, 'links' => $links,
]) ?>
