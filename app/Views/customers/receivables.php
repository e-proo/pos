<?= view('partial/header') ?>
<h2><?= esc(lang('ReceivableAging.title')) ?></h2>
<p><?= esc(lang('ReceivableAging.as_of', ['date' => $today])) ?></p>
<p><a class="btn btn-default" href="<?= esc(site_url('customers/collectionQueue'), 'attr') ?>">
    <?= esc(lang('CollectionFollowup.queue')) ?>
</a></p>
<?php if (!empty($can_open_balances)): ?>
    <p><a class="btn btn-default" href="<?= esc(site_url('opening-balances'), 'attr') ?>"><?= esc(lang('OpeningBalances.title')) ?></a></p>
<?php endif ?>
<form method="get" action="<?= esc(site_url('customers/receivables'), 'attr') ?>" class="form-inline">
    <div class="form-group">
        <label for="debt-search"><?= esc(lang('ReceivableAging.search')) ?></label>
        <input class="form-control" id="debt-search" name="q" maxlength="100" value="<?= esc($search, 'attr') ?>">
    </div>
    <div class="form-group">
        <label for="debt-filter"><?= esc(lang('ReceivableAging.filter')) ?></label>
        <select class="form-control" id="debt-filter" name="filter">
            <?php foreach (array_merge(['all', 'overdue'], $buckets) as $key): ?>
                <option value="<?= esc($key, 'attr') ?>" <?= $key === $filter ? 'selected' : '' ?>>
                    <?= esc(lang('ReceivableAging.' . $key)) ?>
                </option>
            <?php endforeach ?>
        </select>
    </div>
    <div class="form-group">
        <label for="debt-sort"><?= esc(lang('ReceivableAging.sort')) ?></label>
        <select class="form-control" id="debt-sort" name="sort">
            <?php foreach (['overdue', 'balance', 'earliest', 'name'] as $key): ?>
                <option value="<?= esc($key, 'attr') ?>" <?= $key === $sort ? 'selected' : '' ?>>
                    <?= esc(lang('ReceivableAging.' . $key)) ?>
                </option>
            <?php endforeach ?>
        </select>
    </div>
    <button class="btn btn-primary" type="submit"><?= esc(lang('ReceivableAging.apply')) ?></button>
</form>
<div class="table-responsive" style="margin-top: 1em">
    <table class="table table-striped" id="receivables-table">
        <thead><tr>
            <th scope="col"><?= esc(lang('ReceivableAging.name')) ?></th>
            <th scope="col"><?= esc(lang('OpeningBalances.open_entries')) ?></th>
            <th scope="col"><?= esc(lang('ReceivableAging.balance')) ?></th>
            <th scope="col"><?= esc(lang('ReceivableAging.overdue')) ?></th>
            <th scope="col"><?= esc(lang('ReceivableAging.earliest')) ?></th>
            <?php foreach ($buckets as $bucket): ?>
                <th scope="col"><?= esc(lang('ReceivableAging.' . $bucket)) ?></th>
            <?php endforeach ?>
        </tr></thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <tr data-customer-id="<?= (int) $row['customer_id'] ?>">
                    <th scope="row">
                        <a href="<?= esc(site_url('customers/statement/' . (int) $row['customer_id']), 'attr') ?>">
                            <?= esc(html_entity_decode(trim($row['first_name'] . ' ' . $row['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>
                        </a>
                        <?php if ((int) $row['deleted'] === 1): ?>
                            <span class="label label-default"><?= esc(lang('ReceivableAging.inactive')) ?></span>
                        <?php endif ?>
                    </th>
                    <td><?= (int)$row['open_invoices'] + (int)$row['open_opening_balances'] ?></td>
                    <td><?= esc(to_currency($row['outstanding'])) ?></td>
                    <td><?= esc(to_currency($row['overdue'])) ?></td>
                    <td><?= esc($row['earliest_due'] ?? '—') ?></td>
                    <?php foreach ($buckets as $bucket): ?>
                        <td><?= esc(to_currency($row[$bucket])) ?></td>
                    <?php endforeach ?>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
</div>
<?php if ($rows === []): ?>
    <p><?= esc(lang('ReceivableAging.no_results')) ?></p>
<?php else: ?>
    <p>
        <?= esc(lang('ReceivableAging.matching', ['count' => $count])) ?> |
        <?= esc(lang('ReceivableAging.balance')) ?>: <strong><?= esc(to_currency($outstanding)) ?></strong> |
        <?= esc(lang('ReceivableAging.overdue')) ?>: <strong><?= esc(to_currency($overdue)) ?></strong>
    </p>
<?php endif ?>
<?php
$pageUrl = static fn (int $target): string => site_url('customers/receivables') . '?' . http_build_query([
    'q' => $search, 'filter' => $filter, 'sort' => $sort, 'page' => $target,
]);
?>
<nav aria-label="<?= esc(lang('ReceivableAging.title'), 'attr') ?>">
    <?php if ($page > 1): ?>
        <a class="btn btn-default" href="<?= esc($pageUrl($rows === [] ? 1 : $page - 1), 'attr') ?>"><?= esc(lang('ReceivableAging.previous')) ?></a>
    <?php endif ?>
    <?php if ($page * $page_size < $count): ?>
        <a class="btn btn-default" href="<?= esc($pageUrl($page + 1), 'attr') ?>"><?= esc(lang('ReceivableAging.next')) ?></a>
    <?php endif ?>
</nav>
<?= view('partial/footer') ?>
