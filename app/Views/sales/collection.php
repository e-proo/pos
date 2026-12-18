<?= view('partial/header') ?>
<section class="pos-credit">
<header class="pos-credit-hero"><div><h2><?= lang('Collections.title') ?></h2>
<p class="pos-credit-kicker"><?= lang('Collections.sale') ?>: <?= esc($debt['sale_id']) ?> |
   <?= lang('Collections.customer') ?>: <?= esc($debt['customer_id']) ?></p>
</div><dl class="pos-credit-kpis"><div><dt><?= lang('Collections.balance') ?></dt><dd><bdi><?= esc($debt['balance']) ?></bdi></dd></div></dl></header>
<?php if (bccomp($debt['balance'], '0', 2) > 0): ?>
    <?= form_open('collections/collect/' . $debt['sale_id'], ['class' => 'pos-credit-entry']) ?>
        <input type="hidden" name="request_key" value="<?= esc($requestKey, 'attr') ?>">
        <label for="collection-amount"><?= lang('Collections.cash_amount') ?></label>
        <input class="form-control" inputmode="decimal" id="collection-amount" name="amount" type="number" min="0.01" step="0.01"
               max="<?= esc($debt['balance'], 'attr') ?>" required>
        <button class="btn btn-primary" type="submit"><?= lang('Collections.record') ?></button>
    <?= form_close() ?>
<?php endif ?>
</section>
<?= view('partial/footer') ?>
