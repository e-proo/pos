<?= view('partial/header') ?>
<h2><?= esc(lang('ReceivableAging.due_date')) ?> · POS <?= (int) $invoice['sale_id'] ?></h2>
<p>
    <a href="<?= esc(site_url('customers/statement/' . (int) $invoice['customer_id']), 'attr') ?>">
        <?= esc(lang('Receivables.statement')) ?>
    </a>
</p>
<p><strong><?= esc($invoice['due_date'] ?? lang('ReceivableAging.undated')) ?></strong></p>
<?php if ($error !== ''): ?>
    <p class="alert alert-warning" role="alert"><?= esc(lang($error)) ?></p>
<?php endif ?>
<?php if ($can_edit): ?>
    <?= form_open('customers/receivableDueDate/' . (int) $invoice['sale_id']) ?>
        <input type="hidden" name="expected_due_date" value="<?= esc($invoice['due_date'] ?? '', 'attr') ?>">
        <div class="form-group">
            <label for="due_date"><?= esc(lang('ReceivableAging.optional_due_date')) ?></label>
            <input class="form-control" type="date" id="due_date" name="due_date"
                   min="<?= esc(substr($invoice['opened_at'], 0, 10), 'attr') ?>"
                   value="<?= esc($invoice['due_date'] ?? '', 'attr') ?>">
        </div>
        <div class="form-group">
            <label for="due_date_reason"><?= esc(lang('ReceivableAging.reason')) ?></label>
            <input class="form-control" type="text" id="due_date_reason" name="reason" maxlength="250" required>
        </div>
        <button class="btn btn-primary" type="submit"><?= esc(lang('Common.submit')) ?></button>
    <?= form_close() ?>
<?php endif ?>
<h3><?= esc(lang('ReceivableAging.history')) ?></h3>
<div class="table-responsive">
    <table class="table table-striped">
        <thead><tr>
            <th scope="col"><?= esc(lang('Receivables.date')) ?></th>
            <th scope="col"><?= esc(lang('ReceivableAging.actor')) ?></th>
            <th scope="col"><?= esc(lang('ReceivableAging.previous_due_date')) ?></th>
            <th scope="col"><?= esc(lang('ReceivableAging.due_date')) ?></th>
            <th scope="col"><?= esc(lang('ReceivableAging.reason')) ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($history as $change): ?>
            <tr>
                <td><?= esc($change['changed_at']) ?></td>
                <td><?= esc(html_entity_decode(trim($change['first_name'] . ' ' . $change['last_name']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?> (#<?= (int) $change['employee_id'] ?>)</td>
                <td><?= esc($change['previous_due_date'] ?? lang('ReceivableAging.undated')) ?></td>
                <td><?= esc($change['new_due_date'] ?? lang('ReceivableAging.undated')) ?></td>
                <td><?= esc($change['reason']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</div>
<?= view('partial/footer') ?>
