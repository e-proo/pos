<?php $t = static fn(string $name): string => esc(lang('FxRetail.' . $name)); ?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace pos-workspace" aria-labelledby="fx-office-title">
<?= view('receivings/workspace_heading', ['headingId' => 'fx-office-title',
    'heading' => $t('settings'), 'backPath' => 'office', 'backLabel' => esc(lang('Module.office'))]) ?>
<?php if ($saved): ?><p class="alert alert-success" role="status"><?= $t('saved') ?></p><?php endif ?>
<?php if ($error): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>
<div class="recv-fx-config pw-fields">
<section class="pos-stock-module pw-panel recv-fx-settings" aria-label="<?= $t('settings') ?>">
    <header class="recv-fx-intro">
        <p><?= $t('settings_help') ?></p>
    </header>
    <?= form_open('office/pricing-settings', ['class' => 'recv-fx-settings-form', 'id' => 'fx-settings-form']) ?>
        <div class="recv-fx-settings-fields">
            <div class="recv-fx-field">
                <label for="fx-step"><?= $t('step') ?></label>
                <select name="step" class="form-control" id="fx-step">
                    <?php foreach ([100, 10] as $step): ?>
                        <option value="<?= $step ?>" <?= (int)$settings['rounding_step'] === $step ? 'selected' : '' ?>><?= $step ?> YER</option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="recv-fx-field">
                <label for="fx-enable"><?= $t('enabled') ?></label>
                <select name="enabled" class="form-control" id="fx-enable">
                    <option value="1" <?= $settings['enabled'] ? 'selected' : '' ?>><?= $t('on') ?></option>
                    <option value="0" <?= !$settings['enabled'] ? 'selected' : '' ?>><?= $t('off') ?></option>
                </select>
            </div>
            <button class="btn btn-primary pw-btn" type="submit"><?= $t('save_settings') ?></button>
        </div>
    <?= form_close() ?>
</section>

</div>
</section>
<?= view('partial/footer') ?>
