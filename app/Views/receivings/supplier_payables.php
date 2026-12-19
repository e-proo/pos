<?php
$t = static fn(string $key): string => esc(lang('SupplierPayables.' . $key));
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace" aria-labelledby="supplier-payables-title">
<?= view('receivings/workspace_heading', ['headingId' => 'supplier-payables-title', 'sectionKey' => 'payables', 'heading' => $t('title'),
    'intro' => $t('intro'), 'backPath' => 'receivings']) ?>
    <?php if ($rows === []): ?><p class="recv-empty"><?= $t('none') ?></p><?php endif ?>
    <div class="recv-invoice-list">
    <?php foreach ($rows as $row): ?>
        <article class="recv-invoice">
            <div><h2><?= esc($row['company_name']) ?></h2>
                <p><bdi><?= esc($row['invoice_reference']) ?></bdi> · <time dir="ltr"><?= esc($row['invoice_date']) ?></time></p>
            </div>
            <div class="recv-invoice-amount"><strong><bdi><?= esc($row['invoice_total'] . ' ' . $row['currency_code']) ?></bdi></strong>
                <span class="pos-stock-badge" data-state="<?= $row['terms_id'] === null ? 'draft' : 'received' ?>"><?= $row['terms_id'] === null ? $t('unopened') : $t('opened') ?></span>
            </div>
            <?= anchor('supplier-payables/invoice/' . (int) $row['invoice_id'], $t('details'), ['class' => 'btn btn-primary']) ?>
        </article>
    <?php endforeach ?>
    </div>
    <nav class="pos-stock-actions" aria-label="<?= $t('pages') ?>">
        <?php if ($page > 1): ?><?= anchor('supplier-payables?page=' . ($page - 1) . '&supplier=' . $supplier, $t('previous'), ['class' => 'btn btn-default']) ?><?php endif ?>
        <?php if ($more): ?><?= anchor('supplier-payables?page=' . ($page + 1) . '&supplier=' . $supplier, $t('next'), ['class' => 'btn btn-default']) ?><?php endif ?>
    </nav>
</section>
<?= view('partial/footer') ?>
