<?php
/**
 * @var array $permissionGroups
 * @var bool  $permissionChangesDisabled
 * @var bool  $hasExistingGrants
 * @var int   $employee_id
 */
$menuOptions = [
    'home'   => lang('EmployeePermissions.menu_home'),
    'office' => lang('EmployeePermissions.menu_office'),
    'both'   => lang('EmployeePermissions.menu_both'),
];
?>
<section class="employee-permissions" id="permission_list" aria-labelledby="permission-heading" data-required="<?= (!$permissionChangesDisabled && ($hasExistingGrants || $employee_id === NEW_ENTRY)) ? '1' : '0' ?>">
    <?= form_hidden('module_validation', '1') ?>
    <div class="pos-form-pane-heading ep-intro">
        <div>
            <h3 id="permission-heading"><?= esc(lang('EmployeePermissions.title')) ?></h3>
            <p><?= esc(lang('EmployeePermissions.intro')) ?></p>
        </div>
        <div class="ep-total" role="status" aria-live="polite">
            <strong data-ep-total>0</strong>
            <span><?= esc(lang('EmployeePermissions.summary')) ?></span>
        </div>
    </div>
    <?php if ($permissionChangesDisabled): ?>
        <p class="ep-notice" role="status"><?= esc(lang('EmployeePermissions.read_only')) ?></p>
    <?php endif ?>
    <div class="ep-toolbar">
        <label class="ep-search">
            <span><?= esc(lang('EmployeePermissions.search')) ?></span>
            <input class="form-control" type="search" data-ep-search placeholder="<?= esc(lang('EmployeePermissions.search_placeholder'), 'attr') ?>">
        </label>
        <label class="ep-filter">
            <input type="checkbox" data-ep-selected-only>
            <span><?= esc(lang('EmployeePermissions.selected_only')) ?></span>
        </label>
    </div>
    <p class="ep-hint"><?= esc(lang('EmployeePermissions.disable_note')) ?></p>
    <?php foreach ($permissionGroups as $group => $modules): ?>
        <details class="ep-group" data-ep-group<?= $group === 'sales' && $employee_id === NEW_ENTRY ? ' open' : '' ?>>
            <summary class="ep-group-summary">
                <span class="ep-group-copy">
                    <strong><?= esc(lang('EmployeePermissions.' . $group)) ?></strong>
                    <span><?= esc(lang('EmployeePermissions.' . $group . '_description')) ?></span>
                </span>
                <span class="ep-count" data-ep-group-count title="<?= esc(lang('EmployeePermissions.group_count'), 'attr') ?>">0 / <?= count($modules) ?></span>
            </summary>
            <div class="ep-group-body">
                <?php foreach ($modules as $module): ?>
                    <?php
                    $moduleId     = $module->module_id;
                    $moduleLocked = $permissionChangesDisabled || !$module->assignable || $module->required;
                    $menuLocked   = $permissionChangesDisabled || !$module->assignable;
                    $options      = $menuOptions;
                    if (!array_key_exists($module->menu_group, $options)) {
                        $options[$module->menu_group] = esc($module->menu_group);
                    }
                    ?>
                    <article class="ep-card" data-ep-card>
                        <label class="ep-module">
                            <?= form_checkbox([
                                'name'            => 'grant_' . $moduleId,
                                'value'           => $moduleId,
                                'checked'         => $module->grant,
                                'class'           => 'ep-module-toggle',
                                'data-ep-managed' => '1',
                            ] + ($moduleLocked ? ['disabled' => 'disabled'] : [])) ?>
                            <?php if ($moduleLocked && $module->grant): ?>
                                <?= form_hidden('grant_' . $moduleId, $moduleId) ?>
                            <?php endif ?>
                            <span class="ep-module-copy">
                                <strong><?= esc($module->label) ?></strong>
                                <?php if ($module->description !== ''): ?>
                                    <span><?= esc($module->description) ?></span>
                                <?php endif ?>
                                <span class="ep-lock" data-ep-orphan-summary hidden><?= esc(lang('EmployeePermissions.orphan_summary')) ?></span>
                                <?php if ($module->sensitive): ?>
                                    <span class="ep-sensitive"><?= esc(lang('EmployeePermissions.sensitive')) ?></span>
                                <?php endif ?>
                                <?php if (!$module->assignable): ?>
                                    <span class="ep-lock"><?= esc(lang('EmployeePermissions.limited')) ?></span>
                                <?php elseif ($module->required): ?>
                                    <span class="ep-lock"><?= esc(lang('EmployeePermissions.locked')) ?></span>
                                <?php endif ?>
                            </span>
                            <span class="ep-status" data-ep-status data-on="<?= esc(lang('EmployeePermissions.selected'), 'attr') ?>" data-off="<?= esc(lang('EmployeePermissions.not_selected'), 'attr') ?>"><?= esc(lang($module->grant ? 'EmployeePermissions.selected' : 'EmployeePermissions.not_selected')) ?></span>
                        </label>
                        <details class="ep-details" data-ep-details>
                            <summary>
                                <span><?= esc(lang('EmployeePermissions.details')) ?></span>
                                <?php if ($module->subpermissions !== []): ?>
                                    <span class="ep-count" data-ep-child-count>0 / <?= count($module->subpermissions) ?></span>
                                <?php endif ?>
                            </summary>
                            <div class="ep-details-body">
                                <label class="ep-menu">
                                    <span><?= esc(lang('EmployeePermissions.menu')) ?></span>
                                    <?= form_dropdown('menu_group_' . $moduleId, $options, $module->menu_group, ['class' => 'form-control'] + ($menuLocked ? ['disabled' => 'disabled'] : [])) ?>
                                    <small><?= esc(lang('EmployeePermissions.menu_note')) ?></small>
                                </label>
                                <?php if ($menuLocked && $module->grant): ?>
                                    <?= form_hidden('menu_group_' . $moduleId, $module->menu_group) ?>
                                <?php endif ?>
                                <?php if ($module->subpermissions !== []): ?>
                                    <p class="ep-hint"><?= esc(lang('EmployeePermissions.sub_note')) ?></p>
                                    <p class="ep-notice" data-ep-no-specific hidden><?= esc(lang('EmployeePermissions.no_specific_access')) ?></p>
                                    <p class="ep-notice" data-ep-orphan hidden><?= esc(lang('EmployeePermissions.orphan')) ?></p>
                                    <?php foreach ($module->subpermissions as $permission): ?>
                                        <?php $permissionLocked = $permissionChangesDisabled || !$permission->assignable; ?>
                                        <label class="ep-child">
                                            <?= form_checkbox([
                                                'name'            => 'grant_' . $permission->permission_id,
                                                'value'           => $permission->permission_id,
                                                'checked'         => $permission->grant,
                                                'class'           => 'ep-child-toggle',
                                                'data-ep-managed' => '1',
                                                'data-ep-fixed'   => $permissionLocked ? '1' : '0',
                                            ] + ($permissionLocked ? ['disabled' => 'disabled'] : [])) ?>
                                            <?php if ($permissionLocked && $permission->grant): ?>
                                                <?= form_hidden('grant_' . $permission->permission_id, $permission->permission_id) ?>
                                            <?php endif ?>
                                            <?= form_hidden('menu_group_' . $permission->permission_id, $permission->menu_group) ?>
                                            <span>
                                                <?= esc($permission->label) ?>
                                                <?php if ($permission->sensitive): ?>
                                                    <small class="ep-sensitive"><?= esc(lang('EmployeePermissions.sensitive')) ?></small>
                                                <?php endif ?>
                                                <?php if (!$permission->assignable): ?>
                                                    <small class="ep-lock"><?= esc(lang('EmployeePermissions.limited')) ?></small>
                                                <?php endif ?>
                                            </span>
                                        </label>
                                    <?php endforeach ?>
                                <?php endif ?>
                            </div>
                        </details>
                    </article>
                <?php endforeach ?>
            </div>
        </details>
    <?php endforeach ?>
    <p class="ep-notice" data-ep-empty hidden><?= esc(lang('EmployeePermissions.search_empty')) ?></p>
    <p class="ep-error" role="alert" data-ep-error hidden><?= esc(lang('EmployeePermissions.min_one')) ?></p>
</section>
