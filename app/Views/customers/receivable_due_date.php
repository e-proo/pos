<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<section class="pos-credit customer-credit-workspace">
<?= view('customers/flow_back', ['customerId' => (int) $invoice['customer_id']]) ?>
<header class="pos-credit-hero"><h2><?= esc(lang('ReceivableAging.due_date')) ?> · POS <?= (int) $invoice['sale_id'] ?></h2>
</header>
<p><strong><?= esc($invoice['due_date'] ?? lang('ReceivableAging.undated')) ?></strong></p>
<?php if ($error !== ''): ?>
    <p class="alert alert-warning" role="alert"><?= esc(lang($error)) ?></p>
<?php endif ?>
<?php if ($can_edit): ?>
    <?= form_open('customers/receivableDueDate/' . (int) $invoice['sale_id'], ['class' => 'pos-credit-entry']) ?>
        <input type="hidden" name="expected_due_date" value="<?= esc($invoice['due_date'] ?? '', 'attr') ?>">
        <div class="form-group">
            <label for="due_date"><?= esc(lang('ReceivableAging.optional_due_date')) ?></label>
            <input class="form-control" type="date" id="due_date" name="due_date"
                   min="<?= esc(substr($invoice['opened_at'], 0, 10), 'attr') ?>"
                   value="<?= esc($draftDate ?? $invoice['due_date'] ?? '', 'attr') ?>">
        </div>
        <div class="form-group">
            <label for="due_date_reason"><?= esc(lang('ReceivableAging.reason')) ?></label>
            <input class="form-control" type="text" id="due_date_reason" name="reason" maxlength="250" value="<?= esc($draftReason ?? '', 'attr') ?>" required>
        </div>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Common.submit')) ?></button>
    <?= form_close() ?>
<?php endif ?>
<h3><?= esc(lang('ReceivableAging.history')) ?></h3>
<div class="table-responsive pos-credit-table-wrap">
    <table data-pos-grid="local" class="table table-striped pos-credit-table" role="table">
        <thead role="rowgroup"><tr role="row">
            <th role="columnheader" scope="col"><?= esc(lang('Receivables.date')) ?></th>
            <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.actor')) ?></th>
            <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.previous_due_date')) ?></th>
            <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.due_date')) ?></th>
            <th role="columnheader" scope="col"><?= esc(lang('ReceivableAging.reason')) ?></th>
        </tr></thead>
        <tbody role="rowgroup">
        <?php foreach ($history as $change): ?>
            <tr role="row">
                <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('Receivables.date')) ?></span><?= esc($change['changed_at']) ?></td>
                <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.actor')) ?></span><?= esc(html_entity_decode(trim($change['first_name'] . ' ' . $change['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?> (#<?= (int) $change['employee_id'] ?>)</td>
                <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.previous_due_date')) ?></span><?= esc($change['previous_due_date'] ?? lang('ReceivableAging.undated')) ?></td>
                <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.due_date')) ?></span><?= esc($change['new_due_date'] ?? lang('ReceivableAging.undated')) ?></td>
                <td role="cell"><span class="pos-credit-mobile-label" aria-hidden="true"><?= esc(lang('ReceivableAging.reason')) ?></span><?= esc($change['reason']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</div>
</section>
<?= view('partial/footer') ?>
