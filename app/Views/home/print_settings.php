<?php
use App\Libraries\PrintFontPolicy;
$t = static fn (string $key): string => esc(PrintFontPolicy::label($key));
?>
<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<?php foreach (PrintFontPolicy::OPTIONS as $key => $name): ?>
    <?php if ($key !== $selected): ?><script src="<?= esc(base_url('js/print-fonts/' . $key . '.js'), 'attr') ?>" defer></script><?php endif ?>
<?php endforeach ?>
<section class="pos-workspace print-font-settings" aria-labelledby="print-setting-title">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_section_header', ['sectionId' => 'office', 'sectionTitle' => lang('Module.office'), 'pageTitle' => PrintFontPolicy::label('title'), 'headingId' => 'print-setting-title',
            'description'                                   => PrintFontPolicy::label('hint'), 'crumbs' => [['label' => lang('Module.office'), 'href' => site_url('office')], ['label' => PrintFontPolicy::label('title')]]]) ?>
    <?php else: ?>
    <header class="pw-head">
        <div><h1 id="print-setting-title"><?= $t('title') ?></h1><p><?= $t('hint') ?></p></div>
        <a class="pw-btn pw-secondary" href="<?= esc(site_url('office'), 'attr') ?>"><?= esc(lang('Module.office')) ?></a>
    </header>
    <?php endif ?>
    <?php if ($saved): ?><p class="alert alert-success" role="status"><?= $t('saved') ?></p><?php endif ?>
    <?php if ($error): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>
    <?= form_open('office/print-settings', ['id' => 'print-font-form', 'class' => 'pw-panel']) ?>
        <fieldset>
            <legend><?= $t('font') ?></legend>
            <div class="print-font-options">
                <?php foreach (PrintFontPolicy::OPTIONS as $key => $name): ?>
                    <label class="print-font-option">
                        <span class="print-font-option-label">
                            <input type="radio" name="print_font" value="<?= esc($key, 'attr') ?>" <?= $key === $selected ? 'checked' : '' ?> required>
                            <bdi><?= esc($name) ?></bdi>
                            <?php if ($key === PrintFontPolicy::DEFAULT): ?><small><?= $t('default') ?></small><?php endif ?>
                        </span>
                        <span class="print-font-example" data-font-example="<?= esc($key, 'attr') ?>">
                            <strong><?= $t('preview') ?></strong>
                            <span><?= $t('preview_customer') ?></span>
                            <span class="print-font-balance"><span><?= $t('preview_balance') ?></span><bdi dir="ltr">4,600.00</bdi></span>
                        </span>
                    </label>
                <?php endforeach ?>
            </div>
        </fieldset>
        <div class="pw-actions"><button type="submit" class="pw-btn"><?= $t('save') ?></button></div>
    <?= form_close() ?>
</section>
<?= view('partial/footer') ?>
