<?php use App\Libraries\PurchasePrint;
$t = static fn(string $key): string => esc(lang('SupplierPayables.' . $key)); ?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace pos-workspace pos-section-page">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('partial/purchase_section_header', ['sectionKey' => 'payables', 'pageTitle' => lang('SupplierPayables.voucher') . ' #' . (int) $payment['payment_id']]) ?>
        <?= view('suppliers/account_nav', ['supplierId' => (int) $invoice['supplier_id'], 'supplierName' => $invoice['company_name'], 'active' => 'payables', 'documentLabel' => $invoice['invoice_reference'] . ' / #' . (int) $payment['payment_id']]) ?>
    <?php else: ?>
        <?= view('receivings/workspace_nav', ['sectionKey' => 'payables']) ?>
    <?php endif ?>
    <article class="pos-stock-module pw-panel recv-voucher">
        <h1><?= $payment['reversal_of_id'] === null ? $t('voucher') : $t('reversal') ?> #<?= (int) $payment['payment_id'] ?></h1>
        <dl>
            <dt><?= $t('supplier') ?></dt><dd><?= esc($invoice['company_name']) ?></dd>
            <dt><?= $t('invoice_ref') ?></dt><dd><bdi><?= esc($invoice['invoice_reference']) ?></bdi></dd>
            <dt><?= $t('payment_date') ?></dt><dd><time><?= esc($payment['payment_date']) ?></time></dd>
            <dt><?= $t('invoice_amount') ?></dt><dd><bdi><?= esc($payment['invoice_amount'] . ' ' . $invoice['currency_code']) ?></bdi></dd>
            <dt><?= $t('payment_amount') ?></dt><dd><bdi><?= esc($payment['payment_amount'] . ' ' . $payment['payment_currency']) ?></bdi></dd>
            <dt><?= $t('actual_yer_voucher') ?></dt><dd><bdi><?= esc($payment['actual_yer_amount'] . ' YER') ?></bdi></dd>
            <dt><?= $t('method') ?></dt><dd><?= $t($payment['payment_method']) ?> <?= $payment['cash_up_id'] === null ? '' : '#' . (int) $payment['cash_up_id'] ?></dd>
            <dt><?= $t('reference') ?></dt><dd><?= esc($payment['reference']) ?></dd>
            <?php if ($payment['reversal_of_id'] !== null): ?>
                <dt><?= $t('original_voucher') ?></dt><dd>#<?= (int) $payment['reversal_of_id'] ?></dd>
                <dt><?= $t('reason') ?></dt><dd><?= esc($payment['reason']) ?></dd>
            <?php endif ?>
        </dl>
        <nav class="pos-stock-actions print_hide">
            <?= anchor('supplier-payables/invoice/' . (int) $invoice['invoice_id'], $t('details'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?>
            <?= view('partial/pos_receipt_print', [
                'nativeReceipt'=>$nativeReceipt ?? null,
                'errorText'=>PurchasePrint::label('error'),
                'filename'=>'supplier-voucher-' . (int) $payment['payment_id'] . '.pdf',
            ]) ?>
        </nav>
    </article>
</section>
<?= view('partial/footer') ?>
