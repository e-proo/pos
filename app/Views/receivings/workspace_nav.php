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
?>
<nav class="recv-section-nav print_hide" aria-label="<?= esc(lang('ReceivingUi.workspace'), 'attr') ?>">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <button type="button" class="pw-switch" aria-controls="receiving-destinations" aria-expanded="false">
        <span><?= esc(lang('ReceivingUi.sections')) ?></span>
        <?= esc(lang('ReceivingUi.nav_' . $sectionKey)) ?>
    </button>
    <?php endif ?>
    <ul id="receiving-destinations" class="pw-tabs">
        <?php foreach ($sections as $key => [$path, $visible]): ?>
            <?php if (!$visible) { continue; } ?>
            <li><a href="<?= esc(site_url($path), 'attr') ?>" data-receiving-section="<?= esc($key, 'attr') ?>"<?= $key === $sectionKey ? ' aria-current="location"' : '' ?>>
                <?= esc(lang('ReceivingUi.nav_' . $key)) ?>
            </a></li>
        <?php endforeach ?>
    </ul>
</nav>
