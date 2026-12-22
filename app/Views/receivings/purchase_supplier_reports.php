<?php
$t = static fn (string $key): string => esc(lang('PurchaseSupplierReports.' . $key));
$locale = current_language_code();
$printFont = \App\Libraries\PrintFontPolicy::selected(config('OSPOS')->settings);
$direction = str_starts_with($locale, 'ar') ? 'rtl' : 'ltr';
$table = static function (string $section, array $columns, array $rows) use ($t, $print): void {
    ?>
    <section data-report-section="<?= esc($section, 'attr') ?>" class="report-section pw-panel" aria-labelledby="report-<?= esc($section, 'attr') ?>">
        <h2 id="report-<?= esc($section, 'attr') ?>"><?= $t($section) ?></h2>
        <?php if ($section === 'drawer'): ?><p><?= $t('drawer_note') ?></p><?php endif ?>
        <?php if ($section === 'aging'): ?><p><?= $t('estimates_note') ?></p><?php endif ?>
        <?php if ($rows === []): ?>
            <p><?= $t('empty') ?></p>
        <?php else: ?>
            <div class="report-overflow" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" tabindex="0" role="region" aria-labelledby="report-<?= esc($section, 'attr') ?>">
                <table class="table table-striped report-table" <?= $print ? '' : 'data-pos-grid="local"' ?> role="table" aria-labelledby="report-<?= esc($section, 'attr') ?>">
                    <thead role="rowgroup"><tr role="row"><?php foreach ($columns as $heading): ?><th role="columnheader" scope="col"><?= $t($heading) ?></th><?php endforeach ?></tr></thead>
                    <tbody role="rowgroup">
                    <?php foreach ($rows as $row): ?>
                        <tr role="row" data-supplier-id="<?= (int) ($row['supplier_id'] ?? 0) ?>" data-document-id="<?= (int) ($row['invoice_id'] ?? 0) ?>"
                            data-currency="<?= esc($row['currency'] ?? 'YER', 'attr') ?>" data-event="<?= esc($row['kind'] ?? '', 'attr') ?>">
                            <?php foreach ($columns as $key => $heading):
                                $value = $row[$key] ?? null;
                                $display = match ($key) {
                                    'kind', 'bucket' => $value === null ? '—' : $t($value),
                                    default => $value === null ? '—' : esc((string) $value),
                                };
                                if ($section === 'aging' && $key === 'estimate_yer' && $value === null) {
                                    $display = $t('missing');
                                }
                                ?>
                                <td role="cell"<?= is_numeric($value) ? ' data-sort-value="' . esc((string) $value, 'attr') . '"' : '' ?>><span class="report-label" aria-hidden="true"><?= $t($heading) ?></span><bdi data-amount="<?= esc($key, 'attr') ?>"><?= $display ?></bdi></td>
                            <?php endforeach ?>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        <?php endif ?>
    </section>
    <?php
};
?>
<?php if ($print): ?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $direction ?>" data-pos-print-font="<?= esc($printFont, 'attr') ?>">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $t('title') ?></title>
    <link rel="stylesheet" href="<?= esc(base_url('css/pos-supplier-reports.css'), 'attr') ?>">
    <?= view('partial/pos_print_font', ['printFont' => $printFont]) ?>
