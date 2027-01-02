<?= view('partial/header') ?>
<?php $workspaceNav = env('POS_MODERN_UI', 'on') !== 'off'; ?>
<?php if ($workspaceNav): ?><?= view('partial/pos_workspace_styles') ?><?php endif ?>
<section class="pos-credit customer-credit-workspace pos-section-page" data-customer-list="queue" <?= view('customers/navigation_context') ?>>
<?php
$label = static fn (string $key): string => esc(lang('CollectionFollowup.' . $key));
$workspaceLabel = static function (string $key): string {
    $tag = 'CustomerFollowupWorkspace.' . $key;
    $result = lang($tag);
    return esc($result === $tag ? lang($tag, [], 'en') : $result);
};
$queue = site_url('customers/collectionQueue');
$pageUrl = static fn (int $number): string => $queue . '?' . http_build_query(['filter' => $filter, 'q' => $search, 'outcome' => $outcome, 'page' => $number]);
?>
<?php if (!$workspaceNav): ?><header class="pos-credit-hero">
    <div><h2><?= $label('queue') ?></h2><p class="pos-credit-kicker"><?= $label('queue_hint') ?> <bdi><?= esc($today) ?></bdi></p></div>
    <?php if (!$workspaceNav): ?><a class="btn btn-default" href="<?= esc(site_url('customers/receivables'), 'attr') ?>"><?= esc(lang('ReceivableAging.title')) ?></a><?php endif ?>
</header><?php endif ?>
<?php if ($workspaceNav): ?><?= view('customers/workspace_nav', ['section' => 'queue', 'help' => lang('CollectionFollowup.queue_hint') . ' ' . $today]) ?><?php endif ?>
<form method="get" action="<?= esc($queue, 'attr') ?>" class="form-inline pos-credit-filters">
    <div class="form-group">
        <label for="collection-search"><?= esc(lang('ReceivableAging.search')) ?></label>
        <input class="form-control" id="collection-search" type="search" enterkeyhint="search" name="q" maxlength="100" value="<?= esc($search, 'attr') ?>">
    </div>
    <div class="form-group"><label for="collection-filter"><?= esc(lang('ReceivableAging.filter')) ?></label>
    <select class="form-control" id="collection-filter" name="filter">
        <?php foreach (['due', 'today', 'overdue', 'upcoming', 'unscheduled', 'open'] as $option): ?>
            <option value="<?= esc($option, 'attr') ?>" <?= $filter === $option ? 'selected' : '' ?>><?= $option === 'unscheduled' ? $workspaceLabel('unscheduled') : $label($option) ?></option>
        <?php endforeach ?>
    </select></div>
    <div class="form-group">
        <label for="collection-outcome"><?= $label('outcome') ?></label>
        <select class="form-control" id="collection-outcome" name="outcome">
            <option value=""><?= $workspaceLabel('all_outcomes') ?></option>
            <?php foreach ($outcomes as $value): ?>
                <option value="<?= esc($value, 'attr') ?>" <?= $outcome === $value ? 'selected' : '' ?>><?= $label('outcome_' . $value) ?></option>
            <?php endforeach ?>
        </select>
    </div>
    <button class="btn btn-primary" type="submit"><?= esc(lang('ReceivableAging.apply')) ?></button>
    <a class="btn btn-default" href="<?= esc($queue, 'attr') ?>"><?= $workspaceLabel('reset') ?></a>
</form>
<?php if ($rows === []): ?>
    <p class="well" style="margin-top: 1em"><?= $label('empty_queue') ?></p>
<?php else: ?>
    <div class="table-responsive pos-credit-table-wrap" style="margin-top: 1em">
        <table data-pos-grid="server" data-export-url="<?= esc($queue.'?'.http_build_query(['filter'=>$filter,'q'=>$search,'outcome'=>$outcome,'format'=>'pdf-data']),'attr') ?>" class="table table-striped pos-credit-table" role="table" id="collection-queue">
            <thead role="rowgroup"><tr role="row">
                <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.name')) ?></th>
                <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.balance')) ?></th>
                <th role="columnheader" scope="col"><?= $label('last_contact') ?></th>
                <th role="columnheader" scope="col"><?= $label('outcome') ?></th>
                <th role="columnheader" scope="col"><?= $label('next_on') ?></th>
            </tr></thead>
            <tbody role="rowgroup">
            <?php foreach ($rows as $row): ?>
                <tr role="row">
                    <th role="rowheader" scope="row">
                        <a href="<?= esc(site_url('customers/collectionFollowup/' . (int) $row['customer_id']), 'attr') ?>">
                            <?= esc(html_entity_decode(trim($row['first_name'] . ' ' . $row['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>
                        </a>
                        <?php if ((int) $row['deleted'] === 1): ?>
                            <span class="label label-default"><?= esc(lang('ReceivableAging.inactive')) ?></span>
                        <?php endif ?>
                    </th>
                    <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.balance')) ?></span><?= esc(to_currency($row['outstanding'])) ?></td>
                    <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= $label('last_contact') ?></span><bdi><?= esc($row['contact_at']) ?></bdi></td>
                    <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= $label('outcome') ?></span><?= $label('outcome_' . $row['outcome']) ?></td>
                    <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= $label('next_on') ?></span>
                        <bdi><?= esc($row['next_on'] ?? '—') ?></bdi>
                        <?php if ($row['next_on'] !== null && $row['next_on'] <= $today): ?>
                            <span class="label label-warning"><?= $label($row['next_on'] < $today ? 'overdue' : 'today') ?></span>
                        <?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </div>
<?php endif ?>
<nav aria-label="<?= esc(lang('CollectionFollowup.queue'), 'attr') ?>">
    <?php if ($page > 1): ?>
        <a class="btn btn-default" href="<?= esc($pageUrl($rows === [] ? 1 : $page - 1), 'attr') ?>"><?= esc(lang('ReceivableAging.previous')) ?></a>
    <?php endif ?>
    <?php if ($hasNext): ?>
        <a class="btn btn-default" href="<?= esc($pageUrl($page + 1), 'attr') ?>"><?= esc(lang('ReceivableAging.next')) ?></a>
    <?php endif ?>
</nav>
</section>
<?= view('partial/footer') ?>
