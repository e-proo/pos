<?php

use App\Models\Employee;

/** @var iterable $allowed_modules */
/** @var string $activeModule */
/** @var int $personId */
$isArabic       = str_starts_with(current_language_code(), 'ar');
$navigation     = $isArabic ? 'أقسام النظام' : 'Modules';
$primaryModules = ['sales', 'customers', 'items', 'receivings'];
$quickModules   = $allowed_modules;
$cashDrawerLink = model(Employee::class)->has_module_grant('sales', $personId)
    && !in_array('cashups', array_column((array) $allowed_modules, 'module_id'), true);
if ($quickModules === []) {
    // A cashier can have operational grants without access to the Office hub.
    // Keep the configured menu unchanged and offer only authorized quick links.
    $employee = model(Employee::class);

    foreach ($primaryModules as $moduleId) {
        if ($employee->has_module_grant($moduleId, $personId)) {
            $quickModules[] = (object) ['module_id' => $moduleId];
        }
    }
}
?>
<?php if (!empty($compactSalesNavigation)): ?>
<nav class="pos-sales-menu" aria-label="<?= esc($navigation, 'attr') ?>">
    <details class="pos-nav-more"><summary><?= esc(lang('SalesWorkspace.modules')) ?></summary><ul>
        <li><?= anchor(site_url(), esc(lang('Module.home'))) ?></li>
        <?php foreach ($allowed_modules !== [] ? $allowed_modules : $quickModules as $module): ?>
            <li><a href="<?= esc(site_url($module->module_id), 'attr') ?>"<?= $module->module_id === $activeModule ? ' aria-current="page"' : '' ?>><?= esc(lang('Module.' . $module->module_id)) ?></a></li>
        <?php endforeach ?>
        <?php if ($cashDrawerLink): ?><li><?= anchor('cash_drawers', esc(lang('CashDrawers.title'))) ?></li><?php endif ?>
    </ul></details>
</nav>
<?php else: ?>
<nav class="pos-nav" aria-label="<?= esc($navigation, 'attr') ?>">
    <div class="container pos-nav-inner">
        <a class="pos-nav-home" href="<?= esc(site_url(), 'attr') ?>"<?= $activeModule === 'home' ? ' aria-current="page"' : '' ?>>
            <span aria-hidden="true" class="pos-mark">▦</span>
            <span><?= esc(lang('Module.home')) ?></span>
        </a>
        <div class="pos-nav-quick">
            <?php foreach ($quickModules as $module): ?>
                <?php if (in_array($module->module_id, $primaryModules, true)): ?>
                    <a href="<?= esc(site_url($module->module_id), 'attr') ?>"<?= $module->module_id === $activeModule ? ' aria-current="page"' : '' ?>>
                        <?= esc(lang('Module.' . $module->module_id)) ?>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php if ($allowed_modules !== [] || $cashDrawerLink): ?>
        <details class="pos-nav-more">
            <summary><?= $isArabic ? 'كل الأقسام' : 'All modules' ?></summary>
            <ul>
                <?php foreach ($allowed_modules as $module): ?>
                    <li>
                        <a href="<?= esc(site_url($module->module_id), 'attr') ?>"<?= $module->module_id === $activeModule ? ' aria-current="page"' : '' ?>>
                            <?= esc(lang('Module.' . $module->module_id)) ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            <?php if ($cashDrawerLink): ?><li><?= anchor('cash_drawers', esc(lang('CashDrawers.title'))) ?></li><?php endif ?>
            </ul>
        </details>
        <?php endif; ?>
    </div>
</nav>

<?php endif ?>
