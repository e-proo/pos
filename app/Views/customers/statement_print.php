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
$filter = $all ? ['range' => 'all'] : ['from' => $from, 'to' => $to];
$flatOptions = ['layout' => 'table', 'columns' => implode(',', array_keys($columns)), 'q' => $search, 'sort' => $sort, 'direction' => $direction];
$modeOptions = $layout === 'table' ? $flatOptions : [];
$periodOptions = $filter;
$filter += ['items' => (int) $itemized] + $modeOptions;
$modeUrl = static fn (array $options): string => esc($statementUrl . '?' . http_build_query($periodOptions + $options), 'attr');
$exportUrl = static fn (string $format): string => esc($statementUrl . '?' . http_build_query($filter + ['format' => $format]), 'attr');
?>
<?= view('partial/header', ['pageTitle' => lang('Receivables.statement'), 'responsivePage' => true]) ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-customer-statement.css'), 'attr') ?>">
<main class="pos-workspace customer-statement" aria-labelledby="statement-heading">
    <header class="print-header pw-head customer-statement-heading">
        <div>
            <?php if ($storeName !== ''): ?><p class="statement-store"><?= esc($storeName) ?></p><?php endif ?>
            <h1 id="statement-heading"><?= esc(lang('Receivables.statement')) ?></h1>
            <p class="statement-name"><bdi><?= esc($customerName) ?></bdi></p>
        </div>
        <?php if ($period !== null): ?>
            <div class="pw-actions statement-export-actions print_hide">
                <button class="pw-btn" type="button" id="print-statement" aria-haspopup="dialog"><?= $label('print') ?></button>
                <?php if ($xlsxEnabled): ?>
                    <a class="pw-btn pw-secondary statement-export-excel" href="<?= $exportUrl('xlsx') ?>"><?= esc(lang('CustomerActivity.xlsx')) ?></a>
                <?php endif ?>
                <?php if (TableExportPolicy::showsExtraFormats()): ?>
                    <a class="pw-btn pw-secondary" href="<?= $exportUrl('csv') ?>"><?= esc(lang('CustomerActivity.csv')) ?></a>
                <?php endif ?>
            </div>
        <?php endif ?>
    </header>
    <?= view('customers/workspace_nav', ['section' => 'account_statement', 'customerId' => $customerId]) ?>
    <section class="controls pw-panel print_hide" aria-label="<?= esc(lang('ReceivableStatement.period_statement'), 'attr') ?>">
        <div class="statement-options">
            <div class="statement-periods" role="group" aria-label="<?= esc(lang('ReceivableStatement.period_statement'), 'attr') ?>">
                <?php foreach (['week' => date('Y-m-d', strtotime('-6 days')), 'month' => date('Y-m-01')] as $shortcut => $start): ?>
                    <a class="pw-btn pw-secondary" href="<?= esc($statementUrl . '?' . http_build_query(['from' => $start, 'to' => $today, 'items' => (int) $itemized] + $modeOptions), 'attr') ?>"<?= !$all && $from === $start && $to === $today ? ' aria-current="page"' : '' ?>><?= esc(lang('CustomerExperience.' . $shortcut)) ?></a>
                <?php endforeach ?>
                <a class="pw-btn pw-secondary" href="<?= esc($statementUrl . '?' . http_build_query(['range' => 'all', 'items' => (int) $itemized] + $modeOptions), 'attr') ?>"<?= $all ? ' aria-current="page"' : '' ?>><?= $label('all') ?></a>
            </div>
            <div class="statement-modes" role="group" aria-label="<?= esc(lang('Receivables.statement'), 'attr') ?>">
                <a class="pw-btn pw-secondary" href="<?= $modeUrl(['items' => 0]) ?>"<?= !$itemized ? ' aria-current="page"' : '' ?>><?= esc(lang('AccountPayment.summary')) ?></a>
                <a class="pw-btn pw-secondary" href="<?= $modeUrl(['items' => 1]) ?>"<?= $itemized && $layout !== 'table' ? ' aria-current="page"' : '' ?>><?= esc(CustomerStatementFlat::label('invoices')) ?></a>
                <a class="pw-btn pw-secondary" href="<?= $modeUrl(['items' => 1] + $flatOptions) ?>"<?= $itemized && $layout === 'table' ? ' aria-current="page"' : '' ?>><?= esc(CustomerStatementFlat::label('flat')) ?></a>
            </div>
        </div>
        <form class="pw-fields statement-date-form" method="get" action="<?= esc($statementUrl, 'attr') ?>">
            <input type="hidden" name="items" value="<?= (int) $itemized ?>">
            <?php foreach ($modeOptions as $name => $value): ?><input type="hidden" name="<?= esc($name, 'attr') ?>" value="<?= esc($value, 'attr') ?>"><?php endforeach ?>
            <label><?= $label('from') ?>
                <input class="form-control" name="from" type="date" required value="<?= esc($all ? date('Y-m-01') : $from, 'attr') ?>" max="<?= esc($today, 'attr') ?>">
            </label>
            <label><?= $label('to') ?>
                <input class="form-control" name="to" type="date" required value="<?= esc($to, 'attr') ?>" max="<?= esc($today, 'attr') ?>">
            </label>
            <button class="pw-btn" type="submit"><?= $label('show') ?></button>
        </form>
    </section>
    <?php if ($period === null): ?>
        <p class="notice" role="alert"><?= ($state ?? '') === 'item_limit' ? esc(lang('AccountPayment.limit')) : $label($state ?? 'invalid_period') ?></p>
    <?php else: ?>
        <p class="statement-period-caption">
            <?php if ($all): ?><?= $label('all') ?><?php else: ?><?= $label('from') ?> <bdi><?= esc($from) ?></bdi><?php endif ?>
            <?= $label('to') ?> <bdi><?= esc($to) ?></bdi> · <?= esc(lang($itemized ? 'AccountPayment.details' : 'AccountPayment.summary')) ?>
            <?php if ($currencyCode !== ''): ?><bdi>(<?= esc($currencyCode) ?>)</bdi><?php endif ?>
        </p>
        <?php if ($flat !== null): ?>
            <?= view('customers/statement_flat', compact('flat', 'money', 'flatMoney', 'currencyCode', 'statementUrl', 'periodOptions', 'flatOptions', 'columns', 'search', 'sort', 'direction', 'page', 'receiptPage')) ?>
        <?php else: ?>
        <dl class="summary statement-totals">
            <div><dt><?= esc(lang('AccountPayment.period_start')) ?></dt><dd id="opening-balance"><bdi><?= $money($period['opening']) ?></bdi></dd></div>
            <div><dt><?= esc(lang('AccountPayment.debts')) ?></dt><dd><bdi><?= $money($period['totals']['invoice']) ?></bdi></dd></div>
            <?php if (bccomp($period['totals']['opening_entry'], '0', 2) > 0): ?>
                <div><dt><?= esc(lang('AccountPayment.opening_entries')) ?></dt><dd><bdi><?= $money($period['totals']['opening_entry']) ?></bdi></dd></div>
            <?php endif ?>
            <div><dt><?= esc(lang('Receivables.collected')) ?></dt><dd><bdi><?= $money($period['totals']['collection']) ?></bdi></dd></div>
            <div><dt><?= esc(lang('Receivables.credited')) ?></dt><dd><bdi><?= $money($period['totals']['return']) ?></bdi></dd></div>
            <div class="statement-closing"><dt><?= $label('closing') ?></dt><dd id="closing-balance"><bdi><?= $money($period['closing']) ?></bdi></dd></div>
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
                    <?php foreach ($period['entries'] as $entry): ?>
                        <?php $ref = CustomerStatementExport::reference($entry); ?>
                        <tr role="row" data-kind="<?= esc($entry['kind'], 'attr') ?>">
                            <td role="cell"><span class="movement-label" aria-hidden="true"><?= esc(lang('Receivables.date')) ?></span><time datetime="<?= esc(str_replace(' ', 'T', $entry['occurred_at']), 'attr') ?>"><bdi><?= esc($entry['occurred_at']) ?></bdi></time></td>
                            <td role="cell"><span class="movement-label" aria-hidden="true"><?= $label('type') ?></span><?= esc(CustomerStatementExport::kindLabel($entry['kind'])) ?></td>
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
                            <td role="cell" class="numeric"><span class="movement-label" aria-hidden="true"><?= $label('amount') ?></span><bdi><?= $money($entry['amount']) ?></bdi></td>
                            <td role="cell" class="numeric"><span class="movement-label" aria-hidden="true"><?= $label('running') ?></span><bdi><?= $money($entry['balance']) ?></bdi></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            </section>
        <?php endif ?>
        <?php if (!empty($purchases)): ?>
            <?= view('customers/statement_items', compact('purchases', 'money')) ?>
        <?php endif ?>
        <?php endif ?>
    <?php endif ?>
</main>
<?php if ($period !== null): ?>
    <?= view('customers/statement_pdf_dialog', [
        'pdfDataUrl' => $statementUrl . '?' . http_build_query($periodOptions + ['format' => 'pdf-data'] + $modeOptions),
        'itemized' => $itemized,
    ]) ?>
    <script src="<?= esc(base_url('js/pos-statement-pdf.js'), 'attr') ?>" defer></script>
<?php endif ?>
<?= view('partial/footer') ?>
