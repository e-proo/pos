<?php
use App\Libraries\CustomerStatementExport;
$label = static fn (string $key): string => esc(CustomerStatementExport::label($key));
?>
<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?php ob_start(); ?>
    <?php if (!empty($canOpenBalances)): ?>
        <a class="pw-btn pw-secondary print_hide" href="<?= esc(site_url('opening-balances?customer=' . (int) $customerId), 'attr') ?>"><?= esc(lang('OpeningBalances.add_debt')) ?></a>
    <?php endif ?>
    <?php if ($canExport): ?>
        <div class="pw-actions statement-export-actions print_hide">
            <button class="pw-btn" type="button" id="print-statement" aria-haspopup="dialog"><?= $label('print') ?></button>
            <?php if ($xlsxEnabled): ?><a class="pw-btn pw-secondary statement-export-excel" href="<?= $exportUrl('xlsx') ?>"><?= esc(lang('CustomerActivity.xlsx')) ?></a><?php endif ?>
            <?php if ($csvEnabled): ?><a class="pw-btn pw-secondary" href="<?= $exportUrl('csv') ?>"><?= esc(lang('CustomerActivity.csv')) ?></a><?php endif ?>
        </div>
    <?php endif ?>
    <?php $accountActions = ob_get_clean(); ?>
    <?= view('customers/workspace_nav', ['section' => $accountTab ?? 'summary', 'customerId' => $customerId, 'customerName' => $customerName, 'periodOptions' => $periodOptions ?? [], 'headingId' => 'statement-heading', 'actionsHtml' => $accountActions]) ?>
    <header class="print-header pos-section-print-heading">
        <?php if (!empty($storeName)): ?><p class="statement-store"><?= esc($storeName) ?></p><?php endif ?>
        <h1><?= esc(lang('Receivables.statement')) ?></h1>
        <p class="statement-name"><bdi><?= esc($customerName) ?></bdi></p>
    </header>
<?php else: ?>
<header class="print-header pw-head customer-statement-heading">
    <div>
        <?php if (!empty($storeName)): ?><p class="statement-store"><?= esc($storeName) ?></p><?php endif ?>
        <h1 id="statement-heading"><?= esc(lang('Receivables.statement')) ?></h1>
        <p class="statement-name"><bdi><?= esc($customerName) ?></bdi></p>
    </div>
    <?php if (!empty($canOpenBalances)): ?>
        <a class="pw-btn pw-secondary print_hide" href="<?= esc(site_url('opening-balances?customer=' . (int) $customerId), 'attr') ?>"><?= esc(lang('OpeningBalances.add_debt')) ?></a>
    <?php endif ?>
    <?php if ($canExport): ?>
        <div class="pw-actions statement-export-actions print_hide">
            <button class="pw-btn" type="button" id="print-statement" aria-haspopup="dialog"><?= $label('print') ?></button>
            <?php if ($xlsxEnabled): ?><a class="pw-btn pw-secondary statement-export-excel" href="<?= $exportUrl('xlsx') ?>"><?= esc(lang('CustomerActivity.xlsx')) ?></a><?php endif ?>
            <?php if ($csvEnabled): ?><a class="pw-btn pw-secondary" href="<?= $exportUrl('csv') ?>"><?= esc(lang('CustomerActivity.csv')) ?></a><?php endif ?>
        </div>
    <?php endif ?>
</header>
<?= view('customers/workspace_nav', ['section' => $accountTab ?? 'summary', 'customerId' => $customerId, 'customerName' => $customerName, 'periodOptions' => $periodOptions ?? []]) ?>
<?php endif ?>
