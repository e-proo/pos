<?php /** @var iterable $allowed_modules @var string $heading */ ?>
<?php $isArabic = str_starts_with(current_language_code(), 'ar'); ?>
<section class="pos-home" aria-labelledby="pos-home-title">
    <?= view('partial/pos_section_header', [
        'sectionId' => $heading === lang('Module.office') ? 'office' : 'home', 'sectionTitle' => $heading,
        'pageTitle' => $isArabic ? 'اختر القسم الذي تريد العمل عليه.' : 'Choose a module to get started.',
        'headingId' => 'pos-home-title',
    ]) ?>
    <div class="pos-home-grid">
        <?php foreach ($allowed_modules as $module): ?>
            <a class="pos-module-card" href="<?= esc(site_url($module->module_id), 'attr') ?>">
                <span class="pos-module-icon" aria-hidden="true">
                    <?php if (pluginContentExists("module_icon_$module->module_id")): ?>
                        <?= pluginContent("module_icon_$module->module_id") ?>
                    <?php else: ?>
                        <img src="<?= esc(base_url("images/menubar/$module->module_id.svg"), 'attr') ?>" alt="" width="30" height="30">
                    <?php endif; ?>
                </span>
                <span class="pos-module-copy">
                    <strong><?= esc(lang('Module.' . $module->module_id)) ?></strong>
                    <small><?= esc(lang('Module.' . $module->module_id . '_desc')) ?></small>
                </span>
            </a>
        <?php endforeach; ?>
        <?php foreach ($extraCards ?? [] as $card): ?>
            <a class="pos-module-card" href="<?= esc(site_url($card['path']), 'attr') ?>">
                <span class="pos-module-icon" aria-hidden="true">
                    <span class="glyphicon glyphicon-cog"></span>
                </span>
                <span class="pos-module-copy">
                    <strong><?= esc($card['label']) ?></strong>
                    <small><?= esc($card['description']) ?></small>
                </span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
