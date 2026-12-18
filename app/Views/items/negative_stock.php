<?php
$rtl = in_array(explode('-', current_language_code())[0], ['ar', 'ckb', 'fa', 'he', 'ur'], true);
$url = site_url('items/negativeStock');
$pageUrl = static fn (int $number): string => $url . '?' . http_build_query(['location' => $location, 'page' => $number]);
?>

<?= view('partial/header') ?>
<section dir="<?= $rtl ? 'rtl' : 'ltr' ?>" id="negative-stock-report">
    <h1><?= esc(lang('NegativeStock.title')) ?></h1>
    <p><a href="<?= esc(site_url('items'), 'attr') ?>"><?= esc(lang('Items.inventory')) ?></a></p>
    <p><a class="btn btn-default" href="<?= esc(site_url('items/inventoryDeficitPeriods'), 'attr') ?>"><?= esc(lang('InventoryDeficit.periods')) ?></a></p>
    <form method="get" action="<?= esc($url, 'attr') ?>" class="form-inline">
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
            <table class="table table-striped">
                <thead><tr>
                    <th scope="col"><?= esc(lang('Items.name')) ?></th>
                    <th scope="col"><?= esc(lang('Items.item_number')) ?></th>
                    <th scope="col"><?= esc(lang('Items.stock_location')) ?></th>
                    <th scope="col"><?= esc(lang('Items.current_quantity')) ?></th>
                    <th scope="col"><?= esc(lang('NegativeStock.unit')) ?></th>
                    <th scope="col"><?= esc(lang('NegativeStock.last_in')) ?></th>
                    <th scope="col"><?= esc(lang('NegativeStock.last_out')) ?></th>
                    <th scope="col"><?= esc(lang('NegativeStock.history')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $movement = $lastMovements[$row['item_id']][$row['location_id']] ?? []; ?>
                    <tr>
                        <td><?= esc($row['name']) ?></td>
                        <td><bdi><?= esc($row['item_number'] ?? '') ?></bdi></td>
                        <td><?= esc($row['location_name']) ?></td>
                        <td><bdi><?= esc($row['quantity']) ?></bdi></td>
                        <td><?= esc($row['pack_name'] ?: lang('Items.default_pack_name')) ?></td>
                        <td><bdi><?= esc($movement['last_in'] ?? '—') ?></bdi></td>
                        <td><bdi><?= esc($movement['last_out'] ?? '—') ?></bdi></td>
                        <td><a href="<?= esc(site_url('items/negativeStockHistory/' . (int) $row['item_id'] . '/' . (int) $row['location_id']), 'attr') ?>"><?= esc(lang('NegativeStock.history')) ?></a></td>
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
