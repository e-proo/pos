<?= view('partial/header') ?>
<?php $workspaceNav = env('POS_MODERN_UI', 'on') !== 'off';
$openInvoices = !empty($can_collect) ? array_filter($invoices, static fn ($invoice) => bccomp($invoice['remaining'], '0', 2) > 0) : [];
$collectPath = static fn ($invoice) => site_url(!empty($invoice['opening_id'])
    ? 'collections/opening/' . (int) $invoice['opening_id']
    : 'collections/collect/' . (int) $invoice['sale_id']);
 ?>
<?php if ($workspaceNav): ?><?= view('partial/pos_workspace_styles') ?><?php endif ?>
<section class="pos-credit customer-credit-workspace">
<header class="pos-credit-hero customer-balance-hero">
    <div><p class="pos-credit-kicker"><?= esc(lang('CustomerExperience.outstanding')) ?></p><h2><bdi><?= esc($customer_name) ?></bdi></h2></div>
    <dl class="pos-credit-kpis">
        <div><dt><?= esc(lang('Receivables.remaining')) ?></dt><dd><bdi><?= esc(to_currency($outstanding)) ?></bdi></dd></div>
    </dl>
</header>
<?php if ($workspaceNav): ?><?= view('customers/workspace_nav', ['section' => 'statement', 'customerId' => $customer_id]) ?><?php endif ?>
<p class="pos-credit-actions">
    <?php if ($workspaceNav && $openInvoices !== [] && empty($collect_mode)): ?>
        <a class="btn btn-primary" href="<?= count($openInvoices) === 1 ? esc($collectPath(reset($openInvoices)), 'attr') : esc(site_url('customers/statement/' . $customer_id) . '?collect=1#choose-balance', 'attr') ?>"><?= esc(lang('CustomerExperience.collect_now')) ?></a>
    <?php endif ?>
    <a class="btn btn-default" href="<?= esc(site_url('customers/statementPrint/' . $customer_id), 'attr') ?>">
        <?= esc(lang('ReceivableStatement.period_statement')) ?>
    </a>
    <?php if (!$workspaceNav): ?>
    <a class="btn btn-default" href="<?= esc(site_url('customers/collectionFollowup/' . $customer_id), 'attr') ?>">
        <?= esc(lang('CollectionFollowup.title')) ?>
    </a>
    <?php endif ?>
</p>
<?php if (!empty($can_open_balances)): ?>
    <p><a class="btn btn-default" href="<?= esc(site_url('opening-balances?customer=' . (int)$customer_id), 'attr') ?>"><?= esc(lang('OpeningBalances.title')) ?></a></p>
<?php endif ?>
<?php if ($workspaceNav && !empty($collect_mode) && !empty($can_collect)): ?>
    <section id="choose-balance" class="pos-credit-entry customer-collect-picker" tabindex="-1" aria-labelledby="collect-picker-title">
        <h3 id="collect-picker-title"><?= esc(lang('CustomerExperience.collect_now')) ?></h3>
        <?php if ($openInvoices === []): ?>
            <p role="status"><?= esc(lang('CustomerExperience.no_open_debt')) ?></p>
        <?php else: ?>
            <p><?= esc(lang('CustomerExperience.choose_balance')) ?></p>
            <ul>
            <?php foreach ($openInvoices as $entry): ?>
                <li><a class="btn btn-default" href="<?= esc($collectPath($entry), 'attr') ?>">
                    <span><?= esc(!empty($entry['opening_id']) ? lang('OpeningBalances.record') : lang('Collections.sale')) ?> <bdi><?= esc($entry['invoice_number'] ?? $entry['sale_id']) ?></bdi></span>
                    <strong><bdi><?= esc(to_currency($entry['remaining'])) ?></bdi></strong>
                </a></li>
            <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
<?php endif ?>
<?php if ($invoices === []): ?><p class="well" role="status"><?= esc(lang('CustomerExperience.no_open_debt')) ?></p><?php else: ?>
<div class="table-responsive pos-credit-table-wrap">
<table data-pos-grid="local" class="table table-striped pos-credit-table" role="table">
    <thead role="rowgroup"><tr role="row"><th role="columnheader" scope="col"><?= esc(lang('ReceivableStatement.reference')) ?></th><th role="columnheader" scope="col"><?= esc(lang('Receivables.date')) ?></th><th role="columnheader" scope="col"><?= esc(lang('Receivables.opened_due')) ?></th><th role="columnheader" scope="col"><?= esc(lang('Receivables.collected')) ?></th><th role="columnheader" scope="col"><?= esc(lang('Receivables.credited')) ?></th><th role="columnheader" scope="col"><?= esc(lang('Receivables.remaining')) ?></th><th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.due_date')) ?></th><th role="columnheader" scope="col"><?= esc(lang('Collections.title')) ?></th></tr></thead>
    <tbody role="rowgroup">
    <?php foreach ($invoices as $invoice): ?>
        <tr role="row">
            <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableStatement.reference')) ?></span><?= !empty($invoice['opening_id']) ? esc(lang('OpeningBalances.record')) . ' · ' : '' ?><?= esc($invoice['invoice_number'] ?? $invoice['sale_id']) ?></td>
            <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('Receivables.date')) ?></span><?= esc($invoice['opened_at']) ?></td>
            <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('Receivables.opened_due')) ?></span><?= esc(to_currency($invoice['original_due'])) ?></td>
            <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('Receivables.collected')) ?></span><?= esc(to_currency($invoice['collected'])) ?></td>
            <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('Receivables.credited')) ?></span><?= esc(to_currency($invoice['credited'])) ?></td>
            <td role="cell" class="credit-balance"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('Receivables.remaining')) ?></span><?= esc(to_currency($invoice['remaining'])) ?></td>
            <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.due_date')) ?></span>
                <?php if (!empty($invoice['opening_id']) || empty($can_edit_due_date)): ?>
                    <?= esc($invoice['due_date'] ?? lang('ReceivableAging.undated')) ?>
                <?php else: ?>
                    <a href="<?= esc(site_url('customers/receivableDueDate/' . (int) $invoice['sale_id']), 'attr') ?>"><?= esc($invoice['due_date'] ?? lang('ReceivableAging.undated')) ?></a>
                <?php endif ?>
            </td>
            <td role="cell" data-action-cell<?= bccomp($invoice['remaining'], '0', 2) > 0 ? '' : ' class="pos-credit-no-action"' ?>>
              <?php if (!empty($can_collect) && bccomp($invoice['remaining'], '0', 2) > 0): ?>
                  <a class="btn btn-primary" href="<?= site_url(!empty($invoice['opening_id']) ? 'collections/opening/' . (int)$invoice['opening_id'] : 'collections/collect/' . (int)$invoice['sale_id']) ?>"><?= esc(lang('Collections.title')) ?></a>
              <?php endif ?>
            </td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>
</div>
<?php endif ?>
</section>
<?= view('partial/footer') ?>
