<?php
$t = static fn(string $key): string => esc(lang('SupplierPayables.' . $key));
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace pos-workspace pos-section-page" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" aria-labelledby="supplier-payables-title">
<?= view('receivings/workspace_heading', ['headingId' => 'supplier-payables-title', 'sectionKey' => 'payables', 'heading' => $t('title'),
    'intro'                                           => $t('intro'), 'backPath' => 'receivings', 'supplierId' => $supplier, 'supplierName' => $rows[0]['company_name'] ?? '']) ?>
    <div class="pw-panel">
    <?php if ($rows === []): ?><p class="recv-empty"><?= $t('none') ?></p><?php endif ?>
    <?php if ($rows !== []): ?>
        <?= view('partial/pos_data_table', [
            'id' => 'supplier-invoices',
            'labelledBy' => 'supplier-payables-title',
            'mode' => 'page', 'exportUrl'=>site_url('supplier-payables').'?'.http_build_query(['supplier'=>$supplier,'format'=>'pdf-data']),
            'headers' => [
                'supplier' => $t('supplier'), 'reference' => $t('invoice_ref'), 'date' => $t('invoice_date'),
                'currency' => esc(lang('FxRetail.currency')), 'total' => $t('invoice_total'),
                'status' => esc(lang('PurchaseFx.invoice_state')), 'actions' => $t('details'),
            ],
            'rows' => array_map(static function (array $row) use ($t): array {
                $opened = $row['terms_id'] !== null;
                return [
                    'supplier' => '<strong>' . esc($row['company_name']) . '</strong>',
                    'reference' => '<bdi>' . esc($row['invoice_reference']) . '</bdi>',
                    'date' => '<time class="pos-table-date" dir="ltr">' . esc($row['invoice_date']) . '</time>',
                    'currency' => '<bdi>' . esc($row['currency_code']) . '</bdi>',
                    'total' => ['sort' => $row['invoice_total'], 'html' => '<bdi class="pos-table-money">' . esc($row['invoice_total']) . '</bdi>'],
                    'status' => '<span class="pos-stock-badge" data-state="' . ($opened ? 'received' : 'draft') . '">' . $t($opened ? 'opened' : 'unopened') . '</span>',
                    'actions' => anchor('supplier-payables/invoice/' . (int) $row['invoice_id'], $t('details'), ['class' => 'btn btn-primary pw-btn btn-sm']),
                ];
            }, $rows),
        ], ['saveData' => false]) ?>
    <?php endif ?>
    <nav class="pos-stock-actions" aria-label="<?= $t('pages') ?>">
        <?php if ($page > 1): ?><?= anchor('supplier-payables?page=' . ($page - 1) . '&supplier=' . $supplier, $t('previous'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?><?php endif ?>
        <?php if ($more): ?><?= anchor('supplier-payables?page=' . ($page + 1) . '&supplier=' . $supplier, $t('next'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?><?php endif ?>
    </nav>
    </div>
</section>
<?= view('partial/footer') ?>
