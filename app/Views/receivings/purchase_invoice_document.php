<?php use App\Libraries\PurchasePrint; ?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<main class="pos-stock-page recv-workspace pos-workspace pos-section-page" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" aria-labelledby="purchase-document-title">
    <?= view('receivings/workspace_heading', [
        'headingId'=>'purchase-document-title','sectionKey'=>!empty($backQuickId) || !$canOpenPayables ? 'quick' : 'payables',
        'heading'=>esc(PurchasePrint::label('invoice')) . ' · <bdi>' . esc($invoice['invoice_reference']) . '</bdi>',
        'backPath'=>!empty($backQuickId) ? 'quick_receipts/view/' . (int) $backQuickId : ($canOpenPayables ? 'supplier-payables/invoice/' . (int) $invoice['invoice_id'] : 'quick_receipts'),
        'backLabel'=>!empty($backQuickId) || !$canOpenPayables ? esc(lang('ReceivingUi.nav_quick')) : esc(lang('SupplierPayables.details')),
    ]) ?>
    <section class="pw-panel">
        <div class="pw-actions">
            <span class="pos-stock-badge"><?= esc(lang('PurchaseFx.invoice_' . $invoice['status'])) ?></span>
            <strong><?= esc($invoice['company_name']) ?></strong>
            <bdi><?= esc($invoice['invoice_date']) ?></bdi>
        </div>
        <?= view('partial/pos_receipt_print', [
            'nativeReceipt'=>$nativeReceipt ?? null,
            'errorText'=>PurchasePrint::label('error'),
            'filename'=>'purchase-invoice-' . (int) $invoice['invoice_id'] . '.pdf',
        ]) ?>
    </section>
    <?php foreach (($nativeReceipt['sections'] ?? []) as $index => $section): ?>
        <?php if ($section['type'] === 'summary'): ?>
            <section class="pw-panel">
                <dl class="recv-voucher">
                    <?php foreach ($section['values'] as [$label,$value]): ?>
                        <dt><?= esc($label) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd>
                    <?php endforeach ?>
                </dl>
            </section>
        <?php elseif ($section['type'] === 'table'): ?>
            <section class="pw-panel">
                <div class="table-responsive pos-data-viewport">
                    <table class="table table-striped table-bordered pos-data-table" data-pos-grid="style">
                        <thead><tr><?php foreach ($section['columns'] as $column): ?><th scope="col"><?= esc($column) ?></th><?php endforeach ?></tr></thead>
                        <tbody>
                        <?php foreach ($section['rows'] as $row): ?>
                            <tr><?php foreach ($row as $column => $cell): ?><td><bdi><?= nl2br(esc($cell)) ?></bdi></td><?php endforeach ?></tr>
                        <?php endforeach ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($section['rows'] === []): ?><p><?= esc($section['empty'] ?? '') ?></p><?php endif ?>
            </section>
        <?php elseif ($section['type'] === 'text'): ?>
            <p class="alert alert-info"><?= esc($section['text']) ?></p>
        <?php endif ?>
    <?php endforeach ?>
</main>
<?= view('partial/footer') ?>
