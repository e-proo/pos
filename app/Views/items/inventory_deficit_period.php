<?php
$rtl = in_array(explode('-', current_language_code())[0], ['ar', 'ckb', 'fa', 'he', 'ur'], true);
$url = site_url('items/inventoryDeficitPeriod/' . (int) $period['id']);
$actor = static fn (array $row, string $field): string => trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: '#' . (int) $row[$field];
?>
<?= view('partial/header') ?>
<section class="pos-stock-page pos-section-page" dir="<?= $rtl ? 'rtl' : 'ltr' ?>" id="inventory-deficit-period">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_workspace_styles') ?>
        <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
        <?= view('partial/purchase_section_header', ['sectionKey' => 'negative', 'pageTitle' => $period['name'] . ' · ' . $period['location_name']]) ?>
    <?php endif ?>
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_breadcrumb', ['crumbs' => [
            ['label' => lang('Module.items'), 'href' => site_url('items')],
            ['label' => lang('InventoryDeficit.periods'), 'href' => site_url('items/inventoryDeficitPeriods') . '?location=' . (int) $period['location_id']],
            ['label' => $period['name']],
        ]]) ?>
    <?php endif ?>
    <?php if (env('POS_MODERN_UI', 'on') === 'off'): ?><h1><?= esc($period['name']) ?> · <?= esc($period['location_name']) ?></h1><?php endif ?>
    <p>
        <a href="<?= esc(site_url('items/inventoryDeficitPeriods') . '?location=' . (int) $period['location_id'], 'attr') ?>"><?= esc(lang('InventoryDeficit.periods')) ?></a>
        · <a href="<?= esc(site_url('items/negativeStockHistory/' . (int) $period['item_id'] . '/' . (int) $period['location_id']), 'attr') ?>"><?= esc(lang('NegativeStock.history')) ?></a>
    </p>
    <dl>
        <dt><?= esc(lang('InventoryDeficit.started')) ?></dt>
        <dd><bdi><?= esc($period['started_at'] ?? lang('InventoryDeficit.unknown_start')) ?></bdi></dd>
        <?php if ($period['started_at'] === null): ?>
            <dt><?= esc(lang('InventoryDeficit.discovered')) ?></dt>
            <dd><bdi><?= esc($period['discovered_at']) ?></bdi></dd>
        <?php endif; ?>
        <dt><?= esc(lang('InventoryDeficit.age_minutes')) ?></dt><dd><bdi><?= esc($period['age_minutes'] ?? '—') ?></bdi></dd>
        <dt><?= esc(lang('InventoryDeficit.ended')) ?></dt><dd><bdi><?= esc($period['closed_at'] ?? '—') ?></bdi></dd>
        <?php if ($period['closed_at'] !== null && $period['closing_quantity'] === null): ?>
            <dt><?= esc(lang('InventoryDeficit.closure')) ?></dt><dd><?= esc(lang('InventoryDeficit.removed')) ?></dd>
        <?php endif; ?>
    </dl>
    <h2><?= esc(lang('InventoryDeficit.latest_ledger')) ?></h2>
    <dl>
        <?php foreach (['in' => 'last_in', 'out' => 'last_out'] as $direction => $key): ?>
            <dt><?= esc(lang('NegativeStock.' . $key)) ?></dt>
            <dd>
                <?php if ($row = $movements[$direction]): ?>
                    <bdi><?= esc($row['trans_date']) ?></bdi>
                    · <bdi><?= esc($row['trans_inventory']) ?></bdi>
                    · <?= esc($actor($row, 'trans_user')) ?> · <?= esc($row['trans_comment']) ?>
                <?php else: ?>
                    —
                <?php endif; ?>
            </dd>
        <?php endforeach; ?>
    </dl>
    <?php if ($manager): ?>
        <h2><?= esc(lang('InventoryDeficit.followup')) ?></h2>
        <?= form_open('items/inventoryDeficitNote/' . (int) $period['id']) ?>
        <label for="deficit-reason"><?= esc(lang('InventoryDeficit.reason')) ?></label>
        <input id="deficit-reason" class="form-control" name="reason" maxlength="120" required>
        <label for="deficit-note"><?= esc(lang('InventoryDeficit.note')) ?></label>
        <textarea id="deficit-note" class="form-control" name="note" maxlength="1000"></textarea>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Common.submit')) ?></button>
        <?= form_close() ?>
        <?php foreach ($notes as $note): ?>
            <p><strong><?= esc($note['reason']) ?></strong> · <?= esc($actor($note, 'employee_id')) ?> · <bdi><?= esc($note['recorded_at']) ?></bdi></p>
            <?php if ($note['note'] !== ''): ?><p><?= nl2br(esc($note['note'])) ?></p><?php endif; ?>
        <?php endforeach; ?>
        <?php if ($page > 1): ?><a rel="prev" href="<?= esc($url . '?page=' . ($page - 1), 'attr') ?>"><?= esc(lang('NegativeStock.previous')) ?></a><?php endif; ?>
        <?php if ($hasNext): ?><a rel="next" href="<?= esc($url . '?page=' . ($page + 1), 'attr') ?>"><?= esc(lang('NegativeStock.next')) ?></a><?php endif; ?>
        <h2><?= esc(lang('InventoryDeficit.acknowledged')) ?></h2>
        <ul>
            <?php foreach ($acks as $ack): ?>
                <li><?= esc(lang((int) $ack['stage'] === 2 ? 'InventoryDeficit.escalated' : 'InventoryDeficit.due')) ?>
                    · <?= esc($actor($ack, 'employee_id')) ?> · <bdi><?= esc($ack['acknowledged_at']) ?></bdi></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<?= view('partial/footer') ?>
