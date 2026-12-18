<?php
$rtl = in_array(explode('-', current_language_code())[0], ['ar', 'ckb', 'fa', 'he', 'ur'], true);
$url = site_url('items/negativeStockHistory/' . (int) $item->item_id . '/' . $locationId);
?>

<?= view('partial/header') ?>
<section dir="<?= $rtl ? 'rtl' : 'ltr' ?>" id="negative-stock-history">
    <h1><?= esc(lang('NegativeStock.history')) ?></h1>
    <p><?= esc($item->name) ?> · <?= esc($locationName) ?></p>
    <p><a href="<?= esc(site_url('items/negativeStock') . '?location=' . $locationId, 'attr') ?>"><?= esc(lang('NegativeStock.title')) ?></a></p>
    <?php if ($rows === []): ?>
        <p class="alert alert-info"><?= esc(lang('NegativeStock.no_history')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped">
                <thead><tr>
                    <th scope="col"><?= esc(lang('Items.inventory_date')) ?></th>
                    <th scope="col"><?= esc(lang('Items.inventory_in_out_quantity')) ?></th>
                    <th scope="col"><?= esc(lang('Items.inventory_remarks')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><bdi><?= esc($row['trans_date']) ?></bdi></td>
                        <td><bdi><?= esc($row['trans_inventory']) ?></bdi></td>
                        <td><?= esc($row['trans_comment']) ?></td>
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
