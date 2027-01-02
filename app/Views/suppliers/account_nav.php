<?php

use App\Libraries\PurchaseNavigation;
use App\Models\Employee;

$id           = (int) $supplierId;
$available    = PurchaseNavigation::destinations(model(Employee::class), (int) session()->get('person_id'));
$arabic       = str_starts_with(current_language_code(), 'ar');
$profileLabel = $arabic ? 'ملف المورد' : 'Supplier profile';
$links        = [];
if (isset($available['supplier_directory'])) {
    $links['profile'] = ['href' => site_url('suppliers/profile/' . $id), 'label' => $profileLabel];
}
if (isset($available['payables'])) {
    $links['payables'] = ['href' => site_url('supplier-payables') . '?' . http_build_query(['supplier' => $id]), 'label' => lang('ReceivingUi.nav_payables')];
}
if (isset($available['reports'])) {
    $links['statement'] = ['href' => site_url('purchase-supplier-reports') . '?' . http_build_query(['supplier_id' => $id, 'workspace' => 'supplier'] + ($period ?? [])), 'label' => $arabic ? 'كشف حساب المورد' : 'Supplier statement'];
}
$crumbs = [];
if (isset($available['supplier_directory'])) {
    $crumbs[] = $available['supplier_directory'];
}
$name     = trim((string) ($supplierName ?? ''));
$crumbs[] = ['label' => $name !== '' ? $name : '#' . $id, 'href' => $links['profile']['href'] ?? null];
if ($active !== 'profile' && isset($links[$active])) {
    $crumbs[] = $links[$active];
}
if (!empty($documentLabel)) {
    $crumbs[] = ['label' => $documentLabel];
}
?>
<?php if (empty($hideContext)): ?><?= view('partial/pos_breadcrumb', ['crumbs' => $crumbs]) ?>
<?php if (isset($available['supplier_directory'])): ?>
    <script src="<?= esc(base_url('js/pos-directory-navigation.js'), 'attr') ?>" defer></script>
    <a class="pw-link print_hide" data-pos-directory-return="suppliers" data-pos-directory-record="<?= $id ?>" href="<?= esc(site_url('suppliers'), 'attr') ?>"><?= esc(lang('CustomerExperience.back_to_list')) ?></a>
<?php endif ?>
<?php endif ?>
<?= view('partial/pos_workspace_nav', [
    'active'      => $active, 'links' => $links, 'listId' => 'supplier-profile-destinations',
    'navClass'    => 'pos-workspace supplier-section-nav', 'navLabel' => $profileLabel,
    'switchLabel' => lang('ReceivingUi.sections'),
]) ?>
