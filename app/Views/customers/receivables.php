<?= view('partial/header') ?>
<?php $workspaceNav = env('POS_MODERN_UI', 'on') !== 'off'; ?>
<?php if ($workspaceNav): ?><?= view('partial/pos_workspace_styles') ?><?php endif ?>
<section class="pos-credit customer-credit-workspace pos-section-page" data-customer-list="receivables" <?= view('customers/navigation_context') ?>>
<?php if (!$workspaceNav): ?><header class="pos-credit-hero">
    <div><h2><?= esc(lang('ReceivableAging.title')) ?></h2>
    <p class="pos-credit-kicker"><?= esc(lang('ReceivableAging.as_of', ['date' => $today])) ?></p></div>
    <?php if (!$workspaceNav): ?>
        <a class="btn btn-default" href="<?= esc(site_url('customers/collectionQueue'), 'attr') ?>"><?= esc(lang('CollectionFollowup.queue')) ?></a>
    <?php endif ?>
</header><?php endif ?>
<?php if ($workspaceNav): ?><?= view('customers/workspace_nav', ['section' => 'receivables', 'help' => lang('ReceivableAging.as_of', ['date' => $today])]) ?><?php endif ?>
<?php if (!empty($can_open_balances)): ?>
    <p><a class="btn btn-default" href="<?= esc(site_url('opening-balances'), 'attr') ?>"><?= esc(lang('OpeningBalances.add_debt')) ?></a></p>
<?php endif ?>
<form method="get" action="<?= esc(site_url('customers/receivables'), 'attr') ?>" class="form-inline pos-credit-filters">
    <div class="form-group">
        <label for="debt-search"><?= esc(lang('ReceivableAging.search')) ?></label>
        <input class="form-control" id="debt-search" type="search" enterkeyhint="search" name="q" maxlength="100" value="<?= esc($search, 'attr') ?>">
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
    <?php if ($workspaceNav && ($search !== '' || $filter !== 'all' || $sort !== 'overdue')): ?>
        <a class="btn btn-default" href="<?= esc(site_url('customers/receivables'), 'attr') ?>"><?= esc(lang('CustomerFollowupWorkspace.reset')) ?></a>
    <?php endif ?>
</form>
<?php
$showCsvExport = \App\Libraries\TableExportPolicy::showsExtraFormats();
$showXlsxExport = class_exists(ZipArchive::class);
$exportUrl = static fn (string $format): string => site_url('customers/receivables') . '?' . http_build_query([
    'q' => $search, 'filter' => $filter, 'sort' => $sort, 'format' => $format,
]);
?>
<?php if ($showXlsxExport || $showCsvExport): ?>
    <div class="pos-credit-filters">
        <?php if ($showXlsxExport): ?>
            <?php if ($rows !== []): ?><noscript><?php endif ?><a class="btn btn-default" href="<?= esc($exportUrl('xlsx'), 'attr') ?>"><?= esc(lang('CustomerCollectionWorkspace.xlsx')) ?></a><?php if ($rows !== []): ?></noscript><?php endif ?>
        <?php endif ?>
        <?php if ($showCsvExport): ?>
            <a class="btn btn-default" href="<?= esc($exportUrl('csv'), 'attr') ?>"><?= esc(lang('CustomerCollectionWorkspace.csv')) ?></a>
        <?php endif ?>
    </div>
<?php endif ?>
<?php if ($rows === []): ?>
    <p class="well pos-credit-empty"><?= esc(lang('ReceivableAging.no_results')) ?></p>
<?php else: ?>
    <p class="pos-credit-kicker"><?= esc(lang('ReceivableAging.matching', ['count' => $count])) ?></p>
    <dl class="pos-credit-kpis">
        <div><dt><?= esc(lang('ReceivableAging.balance')) ?></dt><dd><bdi><?= esc(to_currency($outstanding)) ?></bdi></dd></div>
        <div><dt><?= esc(lang('ReceivableAging.overdue')) ?></dt><dd><bdi><?= esc(to_currency($overdue)) ?></bdi></dd></div>
    </dl>
<?php endif ?>
<div class="table-responsive pos-credit-table-wrap" <?= $rows === [] ? 'hidden' : '' ?>>
    <table data-pos-grid="server" data-export-url="<?= esc($exportUrl('pdf-data'),'attr') ?>" class="table table-striped pos-credit-table" role="table" id="receivables-table">
        <thead role="rowgroup"><tr role="row">
            <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.name')) ?></th>
            <th role="columnheader" scope="col"><?= esc(lang('OpeningBalances.open_entries')) ?></th>
            <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.balance')) ?></th>
            <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.overdue')) ?></th>
            <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.earliest')) ?></th>
            <?php foreach ($buckets as $bucket): ?>
                <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.' . $bucket)) ?></th>
            <?php endforeach ?>
        </tr></thead>
        <tbody role="rowgroup">
            <?php foreach ($rows as $row): ?>
                <tr role="row" data-customer-id="<?= (int) $row['customer_id'] ?>">
                    <th role="rowheader" scope="row">
                        <a href="<?= esc(site_url('customers/statement/' . (int) $row['customer_id']), 'attr') ?>">
                            <?= esc(html_entity_decode(trim($row['first_name'] . ' ' . $row['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>
                        </a>
                        <?php if (!empty($can_collect) && bccomp($row['outstanding'], '0', 2) > 0): ?>
                            <a class="btn btn-default" href="<?= esc(site_url('collections/account/' . (int) $row['customer_id']), 'attr') ?>"><?= esc(lang('CustomerExperience.collect_now')) ?></a>
                        <?php endif ?>
                        <?php if ((int) $row['deleted'] === 1): ?>
                            <span class="label label-default"><?= esc(lang('ReceivableAging.inactive')) ?></span>
                        <?php endif ?>
                    </th>
                    <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('OpeningBalances.open_entries')) ?></span><?= (int) $row['open_invoices'] + (int) $row['open_opening_balances'] ?></td>
                    <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.balance')) ?></span><?= esc(to_currency($row['outstanding'])) ?></td>
                    <td role="cell" class="<?= bccomp($row['overdue'], '0', 2) > 0 ? 'credit-overdue' : '' ?>"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.overdue')) ?></span><?= esc(to_currency($row['overdue'])) ?></td>
                    <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.earliest')) ?></span><bdi><?= esc($row['earliest_due'] ?? lang('ReceivableAging.undated')) ?></bdi>
                        <?php if ($row['earliest_due'] === $today): ?><span class="label label-warning"><?= esc(lang('ReceivableAging.today')) ?></span><?php endif ?></td>
                    <?php foreach ($buckets as $bucket): ?>
                        <td role="cell" class="<?= bccomp($row[$bucket], '0', 2) === 0 ? 'credit-empty-bucket' : '' ?>"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.' . $bucket)) ?></span><?= esc(to_currency($row[$bucket])) ?></td>
                    <?php endforeach ?>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
</div>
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
</section>
<?= view('partial/footer') ?>
