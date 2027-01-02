<?php $rtl = in_array(explode('-', current_language_code())[0], ['ar', 'ckb', 'fa', 'he', 'ur'], true); ?>
<?= view('partial/header') ?>
<div class="pos-stock-page pos-section-page">
<section dir="<?= $rtl ? 'rtl' : 'ltr' ?>" id="inventory-deficit-settings">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_workspace_styles') ?>
        <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
        <?= view('partial/purchase_section_header', ['sectionKey' => 'negative', 'pageTitle' => lang('InventoryDeficit.settings')]) ?>
    <?php endif ?>
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_breadcrumb', ['crumbs' => [
            ['label' => lang('Module.items'), 'href' => site_url('items')],
            ['label' => lang('InventoryDeficit.periods'), 'href' => site_url('items/inventoryDeficitPeriods')],
            ['label' => lang('InventoryDeficit.settings')],
        ]]) ?>
    <?php endif ?>
    <?php if (env('POS_MODERN_UI', 'on') === 'off'): ?><h1><?= esc(lang('InventoryDeficit.settings')) ?></h1><?php endif ?>
    <p><a href="<?= esc(site_url('items/inventoryDeficitPeriods') . '?scope=alerts', 'attr') ?>"><?= esc(lang('InventoryDeficit.alerts')) ?></a></p>
    <p><?= esc(lang('InventoryDeficit.settings_hint')) ?></p>
    <?= form_open('items/inventoryDeficitSettings') ?>
    <input type="hidden" name="revision" value="<?= (int) $settings['revision'] ?>">
    <label for="deficit-due-minutes"><?= esc(lang('InventoryDeficit.due_minutes')) ?></label>
    <input class="form-control" id="deficit-due-minutes" type="number" name="due_minutes" min="0" max="525600" value="<?= (int) $settings['due_minutes'] ?>" required>
    <label for="deficit-escalation-minutes"><?= esc(lang('InventoryDeficit.escalation_minutes')) ?></label>
    <input class="form-control" id="deficit-escalation-minutes" type="number" name="escalation_minutes" min="0" max="525600" value="<?= (int) $settings['escalation_minutes'] ?>" required>
    <button class="btn btn-primary" type="submit"><?= esc(lang('Common.submit')) ?></button>
    <?= form_close() ?>
    <h2><?= esc(lang('InventoryDeficit.settings_audit')) ?></h2>
    <ul>
        <?php foreach ($audit as $change): ?>
            <?php $actor = trim(($change['first_name'] ?? '') . ' ' . ($change['last_name'] ?? '')) ?: '#' . (int) $change['employee_id']; ?>
            <li><bdi><?= esc($change['recorded_at']) ?></bdi> · <?= esc($actor) ?> ·
                <bdi><?= (int) $change['old_due_minutes'] ?> / <?= (int) $change['old_escalation_minutes'] ?>
                    → <?= (int) $change['due_minutes'] ?> / <?= (int) $change['escalation_minutes'] ?></bdi></li>
        <?php endforeach; ?>
    </ul>
</section>
</div>
<?= view('partial/footer') ?>
