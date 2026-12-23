<?php
use App\Models\Employee;
use App\Models\PurchaseFxRate;
use App\Models\PurchaseSupplierReport;
use App\Models\SupplierPayable;

$person = (int) session()->get('person_id');
$employee = model(Employee::class);
if ($person < 1 || !$employee->has_module_grant('receivings', $person)) {
    return;
}
$isAdmin = $employee->isAdmin($person);
$allowed = static fn (string $grant): bool => $isAdmin || $employee->has_grant($grant, $person);
$sections = [
    'register' => ['receivings', true],
    'quick' => ['quick_receipts', true],
    'payables' => ['supplier-payables', $allowed(SupplierPayable::PERMISSION)],
    'reports' => ['purchase-supplier-reports', $allowed(PurchaseSupplierReport::PERMISSION)],
    'rates' => ['purchase-fx', $allowed(PurchaseFxRate::PERMISSION)],
    'pricing' => ['fx-retail', $isAdmin],
    'controls' => ['receivings/stockControl', $isAdmin],
];

$links = [];
foreach ($sections as $key => [$path, $visible]) {
    if ($visible) {
        $links[$key] = ['href' => site_url($path), 'label' => lang('ReceivingUi.nav_' . $key)];
    }
}
echo view('partial/pos_workspace_nav', [
    'active' => $sectionKey,
    'links' => $links,
    'listId' => 'receiving-destinations',
    'navClass' => 'recv-section-nav',
    'navLabel' => lang('ReceivingUi.workspace'),
    'switchLabel' => lang('ReceivingUi.sections'),
    'sectionAttribute' => 'data-receiving-section',
    'currentType' => 'location',
]);
