<?= view('partial/header') ?>
<h2><?= esc(lang('Receivables.statement')) ?>: <?= esc($customer_name) ?></h2>
<p><strong><?= esc(lang('Receivables.remaining')) ?>:</strong> <?= esc(to_currency($outstanding)) ?></p>
<p>
    <a class="btn btn-default" href="<?= esc(site_url('customers/statementPrint/' . $customer_id), 'attr') ?>">
        <?= esc(lang('ReceivableStatement.period_statement')) ?>
    </a>
    <a class="btn btn-default" href="<?= esc(site_url('customers/collectionFollowup/' . $customer_id), 'attr') ?>">
        <?= esc(lang('CollectionFollowup.title')) ?>
    </a>
</p>
<?php if (!empty($can_open_balances)): ?>
    <p><a class="btn btn-default" href="<?= esc(site_url('opening-balances?customer=' . (int)$customer_id), 'attr') ?>"><?= esc(lang('OpeningBalances.title')) ?></a></p>
<?php endif ?>
<table class="table table-striped">
    <thead><tr><th><?= esc(lang('ReceivableStatement.reference')) ?></th><th><?= esc(lang('Receivables.date')) ?></th><th><?= esc(lang('Receivables.opened_due')) ?></th><th><?= esc(lang('Receivables.collected')) ?></th><th><?= esc(lang('Receivables.credited')) ?></th><th><?= esc(lang('Receivables.remaining')) ?></th><th><?= esc(lang('ReceivableAging.due_date')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $invoice): ?>
        <tr>
            <td><?= !empty($invoice['opening_id']) ? esc(lang('OpeningBalances.record')) . ' · ' : '' ?><?= esc($invoice['invoice_number'] ?? $invoice['sale_id']) ?></td>
            <td><?= esc($invoice['opened_at']) ?></td>
            <td><?= esc(to_currency($invoice['original_due'])) ?></td>
            <td><?= esc(to_currency($invoice['collected'])) ?></td>
            <td><?= esc(to_currency($invoice['credited'])) ?></td>
            <td><?= esc(to_currency($invoice['remaining'])) ?></td>
            <td>
                <?php if (!empty($invoice['opening_id'])): ?>
                    <?= esc($invoice['due_date'] ?? lang('ReceivableAging.undated')) ?>
                <?php else: ?>
                    <a href="<?= esc(site_url('customers/receivableDueDate/' . (int) $invoice['sale_id']), 'attr') ?>"><?= esc($invoice['due_date'] ?? lang('ReceivableAging.undated')) ?></a>
                <?php endif ?>
            </td>
            <td>
              <?php if (bccomp($invoice['remaining'], '0', 2) > 0): ?>
                  <a href="<?= site_url(!empty($invoice['opening_id']) ? 'collections/opening/' . (int)$invoice['opening_id'] : 'collections/collect/' . (int)$invoice['sale_id']) ?>"><?= esc(lang('Collections.title')) ?></a>
              <?php endif ?>
            </td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>
<?= view('partial/footer') ?>
