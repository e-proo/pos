<?php
use App\Libraries\PurchasePrint;
use App\Libraries\SafeMedia;

/**
 * @var bool   $print_after_sale
 * @var string $transaction_time
 * @var int    $receiving_id
 * @var string $employee
 * @var array  $cart
 * @var bool   $show_stock_locations
 * @var float  $total
 * @var string $mode
 * @var string $payment_type
 * @var float  $amount_tendered
 * @var float  $amount_change
 * @var string $barcode
 * @var array  $config
 */
$safeLogoName = SafeMedia::logoName((string) ($config['company_logo'] ?? ''));
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-receipt recv-printed-receipt recv-workspace pos-workspace">
<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?= view('partial/purchase_section_header', ['sectionKey' => 'register', 'pageTitle' => lang('Receivings.receipt')]) ?>
<?php else: ?><?= view('receivings/workspace_nav', ['sectionKey' => 'register']) ?><?php endif ?>
<?php if (!empty($effective_date)) { ?>
    <p><?= esc(lang('InventoryControl.effective')) ?>: <?= esc($effective_date) ?></p>
<?php } ?>
<?php if (!empty($reverses_receiving_id)) { ?>
    <p><?= esc(lang('InventoryControl.reverse')) ?>: <?= esc('RECV ' . $reverses_receiving_id) ?></p>
<?php } ?>




<?php
if (isset($error_message)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error_message) . '</div>';
    exit;
}

?>

<div class="print_hide pw-actions" id="control_buttons">
    <?= view('partial/pos_receipt_print', [
        'nativeReceipt'=>$nativeReceipt ?? null,
        'autoPrint'=>$print_after_sale ?? false,
        'errorText'=>PurchasePrint::label('error'),
        'filename'=>'purchase-receipt-' . (int) str_replace('RECV ', '', $receiving_id) . '.pdf',
    ]) ?>
    <?= anchor("receivings", '<span class="glyphicon glyphicon-save">&nbsp;</span>' . lang('Receivings.register'), ['class' => 'btn btn-default pw-btn pw-secondary btn-sm', 'id' => 'show_sales_button']) ?>
</div>

