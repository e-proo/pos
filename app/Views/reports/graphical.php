<?php
/**
 * @var string $title
 * @var string $subtitle
 * @var string $chart_type
 * @var array $summary_data_1
 */
?>

<?= view('partial/header') ?>
<section class="pos-stock-page pos-report-result">

<?php if (ENVIRONMENT == 'development' || get_cookie('debug') == 'true' || request()->getGet('debug') == 'true') : ?>
    <!-- inject:reportsgraphical:debug:css -->
    <!-- endinject -->
    <!-- inject:reportsgraphical:debug:js -->
    <!-- endinject -->
<?php else : ?>
    <!-- inject:reportsgraphical:prod:css -->
    <!-- endinject -->
    <!-- inject:reportsgraphical:prod:js -->
    <!-- endinject -->
<?php endif; ?>

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>

<div id="page_title"><?= esc($title) ?></div>

<div id="page_subtitle"><?= esc($subtitle) ?></div>

<div id="toolbar" class="pos-graphical-toolbar clearfix">
    <div class="pull-left form-inline" role="toolbar">
        <?= view('partial/graphical_export', compact('config','title','subtitle','chart_type','labels_1','series_data_1','summary_data_1','show_currency') + ['xaxis_title'=>$xaxis_title ?? null,'yaxis_title'=>$yaxis_title ?? null], ['saveData'=>false]) ?>
        <!-- Toggle Button -->
        <button id="toggleCostProfitButton" class="btn btn-default btn-sm print_hide">
            <?php echo lang('Reports.toggle_cost_and_profit'); ?>
        </button>
    </div>
</div>

<div class="ct-chart ct-golden-section" id="chart1"></div>

<?= view($chart_type) ?>

<div id="chart_report_summary">
    <?php foreach ($summary_data_1 as $name => $value) { ?>
        <div class="summary_row" data-summary-key="<?= esc($name, 'attr') ?>"><?= lang("Reports.$name") . ': ' . esc(to_currency($value)) ?></div>
    <?php } ?>
</div>

</section>
<?= view('partial/footer') ?>
