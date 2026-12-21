<?= view('partial/header') ?>
<section class="pos-credit pos-credit-receipt">
    <header class="pos-credit-hero"><h2><?= lang('Collections.receipt') ?> #<?= esc($receipt['receipt_id']) ?></h2></header>
    <dl class="pos-credit-detail">
        <dt><?= esc(lang(!empty($receipt['opening_id']) ? 'OpeningBalances.record' : 'Collections.sale')) ?></dt><dd><?= esc($receipt['invoice_number'] ?: (!empty($receipt['opening_id']) ? '#' . $receipt['opening_id'] : 'POS ' . $receipt['sale_id'])) ?></dd>
        <dt><?= esc(lang('ReceivableAging.name')) ?></dt><dd><bdi><?= esc(trim(($receipt['first_name'] ?? '') . ' ' . ($receipt['last_name'] ?? ''))) ?></bdi> (#<?= (int) $receipt['customer_id'] ?>)</dd>
        <dt><?= esc(lang('CustomerCollectionWorkspace.before')) ?></dt><dd><bdi><?= esc(bcadd($receipt['balance_after'], $receipt['amount'], 2)) ?></bdi></dd>
        <dt><?= esc(lang('Collections.channel')) ?></dt><dd><?= esc(lang(($receipt['channel'] ?? 'cash') === 'bank' ? 'SalesCheckout.bank_transfer' : 'Sales.cash')) ?></dd>
        <?php if (($receipt['channel'] ?? 'cash') === 'bank'): ?>
            <dt><?= esc(lang('Collections.reference')) ?></dt><dd><bdi><?= esc($receipt['reference_code']) ?></bdi></dd>
        <?php endif ?>
        <dt><?= lang('Collections.amount') ?></dt><dd><bdi><?= esc($receipt['amount']) ?></bdi></dd>
        <dt><?= lang('Collections.balance') ?></dt><dd><bdi><?= esc($receipt['balance_after']) ?></bdi></dd>
        <dt><?= lang('Collections.recorded_at') ?></dt><dd><bdi><?= esc($receipt['received_at']) ?></bdi></dd>
        <dt><?= lang('Collections.collector') ?></dt><dd><?= esc($receipt['employee_id']) ?></dd>
    </dl>
    <button class="btn btn-default hidden-print" type="button" onclick="window.print()"><?= lang('Collections.print') ?></button>
</section>
<?= view('partial/footer') ?>
