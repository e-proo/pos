<?= view('partial/header') ?>
<?php
$label = static fn (string $key): string => esc(lang('CollectionFollowup.' . $key));
$queue = site_url('customers/collectionQueue');
$pageUrl = static fn (int $number): string => $queue . '?' . http_build_query(['filter' => $filter, 'page' => $number]);
?>
<h2><?= $label('queue') ?></h2>
<p><a href="<?= esc(site_url('customers/receivables'), 'attr') ?>"><?= esc(lang('ReceivableAging.title')) ?></a></p>
<p><?= $label('queue_hint') ?> <bdi><?= esc($today) ?></bdi></p>
<form method="get" action="<?= esc($queue, 'attr') ?>" class="form-inline">
    <label for="collection-filter"><?= esc(lang('ReceivableAging.filter')) ?></label>
    <select class="form-control" id="collection-filter" name="filter">
        <?php foreach (['due', 'overdue', 'upcoming', 'open'] as $option): ?>
            <option value="<?= esc($option, 'attr') ?>" <?= $filter === $option ? 'selected' : '' ?>><?= $label($option) ?></option>
        <?php endforeach ?>
    </select>
    <button class="btn btn-primary" type="submit"><?= esc(lang('ReceivableAging.apply')) ?></button>
</form>
<?php if ($rows === []): ?>
    <p class="well" style="margin-top: 1em"><?= $label('empty_queue') ?></p>
<?php else: ?>
    <div class="table-responsive" style="margin-top: 1em">
        <table class="table table-striped" id="collection-queue">
            <thead><tr>
                <th scope="col"><?= esc(lang('ReceivableAging.name')) ?></th>
                <th scope="col"><?= esc(lang('ReceivableAging.balance')) ?></th>
                <th scope="col"><?= $label('last_contact') ?></th>
                <th scope="col"><?= $label('outcome') ?></th>
                <th scope="col"><?= $label('next_on') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <th scope="row">
                        <a href="<?= esc(site_url('customers/collectionFollowup/' . (int) $row['customer_id']), 'attr') ?>">
                            <?= esc(html_entity_decode(trim($row['first_name'] . ' ' . $row['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>
                        </a>
                        <?php if ((int) $row['deleted'] === 1): ?>
                            <span class="label label-default"><?= esc(lang('ReceivableAging.inactive')) ?></span>
                        <?php endif ?>
                    </th>
                    <td><?= esc(to_currency($row['outstanding'])) ?></td>
                    <td><bdi><?= esc($row['contact_at']) ?></bdi></td>
                    <td><?= $label('outcome_' . $row['outcome']) ?></td>
                    <td>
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
<?= view('partial/footer') ?>
