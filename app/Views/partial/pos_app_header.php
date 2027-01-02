<?php

use App\Libraries\AppNavigation;
use App\Libraries\PurchaseNavigation;
use App\Models\CashDrawer;
use App\Models\Employee;
use App\Models\Module;

$personId       = (int) $user_info->person_id;
$employee       = model(Employee::class);
$modules        = model(Module::class)->getGlobalNavigationModules($personId);
$quickModules   = array_intersect(['sales', 'customers', 'items', 'receivings'], array_column($modules, 'module_id'));
$canHome        = $employee->has_module_grant('home', $personId);
$manager        = $employee->isAdmin($personId) && $employee->has_module_grant('office', $personId);
$canDrawer      = $manager || $employee->has_module_grant('sales', $personId) || $employee->has_module_grant('cashups', $personId);
$visibleModules = array_values(array_unique(array_merge(
    $canHome ? ['home'] : [],
    array_column($modules, 'module_id'),
    $canDrawer ? ['cash_drawers'] : [],
)));
$purchaseDestinations = PurchaseNavigation::destinations($employee, $personId);
$special              = [];

foreach (['payables' => 'supplier-payables', 'reports' => 'purchase-supplier-reports', 'rates' => 'purchase-fx', 'pricing' => 'fx-retail', 'controls' => 'stock-controls'] as $key => $id) {
    $parent = match ($key) {
        'payables' => 'suppliers',
        'reports'  => 'reports',
        default    => 'items',
    };
    if (isset($purchaseDestinations[$key]) && (in_array('receivings', $visibleModules, true) || in_array($parent, $visibleModules, true))) {
        $special[$id] = $purchaseDestinations[$key];
    }
}
$visibleModules = array_merge($visibleModules, array_keys($special));
$routePrefix    = $activeModule;
$action         = service('request')->getUri()->getSegment(2);
$activeModule   = AppNavigation::active($routePrefix, $visibleModules, $action);
if ($routePrefix === 'purchase-supplier-reports' && service('request')->getGet('workspace') === 'supplier'
    && (int) service('request')->getGet('supplier_id') > 0) {
    $activeModule = in_array('suppliers', $visibleModules, true) ? 'suppliers'
        : (in_array('supplier-payables', $visibleModules, true) ? 'supplier-payables' : $activeModule);
}

$quickActive = match ($activeModule) {
    'purchase-fx', 'fx-retail', 'stock-controls' => in_array('items', $quickModules, true) ? 'items' : null,
    default                                      => $activeModule,
};
$menuGroups    = AppNavigation::groups($visibleModules);
$isArabic      = str_starts_with(current_language_code(), 'ar');
$moduleLabel   = static fn (string $id): string => lang($id === 'cash_drawers' ? 'CashDrawers.title' : 'Module.' . $id);
$shift         = null;
$drawerEnabled = false;

if ($canDrawer) {
    try {
        $ledger        = new CashDrawer(db_connect());
        $drawerEnabled = $ledger->enabled();
        if ($drawerEnabled) {
            foreach ($ledger->drawers($personId, $manager) as $drawer) {
                if (!$manager || $drawer['sale_default']) {
                    $shift = $drawer;
                    break;
                }
            }
        }
    } catch (Throwable) {
        // A failed lookup or unavailable schema cannot imply an open shift.
        $drawerEnabled  = false;
        $visibleModules = array_values(array_unique(array_merge(
            $canHome ? ['home'] : [],
            array_column($modules, 'module_id'),
            $canDrawer ? ['cash_drawers'] : [],
        )));
        $purchaseDestinations = PurchaseNavigation::destinations($employee, $personId);
        $special              = [];

        foreach (['payables' => 'supplier-payables', 'reports' => 'purchase-supplier-reports', 'rates' => 'purchase-fx', 'pricing' => 'fx-retail', 'controls' => 'stock-controls'] as $key => $id) {
            $parent = match ($key) {
                'payables' => 'suppliers',
                'reports'  => 'reports',
                default    => 'items',
            };
            if (isset($purchaseDestinations[$key]) && (in_array('receivings', $visibleModules, true) || in_array($parent, $visibleModules, true))) {
                $special[$id] = $purchaseDestinations[$key];
            }
        }
        $visibleModules = array_merge($visibleModules, array_keys($special));
        $routePrefix    = $activeModule;
        $action         = service('request')->getUri()->getSegment(2);
        $activeModule   = AppNavigation::active($routePrefix, $visibleModules, $action);
        if ($routePrefix === 'purchase-supplier-reports' && service('request')->getGet('workspace') === 'supplier'
            && (int) service('request')->getGet('supplier_id') > 0) {
            $activeModule = in_array('suppliers', $visibleModules, true) ? 'suppliers'
                : (in_array('supplier-payables', $visibleModules, true) ? 'supplier-payables' : $activeModule);
        }

        $quickActive = match ($activeModule) {
            'purchase-fx', 'fx-retail', 'stock-controls' => in_array('items', $quickModules, true) ? 'items' : null,
            default                                      => $activeModule,
        };
        $menuGroups  = AppNavigation::groups($visibleModules);
        $isArabic    = str_starts_with(current_language_code(), 'ar');
        $moduleLabel = static fn (string $id): string => lang($id === 'cash_drawers' ? 'CashDrawers.title' : 'Module.' . $id);
        $shift       = null;
    }
}

