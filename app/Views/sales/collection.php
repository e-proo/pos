<?= view('partial/header') ?>
<h2><?= lang('Collections.title') ?></h2>
<p><?= lang('Collections.sale') ?>: <?= esc($debt['sale_id']) ?> |
   <?= lang('Collections.customer') ?>: <?= esc($debt['customer_id']) ?></p>
<p><?= lang('Collections.balance') ?>: <?= esc($debt['balance']) ?></p>
<?php if (bccomp($debt['balance'], '0', 2) > 0): ?>
    <?= form_open('collections/collect/' . $debt['sale_id']) ?>
        <input type="hidden" name="request_key" value="<?= esc($requestKey, 'attr') ?>">
        <label for="collection-amount"><?= lang('Collections.cash_amount') ?></label>
        <input id="collection-amount" name="amount" type="number" min="0.01" step="0.01"
               max="<?= esc($debt['balance'], 'attr') ?>" required>
        <button class="btn btn-primary" type="submit"><?= lang('Collections.record') ?></button>
    <?= form_close() ?>
<?php endif ?>
<?= view('partial/footer') ?>
