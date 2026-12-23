<?php
/**
 * @var int $sale_id_num
 * @var bool $print_after_sale
 * @var string $receipt_template_view
 * @var array $config
 */

use App\Models\Employee;
use App\Libraries\ReceiptPrint;

$template = $receipt_template_view ?? 'receipt_default';
$classicReceipt = !empty($nativeReceipt['receiptStyle']);

?>

<?= view('partial/header') ?>

<?php if ($classicReceipt || $template === 'receipt_58mm'): ?>
    <link rel="stylesheet" href="<?= esc(base_url('css/pos-thermal-receipt.css'), 'attr') ?>">
<?php endif ?>

<?php
if (isset($error_message)) {
    echo '<div class="alert alert-dismissible alert-danger">' . $error_message . '</div>';
    exit;
}
?>

<?php if (!empty($customer_email)): ?>
    <script type="text/javascript">
        $(document).ready(function() {
            const send_email = function() {
                $.post('<?= site_url() . esc("/sales/sendPdf/$sale_id_num/receipt") ?>', {},
                    function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        })
                    }, 'json'
                );
            };

            $("#show_email_button").click(send_email);

            <?php if (!empty($email_receipt)): ?>
                send_email();
            <?php endif; ?>
        });
    </script>
<?php endif; ?>



<div class="print_hide pos-receipt-actions" id="control_buttons">
    <?= pluginContent('sales_receipt_buttons', ['saleId' => $sale_id_num]) ?>
    <?= view('partial/pos_receipt_print', [
        'nativeReceipt' => $nativeReceipt ?? null,
        'autoPrint' => $print_after_sale ?? false,
        'errorText' => $receiptPrintError ?? ReceiptPrint::label('error'),
        'filename' => 'sale-receipt-' . (int) $sale_id_num . '.pdf',
    ]) ?>
    <nav class="pos-receipt-navigation">
    <?php if (!empty($customer_email)): ?>
        <a href="javascript:void(0);">
            <div class="btn btn-info btn-sm" id="show_email_button"><?= '<span class="glyphicon glyphicon-envelope">&nbsp;</span>' . lang('Sales.send_receipt') ?></div>
        </a>
    <?php endif; ?>
    <?= anchor('sales', '<span class="glyphicon glyphicon-shopping-cart">&nbsp;</span>' . lang('Sales.register'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_sales_button']) ?>
    <?php
    $employee = model(Employee::class);
    if ($employee->has_grant('reports_sales', session('person_id'))): ?>
        <?php if (!empty($compact_checkout) && !empty($invoice_number)): ?>
            <?= anchor("sales/invoice/$sale_id_num", esc(lang('SalesCheckout.open_invoice')), ['class' => 'btn btn-default btn-sm']) ?>
        <?php endif ?>
        <?php if (empty($compact_checkout) && empty($original_sale_id) && (int) ($sale_status ?? -1) === COMPLETED): ?>
            <?= anchor("sales/receipt/$sale_id_num?compact=1", esc(lang('SalesCheckout.small_receipt')), ['class' => 'btn btn-default btn-sm']) ?>
        <?php endif ?>
        <?= anchor('sales/manage', '<span class="glyphicon glyphicon-list-alt">&nbsp;</span>' . lang('Sales.takings'), ['class' => 'btn btn-info btn-sm', 'id' => 'show_takings_button']) ?>
    <?php endif; ?>
    </nav>
</div>

<div class="pos-receipt-document<?= $classicReceipt || $template === 'receipt_58mm' ? ' pos-thermal-document' : '' ?>">
    <?= $classicReceipt ? view('sales/receipt_native_preview', ['document'=>$nativeReceipt], ['saveData'=>false]) : view('sales/' . $template) ?>
</div>

<?= view('partial/footer') ?>