$name = html_entity_decode("{$user_info->first_name} {$user_info->last_name}", ENT_QUOTES | ENT_HTML5, 'UTF-8');
?>
<header class="pos-app-header" aria-label="epro POS">
    <div class="pos-app-brand">
        <?php if ($canHome): ?>
            <a href="<?= esc(site_url(), 'attr') ?>" class="pos-app-brand-icon" aria-label="<?= esc(lang('Module.home'), 'attr') ?>"<?= $activeModule === 'home' ? ' aria-current="page"' : '' ?>><img src="<?= esc(base_url('images/storefront.svg'), 'attr') ?>" alt=""></a>
        <?php else: ?>
            <span class="pos-app-brand-icon"><img src="<?= esc(base_url('images/storefront.svg'), 'attr') ?>" alt=""></span>
        <?php endif ?>
        <bdi>epro <span>POS</span></bdi>
        <span class="pos-app-store" title="<?= esc($config['company'], 'attr') ?>"><?= esc($config['company']) ?></span>
    </div>
    <?php if (!empty($quickModules)): ?>
        <nav class="pos-app-quick" aria-label="<?= esc(lang('SalesWorkspace.quick_navigation'), 'attr') ?>">
            <?php foreach ($quickModules as $moduleId): ?>
                <a href="<?= esc(site_url($moduleId), 'attr') ?>"<?= $moduleId === $quickActive ? ' aria-current="page"' : '' ?>><?= esc(lang('Module.' . $moduleId)) ?></a>
            <?php endforeach ?>
        </nav>
    <?php endif ?>
    <div class="pos-app-meta">
        <?php if ($drawerEnabled): ?>
            <a href="<?= esc(site_url('cash_drawers'), 'attr') ?>" class="pos-app-shift<?= !empty($shift['shift_id']) ? ' is-open' : '' ?>">
                <span class="pos-app-shift-dot" aria-hidden="true"></span>
                <?= esc(!empty($shift['shift_id']) ? lang('SalesWorkspace.shift_open') : lang('CashDrawers.inactive')) ?>
            </a>
        <?php endif ?>
        <nav class="pos-app-menu" aria-label="<?= esc(lang('SalesWorkspace.modules'), 'attr') ?>">
            <details class="pos-nav-more"><summary><?= esc(lang('SalesWorkspace.modules')) ?></summary>
                <ul>
                    <?php foreach ($menuGroups as $group => $destinations): ?>
                        <li class="pos-nav-group-title"><?= esc(AppNavigation::groupLabel($group, $isArabic)) ?></li>
                        <?php foreach ($destinations as $moduleId): ?>
                            <li><a href="<?= esc(($special[$moduleId]['href'] ?? site_url($moduleId === 'home' ? '' : $moduleId)), 'attr') ?>"<?= $moduleId === $activeModule ? ' aria-current="page"' : '' ?>><?= esc($special[$moduleId]['label'] ?? $moduleLabel($moduleId)) ?></a></li>
                        <?php endforeach ?>
                    <?php endforeach ?>
                </ul>
            </details>
        </nav>
        <div class="pos-app-user">
            <?= anchor("home/changePassword/{$personId}", esc($name), ['class' => 'modal-dlg', 'data-btn-submit' => lang('Common.submit'), 'aria-label' => lang('Employees.change_password') . ': ' . $name, 'title' => lang('Employees.change_password')]) ?>
            <?php if (!empty($shift['name'])): ?><small title="<?= esc($shift['name'], 'attr') ?>"><?= esc($shift['name']) ?></small><?php endif ?>
        </div>
        <?= form_open('home/logout', ['id' => 'logout_form']) ?>
            <button type="submit" class="btn btn-link" id="logout_button" title="<?= esc(lang('Login.logout'), 'attr') ?>"><span class="glyphicon glyphicon-log-out" aria-hidden="true"></span><span class="sr-only"><?= esc(lang('Login.logout')) ?></span></button>
        <?= form_close() ?>
    </div>
</header>
