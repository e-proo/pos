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
<section dir="<?= $rtl ? 'rtl' : 'ltr' ?>" id="inventory-deficit-periods">
    <h1><?= esc(lang('InventoryDeficit.periods')) ?></h1>
    <p>
        <a href="<?= esc(site_url('items/negativeStock'), 'attr') ?>"><?= esc(lang('NegativeStock.title')) ?></a>
        <?php if ($manager): ?>
            · <a href="<?= esc($url . '?scope=alerts', 'attr') ?>"><?= esc(lang('InventoryDeficit.alerts')) ?></a>
        <?php endif; ?>
        <?php if ($admin): ?>
            · <a href="<?= esc(site_url('items/inventoryDeficitSettings'), 'attr') ?>"><?= esc(lang('InventoryDeficit.settings')) ?></a>
        <?php endif; ?>
    </p>
    <form method="get" action="<?= esc($url, 'attr') ?>" class="form-inline">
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
            <table class="table table-striped">
                <thead><tr>
                    <th scope="col"><?= esc(lang('Items.name')) ?></th>
                    <th scope="col"><?= esc(lang('Items.item_number')) ?></th>
                    <th scope="col"><?= esc(lang('Items.stock_location')) ?></th>
                    <th scope="col"><?= esc(lang('InventoryDeficit.started')) ?></th>
                    <th scope="col"><?= esc(lang('InventoryDeficit.age_minutes')) ?></th>
                    <th scope="col"><?= esc(lang('InventoryDeficit.ended')) ?></th>
                    <th scope="col"><?= esc(lang('Items.current_quantity')) ?></th>
                    <?php if ($manager): ?><th scope="col"><?= esc(lang('InventoryDeficit.alerts')) ?></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $stage = (int) $row['pending_stage']; ?>
                    <tr data-period="<?= (int) $row['id'] ?>">
                        <td><a href="<?= esc(site_url('items/inventoryDeficitPeriod/' . (int) $row['id']), 'attr') ?>"><?= esc($row['name']) ?></a></td>
                        <td><bdi><?= esc($row['item_number'] ?? '') ?></bdi></td>
                        <td><?= esc($row['location_name']) ?></td>
                        <td><bdi><?= esc($row['started_at'] ?? lang('InventoryDeficit.unknown_start')) ?></bdi></td>
                        <td><bdi><?= esc($row['age_minutes'] ?? '—') ?></bdi></td>
                        <td><bdi><?= esc($row['closed_at'] ?? '—') ?></bdi></td>
                        <td><bdi><?= esc($row['quantity'] ?? '—') ?></bdi> <?= esc($row['pack_name'] ?: lang('Items.default_pack_name')) ?></td>
                        <?php if ($manager): ?>
                            <td>
                            <?php if ($stage > 0): ?>
                                <?= form_open('items/inventoryDeficitAck/' . (int) $row['id']) ?>
                                <input type="hidden" name="stage" value="<?= $stage ?>">
                                <span><?= esc(lang($stage === 2 ? 'InventoryDeficit.escalated' : 'InventoryDeficit.due')) ?></span>
                                <button type="submit" class="btn btn-default btn-sm"><?= esc(lang('InventoryDeficit.acknowledge')) ?></button>
                                <?= form_close() ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                            </td>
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
