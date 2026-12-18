<?php
/**
 * @var array $sale_type_options
 * @var array $config
 */
?>

<?= view('partial/header') ?>
<section class="pos-stock-page pos-report-filter" aria-labelledby="page_title">

<script type="text/javascript">
    dialog_support.init("a.modal-dlg");
</script>


<h1 id="page_title"><?= esc(lang('Reports.report_input')) ?></h1>

<?php
if (isset($error)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error) . '</div>';
}
?>

<?= form_open('#', ['id' => 'item_form', 'enctype' => 'multipart/form-data', 'class' => 'form-horizontal']) ?>

    <div class="form-group form-group-sm">
        <?= form_label(lang('Reports.date_range'), 'daterangepicker', ['class' => 'control-label col-xs-2 text-danger required']) ?>
        <div class="col-xs-3">
            <?= form_input(['name' => 'daterangepicker', 'class' => 'form-control input-sm', 'id' => 'daterangepicker']) ?>
        </div>
    </div>

    <?php if (!empty($mode)) { ?>
        <div class="form-group form-group-sm">
            <?php if ($mode == 'sale') { ?>
                <?= form_label(lang('Reports.sale_type'), 'input_type', ['class' => 'control-label col-xs-2 text-danger required']) ?>
                <div id="report_sale_type" class="col-xs-3">
                    <?= form_dropdown('sale_type', $sale_type_options, $selected_sale_type ?? 'complete', ['id' => 'input_type', 'class' => 'form-control']) ?>
                </div>
            <?php } elseif ($mode == 'receiving') { ?>
                <?= form_label(lang('Reports.receiving_type'), 'input_type', ['class' => 'control-label col-xs-2 text-danger required']) ?>
                <div id="report_receiving_type" class="col-xs-3">
                    <?= form_dropdown(
                        'receiving_type',
                        [
                            'all'          => lang('Reports.all'),
                            'receiving'    => lang('Reports.receivings'),
                            'returns'      => lang('Reports.returns'),
                            'requisitions' => lang('Reports.requisitions')
                        ],
                        'all',
                        ['id' => 'input_type', 'class' => 'form-control']
                    ) ?>
                </div>
            <?php } ?>
        </div>
    <?php } ?>

    <?php if (isset($discount_type_options)) { ?>
        <div class="form-group form-group-sm">
            <?= form_label(lang('Reports.discount_type'), 'discount_type_id', ['class' => 'control-label col-xs-2 text-danger required']) ?>
            <div id="report_discount_type" class="col-xs-3">
                <?= form_dropdown('discount_type', $discount_type_options, $selected_discount_type ?? $config['default_sales_discount_type'], ['id' => 'discount_type_id', 'class' => 'form-control']) ?>
            </div>
        </div>
    <?php } ?>

    <?php if (!empty($stock_locations) && count($stock_locations) > 2) { ?>
        <div class="form-group form-group-sm">
            <?= form_label(lang('Reports.stock_location'), 'location_id', ['class' => 'control-label col-xs-2 text-danger required']) ?>
            <div id="report_stock_location" class="col-xs-3">
                <?= form_dropdown('stock_location', $stock_locations, 'all', ['id' => 'location_id', 'class' => 'form-control']) ?>
            </div>
        </div>
    <?php } ?>

    <?php
    echo form_button(
        [
            'name'    => 'generate_report',
            'id'      => 'generate_report',
            'content' => lang('Common.submit'),
            'class'   => 'btn btn-primary btn-sm'
        ]
    );
    ?>

<?= form_close() ?>

</section>
<?= view('partial/footer') ?>

<script type="text/javascript">
    $(document).ready(function() {
        <?= view('partial/daterangepicker') ?>

        $("#generate_report").click(function() {
            window.location = [window.location, start_date, end_date, $("#input_type").val() || 0, $("#location_id").val() || 'all', $("#discount_type_id").val() || 0].join("/");
        });
    });
</script>
