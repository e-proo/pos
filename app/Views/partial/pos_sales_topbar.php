<?php

use App\Models\CashDrawer;
use App\Models\Employee;

$personId      = (int) $user_info->person_id;
$employee      = model(Employee::class);
$shift         = null;
$drawerEnabled = false;

try {
    $ledger        = new CashDrawer(db_connect());
    $drawerEnabled = empty($reportsLayout) && $ledger->enabled();
    if ($drawerEnabled) {
        $manager = $employee->isAdmin($personId);

        foreach ($ledger->drawers($personId, $manager) as $drawer) {
            if (!$manager || $drawer['sale_default']) {
                $shift = $drawer;
                break;
            }
        }
    }
} catch (Throwable) {
    // Do not misrepresent a failed status lookup as an open shift.
    $drawerEnabled = false;
    $shift         = null;
}
?>
<header class="pos-sales-topbar">
    <div class="pos-sales-brand">
        <a href="<?= esc(site_url(), 'attr') ?>" class="pos-sales-brand-icon" aria-label="<?= esc(lang('Module.home'), 'attr') ?>"><img src="<?= esc(base_url('images/storefront.svg'), 'attr') ?>" alt=""></a>
        <bdi>epro <span>POS</span></bdi>
        <span class="pos-sales-store"><?= esc($config['company']) ?></span>
    </div>
    <div class="pos-sales-top-meta">
        <?php if ($drawerEnabled): ?>
            <a href="<?= esc(site_url('cash_drawers'), 'attr') ?>" class="pos-sales-shift<?= !empty($shift['shift_id']) ? ' is-open' : '' ?>">
                <span class="pos-shift-dot" aria-hidden="true"></span>
                <?= esc(!empty($shift['shift_id']) ? lang('SalesWorkspace.shift_open') : lang('CashDrawers.inactive')) ?>
            </a>
        <?php endif ?>
        <?= view('partial/pos_modern_navigation', ['allowed_modules' => $allowed_modules, 'activeModule' => $activeModule, 'personId' => $personId, 'compactSalesNavigation' => true]) ?>
        <div class="pos-sales-user">
            <?= anchor("home/changePassword/{$personId}", esc(html_entity_decode("{$user_info->first_name} {$user_info->last_name}", ENT_QUOTES | ENT_HTML5, 'UTF-8')), ['class' => 'modal-dlg', 'data-btn-submit' => lang('Common.submit'), 'title' => lang('Employees.change_password')]) ?>
            <?php if (!empty($shift['name'])): ?><small><?= esc($shift['name']) ?></small><?php endif ?>
        </div>
        <?= form_open('home/logout', ['id' => 'logout_form']) ?>
            <button type="submit" class="btn btn-link" id="logout_button" title="<?= esc(lang('Login.logout'), 'attr') ?>"><span class="glyphicon glyphicon-log-out" aria-hidden="true"></span><span class="sr-only"><?= esc(lang('Login.logout')) ?></span></button>
        <?= form_close() ?>
    </div>
</header>
