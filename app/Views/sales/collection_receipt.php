<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<?php
$store = config('OSPOS')->settings;
$correction = $receipt['correction_of'] ?? null;
$reversed = bccomp($receipt['amount'], '0', 2) < 0;
$kind = $reversed ? 'CollectionCorrections.' . (($correction['mode'] ?? '') === 'refund' ? 'returned' : 'reversal')
    : ($correction ? 'CollectionCorrections.replacement' : 'Collections.receipt');
?>
<style>
    .pos-credit-receipt .receipt-parts { table-layout: fixed; overflow-wrap: anywhere; }
    .pos-credit-receipt .receipt-parts :is(th,td) { text-align: start; }
    @media print {
        .pos-credit-receipt { max-width: 165mm; margin: 0 auto; padding-block-start: 10mm; font-size: 11pt; }
        .pos-credit-receipt .pos-credit-hero { border-bottom: 2px solid; padding: 8mm 0 2mm !important; }
        .pos-credit-receipt .pos-credit-hero h2 { margin: 0 0 2mm; }
        .pos-credit-receipt .pos-credit-detail { display: grid; grid-template-columns: 42% 58%; margin-block: 4mm; }
        .pos-credit-receipt .pos-credit-detail :is(dt,dd) { border-bottom: 1px solid #aaa; padding-block: 2mm; margin: 0; overflow-wrap: anywhere; }
        .pos-credit-receipt .credit-balance { font-size: 13pt; font-weight: bold; }
        .pos-credit-receipt h3 { font-size: 13pt; break-after: avoid; }
        .pos-credit-receipt .receipt-parts :is(th,td) { border-bottom: 1px solid; }
        .pos-credit-receipt tr { break-inside: avoid; }
    }
</style>
<section class="pos-credit pos-credit-receipt customer-credit-workspace">
    <header class="pos-credit-hero"><h2><?= esc(lang($kind)) ?> #<?= esc($receipt['receipt_id']) ?></h2>
        <span><?= esc($store['company'] ?? '') ?> <bdi><?= esc($store['currency_code'] ?? '') ?></bdi></span>
    </header>
    <?php if (!empty($receipt['corrected_by'])): ?>
        <p class="alert alert-warning" role="status"><?= esc(lang('CollectionCorrections.corrected')) ?> ·
            <a href="<?= esc(site_url('collections/receipt/'.$receipt['corrected_by']['reversal_receipt_id']),'attr') ?>">#<?= (int)$receipt['corrected_by']['reversal_receipt_id'] ?></a>
            <?php if ($receipt['corrected_by']['replacement_receipt_id']): ?> · <a href="<?= esc(site_url('collections/receipt/'.$receipt['corrected_by']['replacement_receipt_id']),'attr') ?>"><?= esc(lang('CollectionCorrections.replacement')) ?> #<?= (int)$receipt['corrected_by']['replacement_receipt_id'] ?></a><?php endif ?>
        </p>
    <?php endif ?>
    <?php if ($correction): ?>
        <div class="pw-panel"><h3><?= esc(lang('CollectionCorrections.audit')) ?></h3>
            <a href="<?= esc(site_url('collections/receipt/'.$correction['original_receipt_id']),'attr') ?>"><?= esc(lang('CollectionCorrections.original')) ?> #<?= (int)$correction['original_receipt_id'] ?></a>
            <?php if (!empty($canAuditCorrection)): ?><p><?= esc($correction['reason']) ?></p><?php endif ?><p><?= esc(lang('CollectionCorrections.'.($correction['scope']==='refund'?'payout':$correction['scope']))) ?></p>
        </div>
    <?php endif ?>
    <dl class="pos-credit-detail">
        <?php if (!isset($receipt['allocations'])): ?>
        <dt><?= esc(lang(!empty($receipt['opening_id']) ? 'OpeningBalances.record' : 'Collections.sale')) ?></dt><dd><?= esc($receipt['invoice_number'] ?: (!empty($receipt['opening_id']) ? '#' . $receipt['opening_id'] : 'POS ' . $receipt['sale_id'])) ?></dd>
        <?php endif ?>
        <dt><?= esc(lang('ReceivableAging.name')) ?></dt><dd><bdi><?= esc(trim(($receipt['first_name'] ?? '') . ' ' . ($receipt['last_name'] ?? ''))) ?></bdi> (#<?= (int) $receipt['customer_id'] ?>)</dd>
        <dt><?= esc(lang('CustomerCollectionWorkspace.before')) ?></dt><dd><bdi><?= esc(bcadd($receipt['balance_after'], $receipt['amount'], 2)) ?></bdi></dd>
        <dt><?= esc(lang('Collections.channel')) ?></dt><dd><?= esc(lang(($receipt['channel'] ?? 'cash') === 'bank' ? 'SalesCheckout.bank_transfer' : 'Sales.cash')) ?></dd>
        <?php if (($receipt['channel'] ?? 'cash') === 'bank'): ?>
            <dt><?= esc(lang('Collections.reference')) ?></dt><dd><bdi><?= esc($receipt['reference_code']) ?></bdi></dd>
        <?php endif ?>
        <dt><?= esc(lang($reversed ? 'CollectionCorrections.' . (($correction['mode'] ?? '') === 'refund' ? 'refund_amount' : 'reversed_amount') : 'Collections.amount')) ?></dt><dd class="credit-balance"><bdi><?= esc($receipt['amount']) ?></bdi></dd>
        <dt><?= esc(lang('CustomerCollectionWorkspace.after')) ?></dt><dd class="credit-balance"><bdi><?= esc($receipt['balance_after']) ?></bdi></dd>
        <dt><?= lang('Collections.recorded_at') ?></dt><dd><bdi><?= esc($receipt['received_at']) ?></bdi></dd>
        <dt><?= lang('Collections.collector') ?></dt><dd><?= esc($receipt['employee_id']) ?></dd>
    </dl>
    <?php if (isset($receipt['allocations'])): ?>
        <h3><?= esc(lang('AccountPayment.distribution')) ?></h3>
        <table class="table table-striped receipt-parts">
            <thead><tr>
                <th><?= esc(lang('ReceivableStatement.reference')) ?></th>
                <th><?= esc(lang('Collections.amount')) ?></th>
                <th><?= esc(lang('Receivables.remaining')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($receipt['allocations'] as $part): ?>
                <tr>
                    <td><bdi><?= esc($part['opening_id'] ? lang('OpeningBalances.record') . ' ' . $part['source_ref'] : ($part['invoice_number'] ?: 'POS ' . $part['sale_id'])) ?></bdi></td>
                    <td><bdi><?= esc($part['amount']) ?></bdi></td>
                    <td><bdi><?= esc($part['balance_after']) ?></bdi></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
    <div class="pos-credit-actions hidden-print">
    <?php if (!empty($canCorrect)): ?>
        <details class="pw-disclosure"><summary class="btn btn-default"><?= esc(lang('CollectionCorrections.title')) ?></summary>
            <a class="btn btn-default" href="<?= esc(site_url('collections/correction/'.$receipt['receipt_id']),'attr') ?>"><?= esc(lang('CollectionCorrections.preview')) ?></a>
        </details>
    <?php endif ?>
    <?= view('partial/pos_receipt_print', [
        'nativeReceipt' => $nativeReceipt ?? null,
        'filename' => 'collection-receipt-' . (int) $receipt['receipt_id'] . '.pdf',
    ]) ?>
    <?php if (($canOpenCustomer ?? true) && !empty($receipt['customer_id'])): ?>
        <?= view('customers/flow_back', ['customerId' => (int) $receipt['customer_id']]) ?>
    <?php endif ?>
    </div>
</section>
<?= view('partial/footer') ?>
