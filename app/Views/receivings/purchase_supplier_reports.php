<?php
use App\Libraries\BuiltAssetTags;
use App\Libraries\FinancialPrint;
use App\Libraries\PrintFontPolicy;
use App\Libraries\ReportWorkspace as RW;
use App\Libraries\TableExportPolicy;
use App\Models\Employee;

$t         = static fn (string $key): string => esc(lang('PurchaseSupplierReports.' . $key));
$locale    = current_language_code();
$printFont = PrintFontPolicy::selected(config('OSPOS')->settings);
$direction = str_starts_with($locale, 'ar') ? 'rtl' : 'ltr';
$table     = static function (string $section, array $columns, array $rows) use ($t, $print): void {
    ?>
    <section data-report-section="<?= esc($section, 'attr') ?>" class="report-section pw-panel" aria-labelledby="report-<?= esc($section, 'attr') ?>">
        <h2 id="report-<?= esc($section, 'attr') ?>"><?= $t($section) ?></h2>
        <?php if ($section === 'drawer'): ?><p><?= $t('drawer_note') ?></p><?php endif ?>
        <?php if ($section === 'aging'): ?><p><?= $t('estimates_note') ?></p><?php endif ?>
        <?php if ($rows === []): ?>
            <p><?= $t('empty') ?></p>
        <?php else: ?>
            <div class="report-overflow" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" tabindex="0" role="region" aria-labelledby="report-<?= esc($section, 'attr') ?>">
                <table class="table table-striped report-table" <?= $print ? '' : 'data-pos-grid="local" data-no-export' ?> role="table" aria-labelledby="report-<?= esc($section, 'attr') ?>">
                    <thead role="rowgroup"><tr role="row"><?php foreach ($columns as $key=>$heading): ?><th data-print-field="<?= esc($key,'attr') ?>" role="columnheader" scope="col"><?= $t($heading) ?></th><?php endforeach ?></tr></thead>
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
$person          = (int) session()->get('person_id');
$employee        = model(Employee::class);
$supplierContext = !$print && (int) $filters['supplier_id'] > 0 && service('request')->getGet('workspace') === 'supplier';
if ($supplierContext) {
    $query .= '&workspace=supplier';
}
$insideReports = !$print && env('POS_MODERN_UI', 'on') !== 'off' && !$supplierContext && $employee->has_module_grant('reports', $person);
if ($insideReports) {
    RW::useLocale($locale);
    $groups          = RW::groups();
    $catalog         = RW::catalog(array_column($employee->get_employee_grants($person), 'permission_id'), true);
    $root            = site_url('reports');
    $group           = 'finance';
    $isHome          = false;
    $workspacePeriod = 'week';
    $groupEntries    = static fn (string $key): array => array_filter($catalog, static fn (array $entry): bool => $entry['group'] === $key);
    $tr              = static fn (string $ar, string $en): string => esc(RW::text($ar, $en));
    $icon            = static fn (string $name): string => '<svg class="rw-icon" aria-hidden="true"><use href="#rw-icon-' . esc($name, 'attr') . '"/></svg>';
}
?>
<?= view('partial/header', ['reportsLayout' => $insideReports]) ?>
<?= view('receivings/workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-supplier-reports.css'), 'attr') ?>">
<?php if ($insideReports): ?>
    <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-reports-workspace.css'), 'attr') ?>">
    <script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-reports-workspace.js'), 'attr') ?>" defer></script>
    <?= view('reports/workspace_icons') ?>
    <div class="rw-app" id="reportWorkspace">
    <?= view('reports/workspace_sidebar', compact('root', 'groups', 'groupEntries', 'group', 'isHome', 'workspacePeriod', 'tr', 'icon')) ?>
<?php endif ?>
<main aria-labelledby="recv-report-title" class="<?= $insideReports ? 'rw-main rw-supplier-report ' : '' ?>pos-stock-page pos-supplier-report<?= $print ? '' : ' recv-workspace pos-workspace pos-section-page recv-report' ?>" dir="<?= $direction ?>">
    <?php if ($print): ?><h1 id="recv-report-title"><?= $t('title') ?></h1><p><?= $t('intro') ?></p>
    <?php elseif ($insideReports): ?>
        <?= view('partial/pos_section_header', [
            'sectionId' => 'reports', 'sectionTitle' => lang('Module.reports'), 'pageTitle' => lang('PurchaseSupplierReports.title'),
            'headingId' => 'recv-report-title', 'activeKey' => 'finance', 'description' => lang('PurchaseSupplierReports.intro'),
            'crumbs'    => [['label' => lang('Module.reports'), 'href' => $root], ['label' => $groups['finance'][0], 'href' => $root . '?group=finance'], ['label' => lang('PurchaseSupplierReports.title')]],
        ]) ?>
    <?php else: ?><?= view('receivings/workspace_heading', ['headingId' => 'recv-report-title', 'sectionKey' => 'reports', 'heading' => $t('title'),
        'intro'                                                         => $t('intro'), 'backPath' => 'receivings', 'supplierId' => $supplierContext ? (int) $filters['supplier_id'] : 0,
        'supplierName'                                                  => array_column($suppliers, 'company_name', 'person_id')[(int) $filters['supplier_id']] ?? '',
        'period'                                                        => ['from' => $filters['from'], 'through' => $filters['through'], 'currency' => $filters['currency']]]) ?><?php endif ?>
    <p class="<?= $print ? '' : 'sr-only' ?>"><bdi><?= esc($filters['from']) ?></bdi> – <bdi><?= esc($filters['through']) ?></bdi></p>
    <?php if ($print): ?>
        <?= view('partial/pos_receipt_print', ['nativeReceipt'=>$nativeReport ?? null,'filename'=>'supplier-statement.pdf','errorText'=>FinancialPrint::label('invalid')], ['saveData'=>false]) ?>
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
            <?= view('partial/financial_print_dialog', [
                'printMode'=>'supplier','pdfDataUrl'=>site_url('purchase-supplier-reports/print') . '?' . $query . '&format=pdf-data',
                'activeSection'=>$activeSection,'choices'=>[$activeSection=>$t('tab_'.$activeSection),'all'=>FinancialPrint::label('all_sections')],
                'selectedScope'=>$activeSection,'filename'=>'supplier-statement.pdf',
            ], ['saveData'=>false]) ?>
            <?php if (TableExportPolicy::showsExtraFormats()): ?>
                <?= anchor('purchase-supplier-reports/export?' . $query, $t('export'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?>
            <?php endif ?>
        </div>
        </div>
        <form method="get" action="<?= esc(site_url('purchase-supplier-reports'), 'attr') ?>" class="report-filters pw-panel pw-fields print_hide">
            <?php if ($supplierContext): ?><input type="hidden" name="workspace" value="supplier"><?php endif ?>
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
    $show = static fn (string $section): bool => ($print && ($printScope ?? 'all') === 'all') || $activeSection === $section;
    $reportData = compact('totals','activity','aging_totals','aging','cash');
    foreach ($sections as $section) {
        if ($show($section)) $table($section, FinancialPrint::SUPPLIER_COLUMNS[$section], FinancialPrint::supplierRows($reportData,$section));
    }
    if ($can_drawer && $show('drawer')) {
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
<?php if ($insideReports): ?></div><?php endif ?>
<?= view('partial/footer') ?>