</head>
<body>
<?php else: ?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-supplier-reports.css'), 'attr') ?>">
<?php endif ?>
<main aria-labelledby="recv-report-title" class="pos-stock-page pos-supplier-report<?= $print ? '' : ' recv-workspace pos-workspace recv-report' ?>" dir="<?= $direction ?>">
    <?php if ($print): ?><h1 id="recv-report-title"><?= $t('title') ?></h1><p><?= $t('intro') ?></p>
    <?php else: ?><?= view('receivings/workspace_heading', ['headingId' => 'recv-report-title', 'sectionKey' => 'reports', 'heading' => $t('title'),
    'intro' => $t('intro'), 'backPath' => 'receivings']) ?><?php endif ?>
    <p class="<?= $print ? '' : 'sr-only' ?>"><bdi><?= esc($filters['from']) ?></bdi> – <bdi><?= esc($filters['through']) ?></bdi></p>
    <?php if ($print): ?>
        <button class="print_hide" type="button" onclick="window.print()"><?= $t('print_now') ?></button>
    <?php else: ?>
        <div class="recv-local-bar">
        <nav class="recv-section-nav recv-report-tabs print_hide" aria-label="<?= esc(lang('ReceivingUi.report_sections'), 'attr') ?>">
            <ul class="recv-subnav">
                <?php foreach ($sections as $section): ?>
                    <li><a data-report-tab="<?= esc($section, 'attr') ?>"
                        href="<?= esc(site_url('purchase-supplier-reports') . '?' . $query . '&tab=' . $section, 'attr') ?>"<?= $section === $activeSection ? ' aria-current="page"' : '' ?>>
                        <?= $t('tab_' . $section) ?>
                    </a></li>
                <?php endforeach ?>
            </ul>
        </nav>
        <div class="report-actions print_hide">
            <?= anchor('purchase-supplier-reports/print?' . $query, $t('print'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?>
            <?php if (\App\Libraries\TableExportPolicy::showsExtraFormats()): ?>
                <?= anchor('purchase-supplier-reports/export?' . $query, $t('export'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?>
            <?php endif ?>
        </div>
        </div>
        <form method="get" action="<?= esc(site_url('purchase-supplier-reports'), 'attr') ?>" class="report-filters pw-panel pw-fields print_hide">
            <input type="hidden" name="tab" value="<?= esc($activeSection, 'attr') ?>">
            <label><?= $t('from') ?><input class="form-control" type="date" name="from" required value="<?= esc($filters['from'], 'attr') ?>"></label>
            <label><?= $t('through') ?><input class="form-control" type="date" name="through" required value="<?= esc($filters['through'], 'attr') ?>"></label>
            <label><?= $t('supplier_id') ?><input class="form-control" name="supplier_id" inputmode="numeric" pattern="[1-9][0-9]{0,9}"
                list="purchase-report-suppliers" value="<?= esc($filters['supplier_id'], 'attr') ?>"></label>
            <datalist id="purchase-report-suppliers">
                <?php foreach ($suppliers as $supplier): ?>
                    <option value="<?= (int) $supplier['person_id'] ?>" label="<?= esc($supplier['company_name'], 'attr') ?>"></option>
                <?php endforeach ?>
            </datalist>
            <label><?= $t('currency') ?>
                <select class="form-control" name="currency">
                    <option value=""><?= $t('all') ?></option>
                    <?php foreach (['YER', 'SAR', 'USD'] as $code): ?>
                        <option value="<?= $code ?>" <?= $filters['currency'] === $code ? 'selected' : '' ?>><?= $code ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <p><button class="btn btn-primary pw-btn" type="submit"><?= $t('filter') ?></button></p>
        </form>
    <?php endif ?>

    <?php
    $show = static fn (string $section): bool => $print || $activeSection === $section;
    if ($show('balances')) {
        $table('balances', ['supplier'=>'supplier','currency'=>'currency','opening'=>'opening','movement'=>'movement','closing'=>'closing',
            'opening_yer'=>'opening_yer','movement_yer'=>'movement_yer','closing_yer'=>'closing_yer','payments_yer'=>'paid_yer','realized'=>'realized'], $totals);
    }
    if ($show('activity')) {
        $table('activity', ['date'=>'date','supplier'=>'supplier','reference'=>'invoice_ref','invoice_date'=>'invoice_date','kind'=>'kind','currency'=>'currency','amount'=>'movement',
            'historical_yer'=>'historical_yer','payment_reference'=>'payment_ref','original_paid'=>'original_paid','actual_yer'=>'paid_yer','realized'=>'realized'],
            array_map(static function (array $event): array {
                return $event + ['original_paid' => isset($event['payment_amount']) ? $event['payment_amount'] . ' ' . $event['payment_currency'] : null];
            }, $activity));
    }
    if ($show('aging_totals')) {
        $table('aging_totals', ['supplier'=>'supplier','currency'=>'currency','current'=>'current','undated'=>'undated','day_1_30'=>'day_1_30',
            'day_31_60'=>'day_31_60','day_61_90'=>'day_61_90','day_91'=>'day_91','closing'=>'closing'], $aging_totals);
    }
    if ($show('aging')) {
        $table('aging', ['supplier'=>'supplier','reference'=>'invoice_ref','recognized_date'=>'recognized_date','due_date'=>'due','bucket'=>'bucket','currency'=>'currency','open'=>'open',
            'open_yer'=>'historical_yer','estimate_rate'=>'rate','estimate_yer'=>'estimate_yer','unrealized'=>'unrealized'], $aging);
    }
    if ($can_drawer && $show('drawer')) {
        $table('drawer', ['cashup_id'=>'drawer_id','count'=>'count','out'=>'out','returned'=>'returned','net'=>'net'], $cash);
        if ($cash_excluded !== []) {
            echo '<p>' . $t('cash_excluded') . '</p><ul class="recv-subnav">';
            foreach ($cash_excluded as $code => $amount) {
                echo '<li><bdi>' . esc($amount . ' ' . $code) . '</bdi></li>';
            }
            echo '</ul>';
        }
    }
    ?>
</main>
<?php if ($print): ?></body></html><?php else: ?><?= view('partial/footer') ?><?php endif ?>
