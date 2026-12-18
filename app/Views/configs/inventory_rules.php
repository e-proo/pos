<?= view('partial/header') ?>
<main class="container" id="inventory-scoped-rules">
    <h1><?= esc(lang('InventoryScoped.title')) ?></h1>
    <p><?= esc(lang('InventoryScoped.explanation')) ?></p>
    <form method="get" action="<?= esc(site_url('config/inventoryRules'), 'attr') ?>" class="form-inline">
        <label for="inventory_rule_scope"><?= esc(lang('InventoryScoped.scope')) ?></label>
        <select class="form-control" id="inventory_rule_scope" name="scope">
            <?php foreach (['item', 'category'] as $option) { ?>
                <option value="<?= esc($option, 'attr') ?>"<?= $option === $scope ? ' selected' : '' ?>>
                    <?= esc(lang('InventoryScoped.' . $option)) ?>
                </option>
            <?php } ?>
        </select>
        <label for="inventory_rule_target"><?= esc(lang('InventoryScoped.target')) ?></label>
        <input class="form-control" id="inventory_rule_target" name="target" maxlength="255" value="<?= esc($input, 'attr') ?>" required>
        <button class="btn btn-default" type="submit"><?= esc(lang('Common.search')) ?></button>
    </form>
    <?php if ($target === null && $input !== '') { ?>
        <p role="status"><?= esc(lang('InventoryScoped.invalid_rule')) ?></p>
    <?php } ?>
    <?php if ($target !== null) { ?>
        <h2><?= esc($item?->name ?? $target) ?></h2>
        <?php if ($effective !== null) { ?>
            <p id="effective_stock_policy"><?= esc(lang('InventoryScoped.effective', [
                'mode' => lang('InventoryPolicy.' . $effective['mode']),
                'source' => lang('InventoryScoped.' . $effective['source']),
            ])) ?></p>
        <?php } ?>
        <?= form_open('config/inventoryRules', ['id' => 'inventory-rule-settings']) ?>
        <?= form_hidden(['scope' => $scope, 'target' => $target]) ?>
        <div class="form-group">
            <label for="inventory_setting_mode"><?= esc(lang('InventoryPolicy.title')) ?></label>
            <select class="form-control" id="inventory_setting_mode" name="mode">
                <?php foreach ($modes as $option) { ?>
                    <option value="<?= esc($option, 'attr') ?>"<?= $option === $settings['mode'] ? ' selected' : '' ?>>
                        <?= esc($option === 'inherit' ? lang('InventoryScoped.inherit') : lang('InventoryPolicy.' . $option)) ?>
                    </option>
                <?php } ?>
            </select>
        </div>
        <?php if ($scope === 'item') { ?>
            <div class="form-group">
                <label for="inventory_max_deficit"><?= esc(lang('InventoryScoped.limit')) ?></label>
                <input class="form-control" id="inventory_max_deficit" name="max_deficit" maxlength="16"
                       inputmode="decimal" value="<?= esc($settings['max_deficit'] ?? '', 'attr') ?>">
                <small><?= esc(lang('InventoryScoped.limit_help')) ?></small>
            </div>
        <?php } ?>
        <button type="submit" class="btn btn-primary"><?= esc(lang('Common.submit')) ?></button>
        <?= form_close() ?>
    <?php } ?>
    <p><a href="<?= esc(site_url('config/inventoryPolicy'), 'attr') ?>"><?= esc(lang('InventoryPolicy.title')) ?></a></p>
</main>
<?= view('partial/footer') ?>
