<?php $t = static fn (string $key): string => esc(lang('SalesCheckout.' . $key)); ?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace" aria-labelledby="tender-settings-title">
    <?= view('receivings/workspace_heading', [
        'headingId' => 'tender-settings-title', 'heading' => $t('tender_settings'),
        'intro' => $t('tender_settings_help'), 'backPath' => 'office', 'backLabel' => esc(lang('Module.office')),
    ]) ?>
    <?php if ($saved): ?><p class="alert alert-success" role="status"><?= $t('tender_saved') ?></p><?php endif ?>
    <?php if ($error): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>

    <section class="pos-stock-module recv-fx-settings">
        <h2 class="h4"><?= $t('tender_optional') ?></h2>
        <?= form_open('office/payment-methods', ['id' => 'sale-tender-settings', 'class' => 'recv-fx-settings-form']) ?>
        <div class="recv-fx-settings-fields">
            <?php foreach (['bank' => [$t('bank_transfer'), $bankEnabled], 'check' => [esc(lang('Sales.check')), $checkEnabled]] as $method => [$label, $enabled]): ?>
                <div class="recv-fx-field">
                    <label for="sale-tender-<?= esc($method, 'attr') ?>"><?= $label ?></label>
                    <select id="sale-tender-<?= esc($method, 'attr') ?>" name="<?= esc($method, 'attr') ?>" class="form-control">
                        <option value="1"<?= $enabled ? ' selected' : '' ?>><?= $t('tender_enabled') ?></option>
                        <option value="0"<?= !$enabled ? ' selected' : '' ?>><?= $t('tender_disabled') ?></option>
                    </select>
                </div>
            <?php endforeach ?>
            <button type="submit" class="btn btn-primary"><?= $t('tender_save') ?></button>
        </div>
        <?= form_close() ?>
    </section>
</section>
<?= view('partial/footer') ?>
