<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-people.css'), 'attr') ?>">
<?php
$label = static fn (string $key): string => esc(lang('CustomerActivity.' . $key));
$url = site_url('customers/activity/' . $customerId);
$link = static fn (array $changes): string => esc($url . '?' . http_build_query(array_merge(['kind' => $kind, 'type' => $type, 'from' => $from, 'to' => $to, 'search' => $search, 'page' => $page], $changes)), 'attr');
?>
<section class="pos-workspace pos-people people-profile" aria-labelledby="activity-heading">
    <header class="pw-head"><div>
        <a class="pw-link" href="<?= esc(site_url('customers/profile/' . $customerId), 'attr') ?>"><?= esc(lang('CustomerProfile.title')) ?></a>
        <h1 id="activity-heading"><?= $label($kind) ?></h1>
        <p><bdi><?= esc(trim($customer->first_name . ' ' . $customer->last_name)) ?></bdi></p>
    </div></header>
    <nav class="pw-tabs" aria-label="<?= $label('history') ?>">
        <?php foreach (['sales', 'collections', 'returns'] as $tab): ?>
            <a <?= $tab === $kind ? 'aria-current="page"' : '' ?> href="<?= $link(['kind' => $tab, 'page' => 1]) ?>"><?= $label($tab) ?></a>
        <?php endforeach ?>
    </nav>
    <form method="get" action="<?= esc($url, 'attr') ?>" class="pw-panel people-activity-filter">
        <input type="hidden" name="kind" value="<?= esc($kind, 'attr') ?>">
        <label><?= $label('from') ?><input class="form-control" type="date" name="from" value="<?= esc($from, 'attr') ?>"></label>
        <label><?= $label('to') ?><input class="form-control" type="date" name="to" value="<?= esc($to, 'attr') ?>"></label>
        <label><?= $label('reference') ?><input class="form-control" type="search" name="search" maxlength="100" value="<?= esc($search, 'attr') ?>"></label>
        <?php if ($kind === 'sales'): ?>
            <label><?= $label('sale_type') ?><select class="form-control" name="type">
                <?php foreach (['all', 'paid', 'credit', 'mixed'] as $option): ?>
                    <option value="<?= $option ?>" <?= $type === $option ? 'selected' : '' ?>><?= $label($option) ?></option>
                <?php endforeach ?>
            </select></label>
        <?php endif ?>
        <button class="pw-btn btn btn-primary" type="submit"><?= $label('filter') ?></button>
        <a class="pw-btn btn btn-default" href="<?= esc($url . '?kind=' . $kind, 'attr') ?>"><?= $label('reset') ?></a>
    </form>
    <dl class="people-kpis">
        <?php foreach ($history['summary'] as $key => $value): ?>
            <div class="pw-panel"><dt><?= $label($key) ?></dt><dd><bdi><?= esc(in_array($key, ['count', 'unknown_returns'], true) ? (string) $value : ($value === null ? '—' : to_currency($value))) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>
    <section class="pw-panel">
        <h2><?= $label($kind) ?></h2>
        <?php if (!$history['rows']): ?><p role="status"><?= $label('empty') ?></p><?php endif ?>
        <div class="people-activity-list">
            <?php foreach ($history['rows'] as $entry): ?>
                <article class="people-activity-entry">
                    <div><strong><bdi>#<?= (int) $entry['id'] ?></bdi></strong><p><bdi><?= esc($entry['reference'] ?? '—') ?></bdi></p></div>
                    <div><span><?= $label('date') ?></span><bdi><?= esc($entry['occurred_at']) ?></bdi></div>
                    <div><span><?= $label($kind === 'collections' ? 'amount' : ($kind === 'returns' ? 'debt_credit' : 'original_due')) ?></span><strong><bdi><?= esc(to_currency($kind === 'returns' ? $entry['debt_credit'] : ($kind === 'sales' ? $entry['original_due'] : $entry['amount']))) ?></bdi></strong></div>
                    <?php if ($kind === 'sales' || $kind === 'returns'): ?>
                        <dl class="people-profile-details">
                            <?php foreach ($kind === 'sales' ? ['invoice_total', 'paid_at_sale', 'collected', 'remaining'] : ['return_total', 'cash_refunded', 'original_sale_id', 'original_reference'] as $field): ?>
                                <div><dt><?= $label($field) ?></dt><dd><bdi><?= esc(!isset($entry[$field]) ? '—' : (in_array($field, ['original_sale_id', 'original_reference'], true) ? (string) $entry[$field] : to_currency($entry[$field]))) ?></bdi></dd></div>
                            <?php endforeach ?>
                        </dl>
                    <?php endif ?>
                    <?php if ($kind === 'sales'): ?><p><?= $label($entry['payment_class']) ?></p><?php endif ?>
                    <?php if ($canDocument): ?>
                        <a class="pw-btn btn btn-default" href="<?= esc(site_url(($kind === 'collections' ? 'collections/receipt/' : 'sales/receipt/') . (int) $entry['id']), 'attr') ?>"><?= $label('document') ?></a>
                    <?php endif ?>
                </article>
            <?php endforeach ?>
        </div>
        <nav class="pw-actions" aria-label="<?= $label('history') ?>">
            <?php if ($page > 1): ?><a class="pw-btn btn btn-default" href="<?= $link(['page' => $page - 1]) ?>"><?= $label('previous') ?></a><?php endif ?>
            <span><?= $label('page') ?> <?= $page ?></span>
            <?php if ($history['more'] && $page < 10000): ?><a class="pw-btn btn btn-default" href="<?= $link(['page' => $page + 1]) ?>"><?= $label('next') ?></a><?php endif ?>
        </nav>
    </section>
</section>
<?= view('partial/footer') ?>
