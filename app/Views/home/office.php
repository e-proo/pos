<?php
/**
 * @var array $allowed_modules
 */
?>

<?php
$extraCards = [];
if ($canManagePricing) {
    $extraCards[] = [
        'path' => 'office/pricing-settings', 'label' => lang('FxRetail.settings'),
        'description' => lang('FxRetail.office_hint'),
    ];
}
if ($canManageSaleTenders) {
    $extraCards[] = [
        'path' => 'office/print-settings', 'label' => \App\Libraries\PrintFontPolicy::label('title'),
        'description' => \App\Libraries\PrintFontPolicy::label('hint'),
    ];
    $extraCards[] = [
        'path' => 'office/payment-methods', 'label' => lang('SalesCheckout.tender_settings'),
        'description' => lang('SalesCheckout.tender_settings_help'),
    ];
}
?>
<?= view('partial/header') ?>

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>

<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?= view('partial/pos_module_grid', ['heading' => lang('Module.office'), 'allowed_modules' => $allowed_modules,
        'extraCards' => $extraCards]) ?>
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
    <?php foreach ($extraCards as $card): ?>
        <div class="module_item">
            <?= anchor($card['path'], esc($card['label'])) ?>
        </div>
    <?php endforeach ?>
</div>

<?php endif; ?>

<?= view('partial/footer') ?>
