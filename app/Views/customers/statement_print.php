<?php
use App\Libraries\CustomerStatementExport;
use App\Libraries\CustomerStatementFlat;
use App\Libraries\TableExportPolicy;

$label = static fn (string $key): string => esc(CustomerStatementExport::label($key));
$settings = config('OSPOS')->settings;
$formatter = new NumberFormatter($settings['number_locale'], NumberFormatter::CURRENCY);
$precision = max(2, totals_decimals());
$formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $precision);
$formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $precision);
$formatter->setAttribute(NumberFormatter::GROUPING_USED, !empty($settings['thousands_separator']) ? 1 : 0);
$formatter->setSymbol(NumberFormatter::CURRENCY_SYMBOL, $settings['currency_symbol']);
$money = static fn (string $amount): string => esc($formatter->format((float) $amount));
$decimal = new NumberFormatter($settings['number_locale'], NumberFormatter::DECIMAL);
$decimal->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $precision);
$decimal->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $precision);
$decimal->setAttribute(NumberFormatter::GROUPING_USED, !empty($settings['thousands_separator']) ? 1 : 0);
$flatMoney = static fn (string $amount): string => esc($decimal->format((float) $amount));
$statementUrl = site_url('customers/statementPrint/' . $customerId);
$itemized = $itemized ?? false;
$periodOptions = $all ? ['range' => 'all'] : ['from' => $from, 'to' => $to];
$flatOptions = ['layout' => 'table', 'columns' => implode(',', array_keys($columns)), 'q' => $search, 'sort' => $sort, 'direction' => $direction];
$modeOptions = $layout === 'table' ? $flatOptions : ($splitWorkspace ? ['layout' => 'invoices'] : []);
$viewOptions = ['items' => (int) $itemized] + ($splitWorkspace ? ['tab' => $accountTab] : []) + ($itemized ? $modeOptions : []);
$filter = $periodOptions + $viewOptions;
$exportUrl = static fn (string $format): string => esc($statementUrl . '?' . http_build_query($filter + ['format' => $format]), 'attr');
$purchaseView = $layout === 'table' ? 'table' : 'invoices';
$csvEnabled = TableExportPolicy::showsExtraFormats();
?>
<?= view('partial/header', ['pageTitle' => lang('Receivables.statement'), 'responsivePage' => true]) ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-customer-statement.css'), 'attr') ?>">
<main class="pos-workspace customer-statement pos-section-page" aria-labelledby="statement-heading">
    <?= view('customers/account_workspace_header', compact('customerId', 'customerName', 'storeName', 'exportUrl', 'xlsxEnabled', 'csvEnabled', 'accountTab', 'periodOptions') + ['canExport' => $period !== null, 'canOpenBalances' => $canOpenBalances ?? false]) ?>
    <?php if (env('POS_MODERN_UI', 'on') === 'off'): ?><?= view('customers/account_workspace_tabs', compact('statementUrl', 'periodOptions', 'accountTab')) ?><?php endif ?>
    <?= view('customers/account_workspace_period', compact('statementUrl', 'periodOptions', 'viewOptions', 'all', 'from', 'to', 'today')) ?>
    <?php if ($accountTab === 'purchases'): ?>
        <?= view('customers/account_purchase_views', compact('statementUrl', 'periodOptions', 'purchaseView', 'flatOptions')) ?>
    <?php endif ?>
    <?php if ($period === null): ?>
        <p class="notice" role="alert"><?= ($state ?? '') === 'item_limit' ? esc(lang('AccountPayment.limit')) : $label($state ?? 'invalid_period') ?></p>
    <?php else: ?>
        <div class="account-section-heading">
        <p class="statement-period-caption">
            <?php if (!$splitWorkspace): ?>
                <?php if ($all): ?><?= $label('all') ?><?php else: ?><?= $label('from') ?> <bdi><?= esc($from) ?></bdi><?php endif ?>
                <?= $label('to') ?> <bdi><?= esc($to) ?></bdi> ·
            <?php endif ?>
            <?= esc(lang($itemized ? 'AccountPayment.details' : 'CustomerAccountWorkspace.summary')) ?>
            <?php if ($currencyCode !== ''): ?><bdi>(<?= esc($currencyCode) ?>)</bdi><?php endif ?>
        </p>
        <?php if ($accountTab === 'summary'): ?>
            <a class="pw-btn pw-secondary print_hide" href="<?= esc($statementUrl . '?' . http_build_query($periodOptions + ['tab'=>'aging']), 'attr') ?>"><?= esc(lang('CustomerAccountWorkspace.aging')) ?></a>
        <?php endif ?>
        </div>
        <?php if ($flat !== null): ?>
            <?= view('customers/statement_flat', compact('flat', 'money', 'flatMoney', 'currencyCode', 'statementUrl', 'periodOptions', 'flatOptions', 'columns', 'search', 'sort', 'direction', 'page', 'receiptPage', 'splitWorkspace')) ?>
        <?php else: ?>
        <?php if ($splitWorkspace && $accountTab === 'purchases'): ?>
            <?= view('customers/account_balance_ribbon', compact('period','statementUrl','periodOptions','flatMoney','currencyCode')) ?>
            <?php if ($purchases): ?>
                <?= view('customers/statement_items', ['purchases'=>array_slice($purchases,($page-1)*CustomerStatementFlat::PAGE_SIZE, CustomerStatementFlat::PAGE_SIZE),'money'=>$money]) ?>
                <?= view('customers/account_view_pager', ['currentPage'=>$page,'count'=>count($purchases),'pageKey'=>'page','url'=>$statementUrl,'options'=>$filter]) ?>
            <?php else: ?><p class="notice"><?= esc(lang('CustomerStatementPrint.no_purchases')) ?></p><?php endif ?>
        <?php else: ?>
        <dl class="summary statement-totals account-summary-kpis">
            <?php if ($splitWorkspace): ?>
            <div class="statement-closing"><dt><?= $label('closing') ?></dt><dd id="closing-balance"><bdi><?= $flatMoney($period['closing']) ?></bdi></dd></div>
            <?php endif ?>
            <div><dt><?= esc(lang('AccountPayment.period_start')) ?></dt><dd id="opening-balance"><bdi><?= $flatMoney($period['opening']) ?></bdi></dd></div>
            <?php if (!empty($purchaseSummary)): ?>
                <div><dt><?= esc(CustomerStatementFlat::label('purchase_total')) ?></dt><dd><bdi><?= $flatMoney($purchaseSummary['invoice_total']) ?></bdi></dd></div>
                <div><dt><?= esc(lang('CustomerActivity.paid_at_sale')) ?></dt><dd><bdi><?= $flatMoney($purchaseSummary['paid_at_sale']) ?></bdi></dd></div>
                <div><dt><?= esc(CustomerStatementFlat::label('refund')) ?></dt><dd><bdi><?= $purchaseSummary['cash_refunded'] === null ? '—' : $flatMoney($purchaseSummary['cash_refunded']) ?></bdi></dd></div>
            <?php endif ?>
            <div><dt><?= esc(lang('AccountPayment.debts')) ?></dt><dd><bdi><?= $flatMoney($period['totals']['invoice']) ?></bdi></dd></div>
            <?php if (bccomp($period['totals']['opening_entry'], '0', 2) > 0): ?>
                <div><dt><?= esc(lang('AccountPayment.opening_entries')) ?></dt><dd><bdi><?= $flatMoney($period['totals']['opening_entry']) ?></bdi></dd></div>
            <?php endif ?>
            <div><dt><?= esc(lang('Receivables.collected')) ?></dt><dd><bdi><?= $flatMoney($period['totals']['collection']) ?></bdi></dd></div>
            <div><dt><?= esc(lang('Receivables.credited')) ?></dt><dd><bdi><?= $flatMoney($period['totals']['return']) ?></bdi></dd></div>
            <?php if (!$splitWorkspace): ?>
            <div class="statement-closing"><dt><?= $label('closing') ?></dt><dd id="closing-balance"><bdi><?= $flatMoney($period['closing']) ?></bdi></dd></div>
            <?php endif ?>
        </dl>
        <?php if ($period['entries'] === [] && empty($purchases)): ?>
            <p class="notice"><?= $label('empty') ?></p>
        <?php elseif ($period['entries'] !== []): ?>
            <section class="pw-panel statement-movements" aria-labelledby="statement-movements-heading">
            <h2 id="statement-movements-heading"><?= esc(lang('CustomerActivity.history')) ?></h2>
            <div class="table-wrap">
                <table class="table table-striped statement-table" role="table" aria-label="<?= esc(lang('Receivables.statement'), 'attr') ?>">
                    <thead role="rowgroup"><tr role="row">
                        <th role="columnheader" scope="col"><?= esc(lang('Receivables.date')) ?></th>
                        <th role="columnheader" scope="col"><?= $label('type') ?></th>
                        <th role="columnheader" scope="col"><?= $label('reference') ?></th>
                        <th role="columnheader" scope="col" class="numeric"><?= $label('amount') ?></th>
                        <th role="columnheader" scope="col" class="numeric"><?= $label('running') ?></th>
                    </tr></thead>
                    <tbody role="rowgroup">
                    <?php foreach ($splitWorkspace ? array_slice($period['entries'],($ledgerPage-1)*CustomerStatementFlat::PAGE_SIZE,CustomerStatementFlat::PAGE_SIZE) : $period['entries'] as $entry): ?>
                        <?php $ref = CustomerStatementExport::reference($entry); ?>
                        <tr role="row" data-kind="<?= esc($entry['kind'], 'attr') ?>">
                            <td role="cell"><span class="movement-label" aria-hidden="true"><?= esc(lang('Receivables.date')) ?></span><time datetime="<?= esc(str_replace(' ', 'T', $entry['occurred_at']), 'attr') ?>"><bdi><?= esc($entry['occurred_at']) ?></bdi></time></td>
                            <td role="cell"><span class="movement-label" aria-hidden="true"><?= $label('type') ?></span><?= esc(CustomerStatementExport::kindLabel($entry['kind'], $entry)) ?></td>
                            <td role="cell" class="reference">
                                <span class="movement-label" aria-hidden="true"><?= $label('reference') ?></span>
                                <?php if (!in_array($entry['kind'], ['invoice', 'opening_entry'], true)): ?>
                                    <bdi><?= esc($ref['movement']) ?></bdi><br>
                                    <?php if ($entry['sale_id'] !== null || $entry['opening_id'] !== null): ?>
                                        <?= esc(lang($entry['sale_id'] === null ? 'OpeningBalances.record' : 'Receivables.invoice')) ?>:
                                    <?php endif ?>
                                <?php endif ?>
                                <bdi><?= esc($ref['original']) ?></bdi>
                            </td>
                            <td role="cell" class="numeric"><span class="movement-label" aria-hidden="true"><?= $label('amount') ?></span><bdi><?= $flatMoney($entry['amount']) ?></bdi></td>
                            <td role="cell" class="numeric"><span class="movement-label" aria-hidden="true"><?= $label('running') ?></span><bdi><?= $flatMoney($entry['balance']) ?></bdi></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <?php if ($splitWorkspace): ?><?= view('customers/account_view_pager', ['currentPage'=>$ledgerPage,'count'=>count($period['entries']),'pageKey'=>'ledger_page','url'=>$statementUrl,'options'=>$filter]) ?><?php endif ?>
            </section>
        <?php endif ?>
        <?php if (!empty($purchases)): ?>
            <?= view('customers/statement_items', compact('purchases', 'money')) ?>
        <?php endif ?>
        <?php endif ?>
        <?php endif ?>
    <?php endif ?>
</main>
<?php if ($period !== null): ?>
    <?= view('customers/statement_pdf_dialog', [
        'pdfDataUrl' => $statementUrl . '?' . http_build_query($periodOptions + ['format' => 'pdf-data'] + $viewOptions),
        'itemized' => $itemized,
    ]) ?>
    <script src="<?= esc(base_url('js/pos-statement-pdf.js'), 'attr') ?>" defer></script>
<?php endif ?>
<?= view('partial/footer') ?>
