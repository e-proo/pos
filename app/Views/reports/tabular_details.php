<?php

use App\Libraries\ReportWorkspace;
use App\Libraries\TableExportPolicy;

/**
 * @var string $title
 * @var string $subtitle
 * @var array  $overall_summary_data
 * @var array  $details_data
 * @var array  $headers
 * @var array  $summary_data
 * @var array  $config
 */
?>

<?php if (empty($workspaceEmbedded)): ?><?= view('partial/header') ?><?php endif ?>
<section class="<?= empty($workspaceEmbedded) ? 'pos-stock-page ' : '' ?>pos-report-result">

<div id="page_title"><?= esc($title) ?></div>

<div id="page_subtitle"><?= esc($subtitle) ?></div>

<div id="toolbar">
    <?= view('partial/financial_tabular_print', ['title' => $title, 'subtitle' => $subtitle, 'config' => $config, 'headers' => $headers, 'summary_data' => $summary_data, 'overall_summary_data' => $overall_summary_data, 'details_data' => $details_data, 'details_data_rewards' => $details_data_rewards ?? []], ['saveData' => false]) ?>
    <div class="pull-left form-inline" role="toolbar">
        <!-- Toggle Button -->
        <button id="toggleCostProfitButton" class="btn btn-default btn-sm print_hide">
            <?= esc(!empty($workspaceEmbedded) ? ReportWorkspace::text('إخفاء أو إظهار التكلفة والربح', 'Show or hide cost and profit') : lang('Reports.toggle_cost_and_profit')) ?>
        </button>
    </div>
</div>

<div id="table_holder">
    <table id="table"></table>
</div>
<?php if (!empty($workspaceEmbedded)): ?>
    <dialog class="rw-detail-dialog" id="rw-detail-dialog" aria-labelledby="rw-detail-heading">
        <div class="rw-detail-heading"><h2 id="rw-detail-heading"><?= esc(ReportWorkspace::text('تفاصيل العملية', 'Transaction details')) ?></h2><button type="button" id="rw-detail-close" aria-label="<?= esc(lang('Common.close'), 'attr') ?>">×</button></div>
        <div id="rw-detail-content"></div>
        <div class="rw-detail-footer"><button type="button" class="rw-primary" id="rw-detail-done"><?= esc(lang('Common.close')) ?></button></div>
    </dialog>
<?php endif ?>

<?php if (!empty($workspaceEmbedded)): ?><details class="rw-more-totals"><summary><?= esc(ReportWorkspace::text('إجماليات الفترة', 'Period totals')) ?></summary><?php endif ?>
<div id="report_summary">
    <?php foreach ($overall_summary_data as $name => $value) { ?>
        <div class="summary_row" data-summary-key="<?= esc($name, 'attr') ?>"><?= lang("Reports.{$name}") . ': ' . esc(to_currency($value)) ?></div>
    <?php } ?>
</div>
<?php if (!empty($workspaceEmbedded)): ?></details><?php endif ?>

<script type="text/javascript">
    $(document).ready(function () {
        <?= view('partial/bootstrap_tables_locale') ?>

        const details_data = <?= json_encode(esc($details_data)) ?>;
        <?php if ($config['customer_reward_enable'] && !empty($details_data_rewards)) { ?>
            const details_data_rewards = <?= json_encode(esc($details_data_rewards)) ?>;
        <?php } ?>
        <?= view(empty($workspaceEmbedded) ? 'partial/visibility_js' : 'reports/workspace_visibility_js') ?>

        $('#table')
            .addClass("table-striped")
            .addClass("table-bordered")
            .bootstrapTable({
                columns: applyColumnVisibility(<?= transform_headers(esc($headers['summary']), true) ?>),
                stickyHeader: true,
                stickyHeaderOffsetLeft: $('#table').offset().left + 'px',
                stickyHeaderOffsetRight: $('#table').offset().right + 'px',
                pageSize: <?= $config['lines_per_page'] ?>,
                pagination: true,
                cardView: <?= !empty($workspaceEmbedded) ? "window.matchMedia('(max-width: 640px)').matches" : 'false' ?>,
                sortable: true,
                showColumns: true,
                uniqueId: 'id',
                showExport: true,
                exportDataType: 'all',
                exportTypes: <?= json_encode(TableExportPolicy::formats('xlsx')) ?>,
                data: <?= json_encode($summary_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
                iconSize: 'sm',
                loadingTemplate: function (loadingMessage) {
                    return '<div class="loading-message text-center"><span class="glyphicon glyphicon-refresh glyphicon-refresh-animate"></span><span role="status">' + loadingMessage + '</span></div>';
                },
                loadingFontSize: '1em',
                paginationVAlign: 'bottom',
                detailView: true,
                detailViewByClick: <?= !empty($workspaceEmbedded) ? 'true' : 'false' ?>,
                escape: true,
                search: true,
                onPageChange: init_dialog,
                onPostBody: function () {
                    dialog_support.init("a.modal-dlg");
                },
                onExpandRow: function (index, row, $detail) {
                    $detail.html('<table></table>').find("table").bootstrapTable({
                        cardView: <?= !empty($workspaceEmbedded) ? "window.matchMedia('(max-width: 640px)').matches" : 'false' ?>,
                        columns: <?= transform_headers_readonly(esc($headers['details'])) ?><?php if (!empty($workspaceEmbedded)): ?>.filter(column => !document.getElementById('reportWorkspace').classList.contains('rw-cost-hidden') || !<?= json_encode([lang('Reports.cost'), lang('Reports.profit'), lang('Reports.cost_price')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>.includes(column.title))<?php endif ?>,
                        data: details_data[(!isNaN(row.id) && row.id) || $(row[0] || row.id).text().replace(
                            /(POS|RECV)\s*/g, '')]
                    });

                    <?php if ($config['customer_reward_enable'] && !empty($details_data_rewards)) { ?>
                        $detail.append('<table></table>').find("table").bootstrapTable({
                            cardView: <?= !empty($workspaceEmbedded) ? "window.matchMedia('(max-width: 640px)').matches" : 'false' ?>,
                            columns: <?= transform_headers_readonly(esc($headers['details_rewards'])) ?>,
                            data: details_data_rewards[(!isNaN(row.id) && row.id) || $(row[0] || row.id).text().replace(
                                /(POS|RECV)\s*/g, '')]
                        });
                    <?php } ?>
                    <?php if (!empty($workspaceEmbedded)): ?>
                        const dialog = document.getElementById('rw-detail-dialog');
                        const content = document.getElementById('rw-detail-content');
                        content.replaceChildren();
                        $detail.children().appendTo(content);
                        // Collapse the inline row after the original plugin renders the detail tables.
                        setTimeout(() => {
                            $('#table').bootstrapTable('collapseRow', index);
                            if (!dialog.open) dialog.showModal();
                        }, 0);
                    <?php endif ?>
                }
            });

        init_dialog();
    });
</script>

</section>
<?php if (empty($workspaceEmbedded)): ?><?= view('partial/footer') ?><?php endif ?>
