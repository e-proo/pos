<?php
$rtl = in_array(explode('-', current_language_code())[0], ['ar', 'ckb', 'fa', 'he', 'ur'], true);
$url = site_url('items/negativeStock');
$pageUrl = static fn (int $number): string => $url . '?' . http_build_query(['location' => $location, 'page' => $number]);
?>

<?= view('partial/header') ?>
<section class="pos-stock-page pos-section-page" dir="<?= $rtl ? 'rtl' : 'ltr' ?>" id="negative-stock-report">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_workspace_styles') ?>
        <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
        <?= view('partial/purchase_section_header', ['sectionKey' => 'negative', 'headingId' => 'negative-section-title']) ?>
    <?php else: ?><h1><?= esc(lang('NegativeStock.title')) ?></h1><p><a href="<?= esc(site_url('items'), 'attr') ?>"><?= esc(lang('Items.inventory')) ?></a></p><?php endif ?>
    <p><a class="btn btn-default" href="<?= esc(site_url('items/inventoryDeficitPeriods'), 'attr') ?>"><?= esc(lang('InventoryDeficit.periods')) ?></a></p>
    <form method="get" action="<?= esc($url, 'attr') ?>" class="form-inline pos-stock-filter">
        <label for="negative-stock-location"><?= esc(lang('Items.stock_location')) ?></label>
        <select id="negative-stock-location" name="location" class="form-control">
            <option value=""><?= esc(lang('NegativeStock.all_locations')) ?></option>
            <?php foreach ($locations as $id => $name): ?>
                <option value="<?= (int) $id ?>"<?= $location === (int) $id ? ' selected' : '' ?>><?= esc($name) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-default"><?= esc(lang('Common.submit')) ?></button>
    </form>
    <?php if ($rows === []): ?>
        <p class="alert alert-info"><?= esc(lang('NegativeStock.no_negative_stock')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table data-pos-grid="page" data-export-url="<?= esc($url.'?'.http_build_query(['location'=>$location,'format'=>'pdf-data']),'attr') ?>" role="table" class="table table-striped pos-stock-card-table">
                <thead role="rowgroup"><tr role="row">
                    <th role="columnheader" scope="col"><?= esc(lang('Items.name')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('Items.item_number')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('Items.stock_location')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('Items.current_quantity')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('NegativeStock.unit')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('NegativeStock.last_in')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('NegativeStock.last_out')) ?></th>
                    <th role="columnheader" scope="col" data-export-exclude><?= esc(lang('NegativeStock.history')) ?></th>
                </tr></thead>
                <tbody role="rowgroup">
                <?php foreach ($rows as $row): ?>
                    <?php $movement = $lastMovements[$row['item_id']][$row['location_id']] ?? []; ?>
                    <tr role="row">
                        <td role="cell" class="pos-stock-card-title"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.name')) ?></span><div class="pos-stock-cell-value"><?= esc($row['name']) ?></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.item_number')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['item_number'] ?? '') ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.stock_location')) ?></span><div class="pos-stock-cell-value"><?= esc($row['location_name']) ?></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.current_quantity')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['quantity']) ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('NegativeStock.unit')) ?></span><div class="pos-stock-cell-value"><?= esc($row['pack_name'] ?: lang('Items.default_pack_name')) ?></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('NegativeStock.last_in')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($movement['last_in'] ?? '—') ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('NegativeStock.last_out')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($movement['last_out'] ?? '—') ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('NegativeStock.history')) ?></span><div class="pos-stock-cell-value"><a href="<?= esc(site_url('items/negativeStockHistory/' . (int) $row['item_id'] . '/' . (int) $row['location_id']), 'attr') ?>"><?= esc(lang('NegativeStock.history')) ?></a></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($page > 1): ?>
        <a rel="prev" href="<?= esc($pageUrl($page - 1), 'attr') ?>"><?= esc(lang('NegativeStock.previous')) ?></a>
    <?php endif; ?>
    <?php if ($hasNext): ?>
        <a rel="next" href="<?= esc($pageUrl($page + 1), 'attr') ?>"><?= esc(lang('NegativeStock.next')) ?></a>
    <?php endif; ?>
</section>
<?= view('partial/footer') ?>
