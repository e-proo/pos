<?php
use App\Libraries\CustomerActivityReport as Report;

$l = static fn ($key) => esc(Report::label($key));
$wl = static fn ($key) => esc(lang('CustomerAccountWorkspace.' . $key));
$statementUrl = site_url('customers/statementPrint/' . $customerId);
$viewOptions = $activityOptions + compact('type','channel','search');
$link = static fn (array $changes): string => esc($statementUrl . '?' . http_build_query(array_replace(
    $periodOptions + $viewOptions + ['page' => $page], $changes)), 'attr');
$exportUrl = static fn (string $format): string => $link(['format'=>$format, 'page'=>1]);
$customerName = trim($customer->first_name . ' ' . $customer->last_name);
$storeName = config('OSPOS')->settings['company'] ?? '';
$settings = config('OSPOS')->settings;
$formatter = new NumberFormatter($settings['number_locale'], NumberFormatter::DECIMAL);
$formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, max(2, totals_decimals()));
$formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, max(2, totals_decimals()));
$formatter->setAttribute(NumberFormatter::GROUPING_USED, !empty($settings['thousands_separator']) ? 1 : 0);
$money = static fn ($amount) => $amount === null ? '—' : esc($formatter->format((float) $amount));
$purchaseView = 'documents';
?>
<?= view('partial/header', ['pageTitle'=>lang('Receivables.statement'), 'responsivePage'=>true]) ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-customer-statement.css'), 'attr') ?>">
<main class="pos-workspace customer-statement pos-section-page account-activity" aria-labelledby="statement-heading">
    <?= view('customers/account_workspace_header', compact('customerId', 'customerName', 'storeName', 'exportUrl', 'xlsxEnabled', 'csvEnabled', 'accountTab', 'periodOptions') + ['canExport' => true]) ?>
    <?php if (env('POS_MODERN_UI', 'on') === 'off'): ?><?= view('customers/account_workspace_tabs', compact('statementUrl', 'periodOptions', 'accountTab')) ?><?php endif ?>
    <?php if ($kind !== 'aging'): ?>
        <?= view('customers/account_workspace_period', compact('statementUrl','periodOptions','viewOptions','all','from','to','today')) ?>
    <?php endif ?>
    <?php if ($accountTab === 'purchases'): ?>
        <?= view('customers/account_purchase_views', compact('statementUrl','periodOptions','purchaseView')) ?>
        <nav class="account-document-kinds print_hide" aria-label="<?= $wl('documents') ?>">
            <?php foreach (['sales','returns'] as $option): ?>
                <a class="pw-btn pw-secondary" data-report-kind="<?= $option ?>" href="<?= esc($statementUrl . '?' . http_build_query($periodOptions + ['tab'=>'purchases','view'=>'documents','kind'=>$option]), 'attr') ?>"<?= $kind === $option ? ' aria-current="page"' : '' ?>><?= $l($option) ?></a>
            <?php endforeach ?>
        </nav>
    <?php elseif ($kind === 'aging'): ?>
        <div class="account-summary-tools print_hide"><a class="pw-btn pw-secondary" href="<?= esc($statementUrl . '?' . http_build_query($periodOptions + ['tab'=>'summary']), 'attr') ?>"><?= $wl('return_to_summary') ?></a></div>
    <?php endif ?>

    <section class="pw-panel account-report-panel" aria-labelledby="activity-heading">
        <header class="account-report-heading">
            <div><h2 id="activity-heading"><?= $l($kind) ?></h2><p><?= $l($kind . '_basis') ?></p></div>
            <?php if ($currency !== ''): ?><span class="account-report-currency"><bdi><?= esc($currency) ?></bdi></span><?php endif ?>
        </header>
        <?php if ($kind === 'aging'): ?>
            <p class="statement-flat-note"><?= $l('as_of') ?> <bdi><?= esc($today) ?></bdi></p>
            <dl class="summary statement-totals account-summary-kpis people-kpis">
                <?php foreach (Report::aging($history['rows'][0] ?? []) as $key => $value): ?>
                    <div data-aging="<?= esc($key, 'attr') ?>" class="<?= $key === 'balance' ? 'statement-closing' : '' ?>"><dt><?= esc(lang('ReceivableAging.' . $key)) ?></dt><dd><bdi><?= $money($value) ?></bdi></dd></div>
                <?php endforeach ?>
            </dl>
        <?php else: ?>
            <form class="account-report-filter people-activity-filter print_hide" action="<?= esc($statementUrl, 'attr') ?>" method="get">
                <?php foreach ($periodOptions + $activityOptions as $name => $value): ?><input type="hidden" name="<?= esc($name,'attr') ?>" value="<?= esc($value,'attr') ?>"><?php endforeach ?>
                <label class="account-filter-search"><?= $l('reference') ?><input class="form-control" type="search" name="search" maxlength="100" value="<?= esc($search,'attr') ?>"></label>
                <?php if ($kind === 'sales' || $kind === 'collections'): ?>
                    <?php $filterField = $kind === 'sales' ? 'type' : 'channel'; $selected = $kind === 'sales' ? $type : $channel; ?>
                    <label><?= $l($kind === 'sales' ? 'sale_type' : 'channel') ?><select class="form-control" name="<?= $filterField ?>">
                        <?php foreach ($kind === 'sales' ? ['all','paid','credit','mixed'] : ['all','cash','bank'] as $option): ?>
                            <option value="<?= $option ?>"<?= $selected === $option ? ' selected' : '' ?>><?= $l($option) ?></option>
                        <?php endforeach ?>
                    </select></label>
                <?php endif ?>
                <button class="pw-btn" type="submit"><?= $l('filter') ?></button>
                <a class="pw-btn pw-secondary" href="<?= esc($statementUrl . '?' . http_build_query($periodOptions+$activityOptions), 'attr') ?>"><?= $l('reset') ?></a>
            </form>
            <p class="account-summary-label"><?= $wl('filtered_totals') ?></p>
            <dl class="summary account-report-kpis people-kpis">
                <?php foreach ($history['summary'] as $key => $value): ?>
                    <div data-report-total="<?= esc($key,'attr') ?>"><dt><?= $l($key) ?></dt><dd><bdi><?= in_array($key,['count','unknown_returns'],true) ? esc((string)$value) : $money($value) ?></bdi></dd></div>
                <?php endforeach ?>
            </dl>
            <?php if (!$history['rows']): ?>
                <p class="notice" role="status"><?= $l('empty') ?></p>
            <?php else: ?>
                <div class="table-wrap account-report-table-wrap"><table class="table table-striped statement-table account-report-table" role="table" aria-label="<?= $l($kind) ?>">
                    <?php $fields = Report::columns($kind); ?>
                    <thead role="rowgroup"><tr role="row"><?php foreach ($fields as $field): ?><th scope="col" role="columnheader"><?= $l($field) ?></th><?php endforeach ?></tr></thead>
                    <tbody role="rowgroup">
                    <?php foreach ($history['rows'] as $entry): ?>
                        <tr role="row" class="people-activity-entry" data-document="<?= (int)$entry['id'] ?>">
                            <?php foreach ($fields as $field): ?>
                                <td role="cell" data-field="<?= esc($field,'attr') ?>" class="<?= in_array($field,['id','reference','reference_code','original_reference'],true) ? 'account-reference' : (Report::isNumeric($field) ? 'numeric' : '') ?>">
                                    <span class="movement-label" aria-hidden="true"><?= $l($field) ?></span>
                                    <?php if ($field === 'id' && $canDocument): ?>
                                        <a class="account-document-link" href="<?= esc(site_url(($kind==='collections'?'collections/receipt/':'sales/receipt/') . (int)$entry['id']),'attr') ?>" aria-label="<?= $l('document') ?> #<?= (int)$entry['id'] ?>"><bdi>#<?= (int)$entry['id'] ?></bdi><span class="glyphicon glyphicon-new-window" aria-hidden="true"></span></a>
                                    <?php elseif ($field === 'original_sale_id' && $canDocument && !empty($entry['original_sale_id'])): ?>
                                        <a class="account-document-link" href="<?= esc(site_url('sales/receipt/' . (int)$entry['original_sale_id']),'attr') ?>" aria-label="<?= $l('original_document') ?>"><bdi>#<?= (int)$entry['original_sale_id'] ?></bdi></a>
                                    <?php elseif (Report::isNumeric($field)): ?>
                                        <bdi><?= $money($entry[$field] ?? null) ?></bdi>
                                    <?php else: ?>
                                        <bdi><?= Report::cell($field,$entry) !== '' ? esc(Report::cell($field,$entry)) : '—' ?></bdi>
                                    <?php endif ?>
                                </td>
                            <?php endforeach ?>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table></div>
            <?php endif ?>
            <nav class="statement-flat-pages print_hide" aria-label="<?= $l('history') ?>">
                <span><?= $l('page') ?> <bdi><?= $page ?></bdi></span>
                <div class="pw-actions">
                    <?php if ($page > 1): ?><a class="pw-btn pw-secondary" href="<?= $link(['page'=>$page-1]) ?>"><?= $l('previous') ?></a><?php endif ?>
                    <?php if ($history['more'] && $page < 10000): ?><a class="pw-btn pw-secondary" href="<?= $link(['page'=>$page+1]) ?>"><?= $l('next') ?></a><?php endif ?>
                </div>
            </nav>
        <?php endif ?>
    </section>
</main>
<?= view('customers/statement_pdf_dialog', ['pdfDataUrl'=>$statementUrl . '?' . http_build_query($periodOptions+$viewOptions+['format'=>'pdf-data']), 'itemized'=>false, 'reportScope'=>true]) ?>
<script src="<?= esc(base_url('js/pos-statement-pdf.js'),'attr') ?>" defer></script>
<?= view('partial/footer') ?>
