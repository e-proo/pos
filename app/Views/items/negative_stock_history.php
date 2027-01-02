<?php
$rtl = in_array(explode('-', current_language_code())[0], ['ar', 'ckb', 'fa', 'he', 'ur'], true);
$url = site_url('items/negativeStockHistory/' . (int) $item->item_id . '/' . $locationId);
?>

<?= view('partial/header') ?>
<section class="pos-stock-page pos-section-page" dir="<?= $rtl ? 'rtl' : 'ltr' ?>" id="negative-stock-history">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_workspace_styles') ?>
        <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
        <?= view('partial/purchase_section_header', ['sectionKey' => 'negative', 'pageTitle' => lang('NegativeStock.history') . ' · ' . $item->name]) ?>
    <?php endif ?>
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/pos_breadcrumb', ['crumbs' => [
            ['label' => lang('Module.items'), 'href' => site_url('items')],
            ['label' => lang('NegativeStock.title'), 'href' => site_url('items/negativeStock') . '?location=' . (int) $locationId],
            ['label' => lang('NegativeStock.history')],
        ]]) ?>
    <?php endif ?>
    <?php if (env('POS_MODERN_UI', 'on') === 'off'): ?><h1><?= esc(lang('NegativeStock.history')) ?></h1><?php endif ?>
    <p><?= esc($item->name) ?> · <?= esc($locationName) ?></p>
    <p><a href="<?= esc(site_url('items/negativeStock') . '?location=' . $locationId, 'attr') ?>"><?= esc(lang('NegativeStock.title')) ?></a></p>
    <?php if ($rows === []): ?>
        <p class="alert alert-info"><?= esc(lang('NegativeStock.no_history')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table data-pos-grid="page" data-export-url="<?= esc($url.'?format=pdf-data','attr') ?>" role="table" class="table table-striped pos-stock-card-table">
                <thead role="rowgroup"><tr role="row">
                    <th role="columnheader" scope="col"><?= esc(lang('Items.inventory_date')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('Items.inventory_in_out_quantity')) ?></th>
                    <th role="columnheader" scope="col"><?= esc(lang('Items.inventory_remarks')) ?></th>
                </tr></thead>
                <tbody role="rowgroup">
                <?php foreach ($rows as $row): ?>
                    <tr role="row">
                        <td role="cell" class="pos-stock-card-title"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.inventory_date')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['trans_date']) ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.inventory_in_out_quantity')) ?></span><div class="pos-stock-cell-value"><bdi><?= esc($row['trans_inventory']) ?></bdi></div></td>
                        <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.inventory_remarks')) ?></span><div class="pos-stock-cell-value"><?= esc($row['trans_comment']) ?></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($page > 1): ?>
        <a rel="prev" href="<?= esc($url . '?page=' . ($page - 1), 'attr') ?>"><?= esc(lang('NegativeStock.previous')) ?></a>
    <?php endif; ?>
    <?php if ($hasNext): ?>
        <a rel="next" href="<?= esc($url . '?page=' . ($page + 1), 'attr') ?>"><?= esc(lang('NegativeStock.next')) ?></a>
    <?php endif; ?>
</section>
<?= view('partial/footer') ?>
