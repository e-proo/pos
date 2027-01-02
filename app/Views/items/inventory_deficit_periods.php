<?php
$url = site_url('items/inventoryDeficitPeriods');
$rtl = in_array(explode('-', current_language_code())[0], ['ar', 'ckb', 'fa', 'he', 'ur'], true);
$pageUrl = static fn (int $number): string => $url . '?' . http_build_query(['location' => $location, 'scope' => $scope, 'page' => $number]);
$scopes = ['active' => lang('InventoryDeficit.active'), 'closed' => lang('InventoryDeficit.closed')];
if ($manager) {
    $scopes['alerts'] = lang('InventoryDeficit.alerts');
}
?>
<?= view('partial/header') ?>
<section class="pos-stock-page pos-section-page" dir="<?= $rtl ? 'rtl' : 'ltr' ?>" id="inventory-deficit-periods">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_workspace_styles') ?>
        <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
        <?= view('partial/purchase_section_header', ['sectionKey' => 'negative', 'pageTitle' => lang('InventoryDeficit.periods')]) ?>
    <?php endif ?>
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_breadcrumb', ['crumbs' => [
            ['label' => lang('Module.items'), 'href' => site_url('items')],
            ['label' => lang('NegativeStock.title'), 'href' => site_url('items/negativeStock')],
            ['label' => lang('InventoryDeficit.periods')],
        ]]) ?>
    <?php endif ?>
    <?php if (env('POS_MODERN_UI', 'on') === 'off'): ?><h1><?= esc(lang('InventoryDeficit.periods')) ?></h1><?php endif ?>
    <p>
        <a href="<?= esc(site_url('items/negativeStock'), 'attr') ?>"><?= esc(lang('NegativeStock.title')) ?></a>
        <?php if ($manager): ?>
            · <a href="<?= esc($url . '?scope=alerts', 'attr') ?>"><?= esc(lang('InventoryDeficit.alerts')) ?></a>
        <?php endif; ?>
        <?php if ($admin): ?>
            · <a href="<?= esc(site_url('items/inventoryDeficitSettings'), 'attr') ?>"><?= esc(lang('InventoryDeficit.settings')) ?></a>
        <?php endif; ?>
    </p>
    <form method="get" action="<?= esc($url, 'attr') ?>" class="form-inline pos-stock-filter">
        <label for="deficit-location"><?= esc(lang('Items.stock_location')) ?></label>
        <select id="deficit-location" name="location" class="form-control">
            <option value=""><?= esc(lang('NegativeStock.all_locations')) ?></option>
            <?php foreach ($locations as $id => $name): ?>
                <option value="<?= (int) $id ?>"<?= $location === (int) $id ? ' selected' : '' ?>><?= esc($name) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="deficit-scope"><?= esc(lang('InventoryDeficit.scope')) ?></label>
        <select id="deficit-scope" name="scope" class="form-control">
            <?php foreach ($scopes as $key => $label): ?>
                <option value="<?= esc($key, 'attr') ?>"<?= $scope === $key ? ' selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-default"><?= esc(lang('Common.submit')) ?></button>
    </form>
    <?php if ($rows === []): ?>
        <p class="alert alert-info"><?= esc(lang('InventoryDeficit.empty')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table data-pos-grid="page" data-export-url="<?= esc($url.'?'.http_build_query(['location'=>$location,'scope'=>$scope,'format'=>'pdf-data']),'attr') ?>" role="table" class="table table-striped pos-stock-card-table">
                <thead role="rowgroup"><tr role="row">
                    <th role="columnheader" scope="col"><?= esc(lang('Items.name')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('Items.item_number')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('Items.stock_location')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('InventoryDeficit.started')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('InventoryDeficit.age_minutes')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('InventoryDeficit.ended')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('Items.current_quantity')) ?></th>
                    <?php if ($manager): ?><th role="columnheader" scope="col"><?= esc(lang('InventoryDeficit.alerts')) ?></th><?php endif; ?>
                </tr></thead>
                <tbody role="rowgroup">
                <?php foreach ($rows as $row): ?>
                    <?php $stage = (int) $row['pending_stage']; ?>
                    <tr role="row" data-period="<?= (int) $row['id'] ?>">
                        <td role="cell" class="pos-stock-card-title"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.name')) ?></span><div class="pos-stock-cell-value"><a href="<?= esc(site_url('items/inventoryDeficitPeriod/' . (int) $row['id']), 'attr') ?>"><?= esc($row['name']) ?></a></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.item_number')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['item_number'] ?? '') ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.stock_location')) ?></span><div class="pos-stock-cell-value"><?= esc($row['location_name']) ?></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('InventoryDeficit.started')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['started_at'] ?? lang('InventoryDeficit.unknown_start')) ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('InventoryDeficit.age_minutes')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['age_minutes'] ?? '—') ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('InventoryDeficit.ended')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['closed_at'] ?? '—') ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.current_quantity')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['quantity'] ?? '—') ?></bdi> <?= esc($row['pack_name'] ?: lang('Items.default_pack_name')) ?></div></td>
                        <?php if ($manager): ?>
                            <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('InventoryDeficit.alerts')) ?></span><div class="pos-stock-cell-value">
                            <?php if ($stage > 0): ?>
                                <?= form_open('items/inventoryDeficitAck/' . (int) $row['id']) ?>
                                <input type="hidden" name="stage" value="<?= $stage ?>">
                                <span><?= esc(lang($stage === 2 ? 'InventoryDeficit.escalated' : 'InventoryDeficit.due')) ?></span>
                                <button type="submit" class="btn btn-default btn-sm"><?= esc(lang('InventoryDeficit.acknowledge')) ?></button>
                                <?= form_close() ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                            </div></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($page > 1): ?><a rel="prev" href="<?= esc($pageUrl($page - 1), 'attr') ?>"><?= esc(lang('NegativeStock.previous')) ?></a><?php endif; ?>
    <?php if ($hasNext): ?><a rel="next" href="<?= esc($pageUrl($page + 1), 'attr') ?>"><?= esc(lang('NegativeStock.next')) ?></a><?php endif; ?>
</section>
<?= view('partial/footer') ?>
