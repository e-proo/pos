<?php

use App\Libraries\BuiltAssetTags;
use App\Libraries\ReportWorkspace;
use App\Libraries\TableExportPolicy;

/**
 * @var string $title
 * @var string $subtitle
 * @var array  $summary_data
 * @var array  $headers
 * @var array  $data
 * @var array  $config
 */
?>

<?php if (empty($workspaceEmbedded)): ?><?= view('partial/header') ?><?php endif ?>
<section class="<?= empty($workspaceEmbedded) ? 'pos-stock-page ' : '' ?>pos-report-result">

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>

<div id="page_title"><?= esc($title) ?></div>

<div id="page_subtitle"><?= esc($subtitle) ?></div>

<?php if (empty($workspaceEmbedded) && isset($inventoryCurrencyBreakdown)): ?>
    <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-reports-workspace.css'), 'attr') ?>">
    <?= view('reports/inventory_currency_breakdown', ['breakdown' => $inventoryCurrencyBreakdown]) ?>
<?php endif ?>

<div id="toolbar">
    <?= view('partial/financial_tabular_print', ['title' => $title, 'subtitle' => $subtitle, 'config' => $config, 'headers' => $headers, 'summary_data' => $summary_data], ['saveData' => false]) ?>
    <div class="pull-left form-inline" role="toolbar">
        <button id="toggleCostProfitButton" class="btn btn-default btn-sm print_hide">
            <?= esc(!empty($workspaceEmbedded) ? ReportWorkspace::text('إخفاء أو إظهار التكلفة والربح', 'Show or hide cost and profit') : lang('Reports.toggle_cost_and_profit')) ?>
        </button>
    </div>
</div>

<div id="table_holder">
    <table id="table"></table>
</div>

<?php if (!empty($workspaceEmbedded)): ?><details class="rw-more-totals"><summary><?= esc(ReportWorkspace::text('إجماليات الفترة', 'Period totals')) ?></summary><?php endif ?>
<div id="report_summary">
    <?php
    foreach ($summary_data as $name => $value) {
        if ($name === 'total_quantity') {
            ?>
            <div class="summary_row" data-summary-key="<?= esc($name, 'attr') ?>"><?= lang("Reports.{$name}") . ': ' . esc($value) ?></div>
        <?php } else { ?>
            <div class="summary_row" data-summary-key="<?= esc($name, 'attr') ?>"><?= lang("Reports.{$name}") . ': ' . to_currency($value) ?></div>
            <?php
        }
    }
?>
</div>
<?php if (!empty($workspaceEmbedded)): ?></details><?php endif ?>

<script type="text/javascript">
    $(document).ready(function () {
        <?= view('partial/bootstrap_tables_locale') ?>
        <?= view(empty($workspaceEmbedded) ? 'partial/visibility_js' : 'reports/workspace_visibility_js') ?>

        $('#table')
            .addClass("table-striped")
            .addClass("table-bordered")
            .bootstrapTable({
                columns: applyColumnVisibility(<?= transform_headers(esc($headers), true, false) ?>),
                stickyHeader: true,
                stickyHeaderOffsetLeft: $('#table').offset().left + 'px',
                stickyHeaderOffsetRight: $('#table').offset().right + 'px',
                pageSize: <?= $config['lines_per_page'] ?>,
                sortable: true,
                showExport: true,
                exportDataType: 'all',
                exportTypes: <?= json_encode(TableExportPolicy::formats('xlsx')) ?>,
                pagination: true,
                cardView: <?= !empty($workspaceEmbedded) ? "window.matchMedia('(max-width: 640px)').matches" : 'false' ?>,
                showColumns: true,
                data: <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
                iconSize: 'sm',
                paginationVAlign: 'bottom',
                escape: true,
                search: true,
                loadingTemplate: function (loadingMessage) {
                    return '<div class="loading-message text-center"><span class="glyphicon glyphicon-refresh glyphicon-refresh-animate"></span><span role="status">' + loadingMessage + '</span></div>';
                },
                loadingFontSize: '1em'
            });
    });
</script>

</section>
<?php if (empty($workspaceEmbedded)): ?><?= view('partial/footer') ?><?php endif ?>