<div id="receipt_wrapper" class="pw-panel">
    <div id="receipt_header">
        <?php if ($safeLogoName != '') { ?>
            <div id="company_name">
                <img id="image" src="<?= esc(site_url('login/logo'), 'attr') ?>" alt="company_logo">
            </div>
        <?php } ?>

        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name"><?= esc($config['company']) ?></div>
        <?php } ?>

        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="company_phone"><?= esc($config['phone']) ?></div>
        <div id="sale_receipt"><?= lang('Receivings.receipt') ?></div>
        <div id="sale_time"><?= esc($transaction_time) ?></div>
    </div>

    <div id="receipt_general_info">
        <?php if (isset($supplier)) { ?>
            <div id="customer"><?= lang('Suppliers.supplier') . esc(": $supplier") ?></div>
        <?php } ?>
        <div id="sale_id"><?= lang('Receivings.id') . ": $receiving_id" ?></div>
        <?php if (!empty($reference)) { ?>
            <div id="reference"><?= lang('Receivings.reference') . esc(": $reference") ?></div>
        <?php } ?>
        <div id="employee"><?= lang('Employees.employee') . esc(": $employee") ?></div>
    </div>
    <?php if (!empty($purchaseInvoice)): ?>
        <section id="purchase-invoice-snapshot" aria-label="<?= esc(lang('PurchaseFx.invoice_title'), 'attr') ?>">
            <h3><?= esc(lang('PurchaseFx.invoice_title')) ?></h3>
            <dl>
                <dt><?= esc(lang('Receivings.reference')) ?></dt><dd><?= esc($purchaseInvoice['invoice_reference']) ?></dd>
                <dt><?= esc(lang('PurchaseFx.invoice_date')) ?></dt><dd><bdi><?= esc($purchaseInvoice['invoice_date']) ?></bdi></dd>
                <dt><?= esc(lang('PurchaseFx.invoice_total')) ?></dt><dd><bdi><?= esc($purchaseInvoice['invoice_total'] . ' ' . $purchaseInvoice['currency_code']) ?></bdi></dd>
                <dt><?= esc(lang('PurchaseFx.rate')) ?></dt><dd><bdi><?= esc($purchaseInvoice['yer_per_unit']) ?></bdi></dd>
                <dt><?= esc(lang('PurchaseFx.invoice_yer')) ?></dt><dd><bdi><?= esc($purchaseInvoice['historical_yer_total'] . ' YER') ?></bdi></dd>
                <dt><?= esc(lang('PurchaseFx.invoice_state')) ?></dt><dd><?= esc(lang('PurchaseFx.invoice_' . $purchaseInvoice['status'])) ?></dd>
            </dl>
            <ul>
                <?php foreach ($purchaseInvoiceLines as $invoiceLine): ?>
                    <li><bdi>#<?= (int) $invoiceLine['receipt_line'] ?> · <?= esc($invoiceLine['base_quantity'] . ' × ' . $invoiceLine['original_unit_price'] . ' → ' . $invoiceLine['original_line_total'] . ' ' . $purchaseInvoice['currency_code']) ?></bdi></li>
                <?php endforeach ?>
            </ul>
        </section>
        <?php if (!empty($canReviewRetail) && empty($reverses_receiving_id)): ?>
            <section class="print_hide" id="purchase-price-review">
                <h3><?= esc(lang('PurchaseFx.preview_link')) ?></h3>
                <ul>
                <?php $itemNames = array_column($cart, 'name', 'item_id'); ?>
                <?php foreach ($purchaseInvoiceLines as $line): ?>
                    <?php if ((int) $line['line_id'] > 0 && isset($itemNames[(int) $line['item_id']])): ?>
                        <li><?= anchor('fx-retail?item=' . (int) $line['item_id'] . '&line=' . (int) $line['line_id'] . '#fx-cost-source',
                            esc(lang('PurchaseFx.preview_reprice')) . ': ' . esc($itemNames[(int) $line['item_id']]),
                            ['class' => 'btn btn-default pw-btn pw-secondary']) ?></li>
                    <?php endif ?>
                <?php endforeach ?>
                </ul>
            </section>
        <?php endif ?>
    <?php endif ?>

    <table id="receipt_items">
        <tr>
            <th style="width: 40%;"><?= lang('Items.item') ?></th>
            <th style="width: 20%;"><?= lang('Common.price') ?></th>
            <th style="width: 20%;"><?= lang('Sales.quantity') ?></th>
            <th style="width: 15%; text-align: right;"><?= lang('Sales.total') ?></th>
        </tr>

        <?php foreach (array_reverse($cart, true) as $line => $item) { ?>
            <tr>
                <td><?= esc($item['name'] . ' ' . $item['attribute_values']) ?></td>
                <td><?= to_currency($item['pack_price'] ?? $item['price']) ?></td>
                <td><?= to_quantity_decimals($item['quantity']) . ' ' . ($show_stock_locations ? ' [' . esc($item['stock_name']) . ']' : '') ?>&nbsp;&nbsp;&nbsp;x <?= $item['receiving_quantity'] != 0 ? to_quantity_decimals($item['receiving_quantity']) : 1 ?></td>
                <td><div class="total-value"><?= to_currency($item['total']) ?></div></td>
            </tr>
            <tr>
                <td><?= esc($item['serialnumber']) ?></td>
            </tr>
            <?php if ($item['discount'] > 0) { ?>
                <tr>
                    <?php if ($item['discount_type'] == FIXED) { ?>
                        <td colspan="3" class="discount"><?= to_currency($item['discount']) . ' ' . lang('Sales.discount') ?></td>
                    <?php } elseif ($item['discount_type'] == PERCENT) { ?>
                        <td colspan="3" class="discount"><?= to_decimals($item['discount']) . ' ' . lang('Sales.discount_included') ?></td>
                    <?php } ?>
                </tr>
            <?php } ?>
        <?php } ?>
        <tr>
            <td colspan="3" style="text-align: right; border-top: 2px solid #000000;"><?= lang('Sales.total') ?></td>
            <td style="border-top: 2px solid #000000;">
                <div class="total-value"><?= to_currency($total) ?></div>
            </td>
        </tr>
        <?php if ($mode != 'requisition') { ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Sales.payment') ?></td>
                <td>
                    <div class="total-value"><?= esc($payment_type) ?></div>
                </td>
            </tr>

            <?php if (isset($amount_change)) { ?>
                <tr>
                    <td colspan="3" style="text-align: right;"><?= lang('Sales.amount_tendered') ?></td>
                    <td>
                        <div class="total-value"><?= to_currency($amount_tendered) ?></div>
                    </td>
                </tr>

                <tr>
                    <td colspan="3" style="text-align: right;"><?= lang('Sales.change_due') ?></td>
                    <td>
                        <div class="total-value"><?= $amount_change ?></div>
                    </td>
                </tr>
            <?php } ?>
        <?php } ?>
    </table>

    <div id="sale_return_policy">
        <?= nl2br(esc($config['return_policy'])) ?>
    </div>

    <div id="barcode">
        <?= $barcode ?><br>
        <?= $receiving_id ?>
    </div>
</div>

</section>
<?= view('partial/footer') ?>
