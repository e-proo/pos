<?php
$t = static fn(string $key): string => esc(lang('SupplierPayables.' . $key));
?>
<?= view('partial/header') ?>
<section class="pos-stock-page pos-stock-quick" aria-labelledby="supplier-payables-title">
    <header>
        <h1 id="supplier-payables-title"><?= $t('title') ?></h1>
        <p><?= $t('intro') ?></p>
        <?= anchor('receivings', $t('back'), ['class' => 'btn btn-default']) ?>
    </header>
    <?php if ($rows === []): ?><p><?= $t('none') ?></p><?php endif ?>
    <?php foreach ($rows as $row): ?>
        <article class="pos-stock-module">
            <h2><?= esc($row['company_name']) ?> · <bdi><?= esc($row['invoice_reference']) ?></bdi></h2>
            <p><bdi><?= esc($row['invoice_total'] . ' ' . $row['currency_code']) ?></bdi> · <time><?= esc($row['invoice_date']) ?></time></p>
            <p><?= $row['terms_id'] === null ? $t('unopened') : $t('opened') ?></p>
            <?= anchor('supplier-payables/invoice/' . (int) $row['invoice_id'], $t('details'), ['class' => 'btn btn-primary']) ?>
        </article>
    <?php endforeach ?>
    <nav class="pos-stock-actions" aria-label="<?= $t('pages') ?>">
        <?php if ($page > 1): ?><?= anchor('supplier-payables?page=' . ($page - 1) . '&supplier=' . $supplier, $t('previous'), ['class' => 'btn btn-default']) ?><?php endif ?>
        <?php if ($more): ?><?= anchor('supplier-payables?page=' . ($page + 1) . '&supplier=' . $supplier, $t('next'), ['class' => 'btn btn-default']) ?><?php endif ?>
    </nav>
</section>
<?= view('partial/footer') ?>
