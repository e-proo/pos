<?php

use App\Libraries\PurchaseNavigation;
use App\Models\Employee;

$available = PurchaseNavigation::destinations(model(Employee::class), (int) session()->get('person_id'));
$links     = PurchaseNavigation::sections($sectionKey, $available);
if (count($links) > 1) {
    echo view('partial/pos_workspace_nav', [
        'active'           => $sectionKey,
        'links'            => $links,
        'listId'           => 'purchase-workspace-destinations',
        'navClass'         => 'pos-workspace purchase-section-nav',
        'navLabel'         => lang(in_array($sectionKey, ['supplier_directory', 'payables'], true) ? 'Module.suppliers' : 'Module.items'),
        'switchLabel'      => lang('ReceivingUi.sections'),
        'sectionAttribute' => 'data-receiving-section',
    ]);
}
