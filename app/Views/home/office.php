<?php
/**
 * @var array $allowed_modules
 */
?>

<?= view('partial/header') ?>

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>

<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?= view('partial/pos_module_grid', ['heading' => lang('Module.office'), 'allowed_modules' => $allowed_modules,
        'extraCards' => $canManagePricing ? [[
            'path' => 'office/pricing-settings', 'label' => lang('FxRetail.settings'),
            'description' => lang('FxRetail.office_hint'),
        ]] : []]) ?>
<?php else: ?>
<h3 class="text-center"><?= lang('Common.welcome_message') ?></h3>

<div id="office_module_list">
    <?php foreach ($allowed_modules as $module) { ?>
        <div class="module_item" title="<?= lang("Module.$module->module_id" . '_desc') ?>">
            <a href="<?= base_url($module->module_id) ?>">
                <?php if (pluginContentExists("module_icon_$module->module_id")): ?>
                    <?= pluginContent("module_icon_$module->module_id") ?>
                <?php else: ?>
                    <img src="<?= base_url("images/menubar/$module->module_id.svg") ?>" style="border-width: 0; height: 64px; max-width: 64px;" alt="Menubar Image">
                <?php endif; ?>
            </a>
            <a href="<?= base_url($module->module_id) ?>"><?= lang("Module.$module->module_id") ?></a>
        </div>
    <?php } ?>
    <?php if ($canManagePricing): ?>
        <div class="module_item">
            <?= anchor('office/pricing-settings', esc(lang('FxRetail.settings'))) ?>
        </div>
    <?php endif ?>
</div>

<?php endif; ?>

<?= view('partial/footer') ?>
