<?= view('partial/header') ?>
<main class="container">
    <h1><?= esc(lang('InventoryPolicy.title')) ?></h1>
    <p><?= esc(lang('InventoryPolicy.explanation')) ?></p>
    <?= form_open('config/inventoryPolicy', ['id' => 'inventory-policy']) ?>
        <fieldset>
            <legend><?= esc(lang('InventoryPolicy.title')) ?></legend>
            <?php foreach ($modes as $option): ?>
                <p><label>
                    <input type="radio" name="mode" value="<?= esc($option, 'attr') ?>" <?= $option === $mode ? 'checked' : '' ?>>
                    <?= esc(lang('InventoryPolicy.' . $option)) ?>
                </label></p>
            <?php endforeach; ?>
        </fieldset>
        <button type="submit" class="btn btn-primary"><?= esc(lang('Common.submit')) ?></button>
        <a href="<?= esc(site_url('config'), 'attr') ?>"><?= esc(lang('Common.close')) ?></a>
    <?= form_close() ?>
    <p><a href="<?= esc(site_url('config/inventoryRules'), 'attr') ?>"><?= esc(lang('InventoryScoped.title')) ?></a></p>
    <p><a href="<?= esc(site_url('inventorycosting'), 'attr') ?>"><?= esc(lang('InventoryCosting.title')) ?></a></p>
</main>
<?= view('partial/footer') ?>
