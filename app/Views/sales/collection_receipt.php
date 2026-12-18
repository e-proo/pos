<?= view('partial/header') ?>
<section class="pos-credit pos-credit-receipt">
    <header class="pos-credit-hero"><h2><?= lang('Collections.receipt') ?> #<?= esc($receipt['receipt_id']) ?></h2></header>
    <dl class="pos-credit-detail">
        <dt><?= esc(lang(!empty($receipt['opening_id']) ? 'OpeningBalances.record' : 'Collections.sale')) ?></dt><dd><?= esc($receipt['invoice_number'] ?: 'POS ' . $receipt['sale_id']) ?></dd>
        <dt><?= lang('Collections.customer') ?></dt><dd><?= esc($receipt['customer_id']) ?></dd>
        <dt><?= lang('Collections.cash_amount') ?></dt><dd><?= esc($receipt['amount']) ?></dd>
        <dt><?= lang('Collections.balance') ?></dt><dd><?= esc($receipt['balance_after']) ?></dd>
        <dt><?= lang('Collections.recorded_at') ?></dt><dd><bdi><?= esc($receipt['received_at']) ?></bdi></dd>
        <dt><?= lang('Collections.collector') ?></dt><dd><?= esc($receipt['employee_id']) ?></dd>
    </dl>
    <button class="btn btn-default hidden-print" type="button" onclick="window.print()"><?= lang('Collections.print') ?></button>
</section>
<?= view('partial/footer') ?>
