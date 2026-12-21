<?php
use App\Libraries\CustomerStatementExport;
use App\Libraries\TableExportPolicy;

$locale = current_language_code();
$rtl = in_array(strtolower(explode('-', $locale)[0]), ['ar', 'ckb', 'fa', 'he', 'ur'], true);
$label = static fn (string $key): string => esc(CustomerStatementExport::label($key));
$settings = config('OSPOS')->settings;
$formatter = new NumberFormatter($settings['number_locale'], NumberFormatter::CURRENCY);
$precision = max(2, totals_decimals());
$formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $precision);
$formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $precision);
$formatter->setAttribute(NumberFormatter::GROUPING_USED, !empty($settings['thousands_separator']) ? 1 : 0);
$formatter->setSymbol(NumberFormatter::CURRENCY_SYMBOL, $settings['currency_symbol']);
$money = static fn (string $amount): string => esc($formatter->format((float) $amount));
$statementUrl = site_url('customers/statementPrint/' . $customerId);
$itemized = $itemized ?? false;
$filter = $all ? ['range' => 'all'] : ['from' => $from, 'to' => $to];
$switchUrl = $statementUrl . '?' . http_build_query($filter + ['items' => (int) !$itemized]);
$filter['items'] = (int) $itemized;
$exportUrl = static fn (string $format): string => esc($statementUrl . '?' . http_build_query($filter + ['format' => $format]), 'attr');
?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $rtl ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex, nofollow">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc(lang('Receivables.statement')) ?></title>
    <style>
        :root { color: #172536; background: #eef2f5; font: 16px/1.5 system-ui, sans-serif; }
        body { margin: 0; }
        main { max-width: 65rem; margin: 1rem auto; padding: clamp(.8rem, 3vw, 2rem); background: white; }
        h1 { margin: .2rem 0; font-size: 1.8rem; }
        .meta { margin: .4rem 0; overflow-wrap: anywhere; }
        .controls, form { display: flex; align-items: end; gap: .8rem; flex-wrap: wrap; }
        .controls { padding-block: 1rem; border-block-end: 1px solid #9aa8b6; margin-block-end: 1rem; }
        label { display: grid; }
        input, button { font: inherit; padding: .35rem .55rem; }
        button { cursor: pointer; }
        .summary { display: flex; flex-wrap: wrap; gap: .5rem; margin: 1rem 0; }
        .summary div { padding: .45rem .65rem; border: 1px solid #9aa8b6; flex: 1 1 8rem; }
        dt { font-size: .86em; }
        dd { margin: 0; font-weight: 700; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: .94em; }
        th, td { border-block-end: 1px solid #aeb9c4; padding: .45rem; text-align: start; vertical-align: top; }
        th { border-block: 2px solid #526174; }
        .numeric { text-align: end; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .reference { overflow-wrap: anywhere; }
        .notice { padding: .6rem; border: 1px solid #9aa8b6; }
        .movement-label { display: none; }
        @media screen {
            *, *::before, *::after { box-sizing: border-box; }
            main { border-radius: 16px; }
            .controls :is(a, button, input) { min-block-size: 44px; }
            .controls a { display: inline-flex; align-items: center; color: #12664c; padding-inline: .5rem; }
            .controls :is(a[aria-current],button[type=submit]) { background: #12664c; color: white; border-radius: 8px; }
            .controls .statement-exports { background: #edf6f1; border-radius: 8px; padding-inline: .7rem; }
            .controls label { min-width: 0; }
            .statement-exports summary { min-block-size: 44px; align-content: center; cursor: pointer; }
            .statement-exports div { display: flex; flex-wrap: wrap; gap: .55rem; }
            .controls :is(button, input) { border: 1px solid #657e6e; border-radius: 8px; color: inherit; background: #fff; }
            .controls :is(a, button, input):focus-visible { outline: 3px solid #0e64c0; outline-offset: 3px; }
        }
        @media screen and (max-width: 560px) {
            main { margin: 0; border-radius: 0; }
            .controls form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); width: 100%; }
            .controls :is(label, input) { min-inline-size: 0; inline-size: 100%; }
            .controls form button { grid-column: 1 / -1; }
            .table-wrap { overflow: visible; }
            table { display: block; }
            thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
            tbody { display: grid; gap: .7rem; }
            tr { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .5rem; border: 1px solid #aeb9c4; border-radius: 10px; padding: .7rem; }
            td { display: block; min-width: 0; padding: 0; border: 0; overflow-wrap: anywhere; }
            td.reference { grid-column: 1 / -1; }
            td.numeric { text-align: start; white-space: normal; }
            .movement-label { display: block; font-size: .84em; color: #465e52; }
        }
        .statement-items article { margin-block: 1rem; border-block-start: 2px solid #12664c; overflow-wrap: anywhere; }
        .statement-items header { display: flex; gap: .6rem; flex-wrap: wrap; align-items: baseline; break-after: avoid; }
        .statement-items h3 { margin-block: .5rem; }
        .statement-items .summary { margin-block: .6rem; break-before: avoid; break-after: auto; }
        .statement-items .summary div { border: 0; background: #edf6f1; }
        .statement-items .value { font-variant-numeric: tabular-nums; }
        @page { size: A4; margin: 13mm; }
        @media print {
            :root { color: black; background: white; font-size: 10pt; }
            main { margin: 0; padding: 0; max-width: none; }
            .controls, body > :not(main) { display: none !important; }
            .table-wrap { overflow: visible; }
            thead { display: table-header-group; }
            tr, .summary div { break-inside: avoid; }
            .print-header, .summary { break-after: avoid; }
            th, td { padding: .2rem .3rem; }
            .summary { margin-block: .5rem; }
            .summary div { flex-basis: 26%; padding: .3rem .5rem; }
            .statement-items h2 { margin: .7rem 0 .3rem; break-after: avoid; }
            .statement-items p { margin: .25rem 0; break-after: avoid; }
            .statement-items article { margin-block: .6rem; }
            .statement-items h3 { margin-block: .3rem; }
            .statement-items .summary { margin-block: .25rem; }
        }
    </style>
</head>
<body>
<main>
    <div class="controls">
        <a href="<?= esc(site_url('customers/statement/' . $customerId), 'attr') ?>"><?= $label('back') ?></a>
        <form method="get" action="<?= esc($statementUrl, 'attr') ?>">
            <input type="hidden" name="items" value="<?= (int) $itemized ?>">
            <label><?= $label('from') ?>
                <input name="from" type="date" required value="<?= esc($all ? date('Y-m-01') : $from, 'attr') ?>" max="<?= esc($today, 'attr') ?>">
            </label>
            <label><?= $label('to') ?>
                <input name="to" type="date" required value="<?= esc($to, 'attr') ?>" max="<?= esc($today, 'attr') ?>">
            </label>
            <button type="submit"><?= $label('show') ?></button>
        </form>
        <?php foreach (['week' => date('Y-m-d', strtotime('-6 days')), 'month' => date('Y-m-01')] as $shortcut => $start): ?>
            <a href="<?= esc($statementUrl . '?' . http_build_query(['from' => $start, 'to' => $today, 'items' => (int) $itemized]), 'attr') ?>"<?= !$all && $from === $start && $to === $today ? ' aria-current="page"' : '' ?>><?= esc(lang('CustomerExperience.' . $shortcut)) ?></a>
        <?php endforeach ?>
        <a href="<?= esc($statementUrl . '?range=all&items=' . (int) $itemized, 'attr') ?>"<?= $all ? ' aria-current="page"' : '' ?>><?= $label('all') ?></a>
        <a class="statement-mode" href="<?= esc($switchUrl, 'attr') ?>"><?= esc(lang($itemized ? 'AccountPayment.summary' : 'AccountPayment.details')) ?></a>
        <?php if ($period !== null): ?>
            <details class="statement-exports">
                <summary><?= esc(lang('CustomerExperience.export_statement')) ?></summary>
                <div>
                    <button type="button" id="print-statement"><?= $label('print') ?></button>
                    <?php if ($xlsxEnabled): ?><a href="<?= $exportUrl('xlsx') ?>">Excel (XLSX)</a><?php endif ?>
                    <?php if (TableExportPolicy::showsExtraFormats()): ?><a href="<?= $exportUrl('csv') ?>">CSV</a><?php endif ?>
                </div>
            </details>
        <?php endif ?>
    </div>
    <div class="print-header">
        <?php if ($storeName !== ''): ?><p class="meta"><?= esc($storeName) ?></p><?php endif ?>
        <h1><?= esc(lang($itemized ? 'AccountPayment.details' : 'Receivables.statement')) ?></h1>
        <p class="meta"><bdi><?= esc($customerName) ?></bdi> <bdi dir="ltr">#<?= esc($customerId) ?></bdi></p>
    </div>
    <?php if ($period === null): ?>
        <p class="notice" role="alert"><?= ($state ?? '') === 'item_limit' ? esc(lang('AccountPayment.limit')) : $label($state ?? 'invalid_period') ?></p>
    <?php else: ?>
        <p class="meta">
            <?php if ($all): ?><?= $label('all') ?><?php else: ?><?= $label('from') ?> <bdi><?= esc($from) ?></bdi><?php endif ?>
            <?= $label('to') ?> <bdi><?= esc($to) ?></bdi>
            <?php if ($currencyCode !== ''): ?><bdi>(<?= esc($currencyCode) ?>)</bdi><?php endif ?>
        </p>
        <dl class="summary">
            <div><dt><?= esc(lang('AccountPayment.period_start')) ?></dt><dd id="opening-balance"><bdi><?= $money($period['opening']) ?></bdi></dd></div>
            <div><dt><?= esc(lang('AccountPayment.debts')) ?></dt><dd><bdi><?= $money($period['totals']['invoice']) ?></bdi></dd></div>
            <?php if (bccomp($period['totals']['opening_entry'], '0', 2) > 0): ?>
                <div><dt><?= esc(lang('AccountPayment.opening_entries')) ?></dt><dd><bdi><?= $money($period['totals']['opening_entry']) ?></bdi></dd></div>
            <?php endif ?>
            <div><dt><?= esc(lang('Receivables.collected')) ?></dt><dd><bdi><?= $money($period['totals']['collection']) ?></bdi></dd></div>
            <div><dt><?= esc(lang('Receivables.credited')) ?></dt><dd><bdi><?= $money($period['totals']['return']) ?></bdi></dd></div>
            <div><dt><?= $label('closing') ?></dt><dd id="closing-balance"><bdi><?= $money($period['closing']) ?></bdi></dd></div>
        </dl>
        <?php if ($period['entries'] === [] && empty($purchases)): ?>
            <p class="notice"><?= $label('empty') ?></p>
        <?php elseif ($period['entries'] !== []): ?>
            <div class="table-wrap">
                <table role="table" aria-label="<?= esc(lang('Receivables.statement'), 'attr') ?>">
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
        <?php endif ?>
        <?php if (!empty($purchases)): ?>
            <?= view('customers/statement_items', compact('purchases', 'money')) ?>
        <?php endif ?>
    <?php endif ?>
</main>
<?php if ($period !== null): ?>
    <script>document.getElementById('print-statement').addEventListener('click', () => window.print());</script>
<?php endif ?>
</body>
</html>
