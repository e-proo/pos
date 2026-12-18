<?php
/**
 * @var string $controller_name
 * @var array $modes
 * @var string $mode
 * @var bool $show_stock_locations
 * @var array $stock_locations
 * @var int $stock_source
 * @var string $stock_destination
 * @var array $cart
 * @var bool $items_module_allowed
 * @var float $total
 * @var string $comment
 * @var bool $print_after_sale
 * @var string $reference
 * @var array $payment_options
 * @var array $config
 */
?>

<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page pos-stock-register recv-workspace" aria-labelledby="recv-title">
<?= view('receivings/workspace_heading', ['headingId' => 'recv-title', 'heading' => esc(lang('Module.receivings')),
    'intro' => esc(lang('ReceivingUi.register_intro'))]) ?>
<details class="recv-tools print_hide">
    <summary><?= esc(lang('ReceivingUi.tools')) ?></summary>
    <nav class="recv-tools-grid" aria-label="<?= esc(lang('ReceivingUi.tools'), 'attr') ?>">
        <div><strong><?= esc(lang('ReceivingUi.purchasing')) ?></strong>
            <?= anchor('quick_receipts', esc(str_starts_with(current_language_code(), 'ar') ? 'الاستلام السريع' : 'Quick receiving')) ?>
            <?php if (!empty($can_control_inventory)): ?>
                <?= anchor('receivings/stockControl', esc(lang('InventoryControl.title'))) ?>
            <?php endif ?>
        </div>
        <?php if (!empty($can_manage_supplier_payables) || !empty($can_view_purchase_supplier_reports)): ?>
            <div><strong><?= esc(lang('ReceivingUi.suppliers')) ?></strong>
                <?php if (!empty($can_manage_supplier_payables)): ?>
                    <?= anchor('supplier-payables', esc(lang('SupplierPayables.title'))) ?>
                <?php endif ?>
                <?php if (!empty($can_view_purchase_supplier_reports)): ?>
                    <?= anchor('purchase-supplier-reports', esc(lang('PurchaseSupplierReports.title'))) ?>
                <?php endif ?>
            </div>
        <?php endif ?>
        <?php $canPrice = model(\App\Models\Employee::class)->isAdmin((int) session()->get('person_id')); ?>
        <?php if ($canPrice || !empty($can_manage_purchase_fx)): ?>
            <div><strong><?= esc(lang('ReceivingUi.pricing')) ?></strong>
                <?php if (!empty($can_manage_purchase_fx)): ?>
                    <?= anchor('purchase-fx', esc(lang('PurchaseFx.title'))) ?>
                <?php endif ?>
                <?php if ($canPrice): ?>
                    <?= anchor('fx-retail', esc(lang('FxRetail.title'))) ?>
                <?php endif ?>
            </div>
        <?php endif ?>
    </nav>
</details>

<?php
if (isset($error)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error) . '</div>';
}

if (!empty($warning)) {
    echo '<div class="alert alert-dismissible alert-warning">' . esc($warning) . '</div>';
}

if (isset($success)) {
    echo '<div class="alert alert-dismissible alert-success">' .esc($success) . '</div>';
}
?>

<div class="recv-register-grid">
<div id="register_wrapper">

    <!-- Top register controls -->

    <?= form_open("$controller_name/changeMode", ['id' => 'mode_form', 'class' => 'form-horizontal panel panel-default']) ?>

    <div class="panel-body form-group">
        <ul>
            <li class="pull-left first_li">
                <label class="control-label"><?= lang(ucfirst($controller_name) . '.mode') ?></label>
            </li>
            <li class="pull-left">
                <?= form_dropdown('mode', $modes, $mode, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
            </li>

            <?php if ($show_stock_locations) { ?>
                <li class="pull-left">
                    <label class="control-label"><?= lang(ucfirst($controller_name) . '.stock_source') ?></label>
                </li>
                <li class="pull-left">
                    <?= form_dropdown('stock_source', $stock_locations, $stock_source, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                </li>

                <?php if ($mode == 'requisition') { ?>
                    <li class="pull-left">
                        <label class="control-label"><?= lang(ucfirst($controller_name) . '.stock_destination') ?></label>
                    </li>
                    <li class="pull-left">
                        <?= form_dropdown('stock_destination', $stock_locations, $stock_destination, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                    </li>
            <?php
                }
            }
            ?>
        </ul>
    </div>

    <?= form_close() ?>

    <?= form_open("$controller_name/add", ['id' => 'add_item_form', 'class' => 'form-horizontal panel panel-default']) ?>

    <div class="panel-body form-group">
        <ul>
            <li class="pull-left first_li">
                <label for="item" class="control-label">
                    <?php if ($mode == 'receive' or $mode == 'requisition') { ?>
                        <?= lang(ucfirst($controller_name) . '.find_or_scan_item') ?>
                    <?php } else { ?>
                        <?= lang(ucfirst($controller_name) . '.find_or_scan_item_or_receipt') ?>
                    <?php } ?>
                </label>
            </li>

            <li class="pull-left">
                <?= form_input(['name' => 'item', 'id' => 'item', 'class' => 'form-control input-sm', 'size' => '50', 'placeholder' => lang('Sales.start_typing_item_name'), 'autocomplete' => 'off', 'enterkeyhint' => 'search', 'tabindex' => '1']) ?>
            </li>

            <li class="pull-right">
                <button type="button" id="new_item_button" class="btn btn-info btn-sm pull-right modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-btn-new="<?= lang('Common.new') ?>" data-href="<?= "items/view" ?>" title="<?= lang('Sales.new_item') ?>">
                    <span class="glyphicon glyphicon-tag">&nbsp;</span><?= lang('Sales.new_item') ?>
                </button>
            </li>
        </ul>
    </div>

    <?= form_close() ?>

    <!-- Receiving Items List -->
    <section class="recv-cart" aria-labelledby="recv-cart-title">
    <h2 id="recv-cart-title"><?= esc(lang('ReceivingUi.cart')) ?></h2>

    <div class="pos-stock-register-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('ReceivingUi.cart'), 'attr') ?>">
    <table class="sales_table_100" id="register" role="table">
        <thead role="rowgroup">
            <tr role="row">
                <th scope="col" role="columnheader" style="width: 5%;"><?= lang('Common.delete') ?></th>
                <th scope="col" role="columnheader" style="width: 15%;"><?= lang('Sales.item_number') ?></th>
                <th scope="col" role="columnheader" style="width: 23%;"><?= lang(ucfirst($controller_name) . '.item_name') ?></th>
                <th scope="col" role="columnheader" style="width: 10%;"><?= lang(ucfirst($controller_name) . '.cost') ?></th>
                <th scope="col" role="columnheader" style="width: 8%;"><?= lang(ucfirst($controller_name) . '.quantity') ?></th>
                <th scope="col" role="columnheader" style="width: 10%;"><?= lang(ucfirst($controller_name) . '.ship_pack') ?></th>
                <th scope="col" role="columnheader" style="width: 14%;"><?= lang(ucfirst($controller_name) . '.discount') ?></th>
                <th scope="col" role="columnheader" style="width: 10%;"><?= lang(ucfirst($controller_name) . '.total') ?></th>
                <th scope="col" role="columnheader" style="width: 5%;"><?= lang(ucfirst($controller_name) . '.update') ?></th>
            </tr>
        </thead>

        <tbody id="cart_contents" role="rowgroup">
            <?php if (count($cart) == 0) { ?>
                <tr role="row">
                    <td colspan="9">
                        <p class="recv-empty"><?= esc(lang('Sales.no_items_in_cart')) ?></p>
                    </td>
                </tr>
                <?php
            } else {
                foreach (array_reverse($cart, true) as $line => $item) {
                ?>

                    <?= form_open("$controller_name/editItem/$line", ['class' => 'form-horizontal', 'id' => "cart_$line"]) ?>

                    <tr role="row" class="pos-stock-register-line">
                        <td role="cell" class="pos-stock-register-cell is-delete"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Common.delete')) ?></span><?= anchor("$controller_name/deleteItem/$line", '<span class="glyphicon glyphicon-trash" aria-hidden="true"></span>', ['aria-label' => lang('Common.delete')]) ?></td>
                        <td role="cell" class="pos-stock-register-cell is-sku"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Sales.item_number')) ?></span><?= esc($item['item_number']) ?></td>
                        <td role="cell" class="pos-stock-register-cell is-name" style="text-align: center;"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.item_name')) ?></span>
                            <?= esc($item['name'] . ' ' . implode(' ', [$item['attribute_values'], $item['attribute_dtvalues']])) ?><br>
                            <?= '[' . to_quantity_decimals($item['in_stock']) . ' in ' . esc($item['stock_name']) . ']' ?>
                            <?= form_hidden('location', (string)$item['item_location']) ?>
                        </td>

                        <?php if ($items_module_allowed && $mode != 'requisition') { ?>
                            <td role="cell" class="pos-stock-register-cell is-price"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.cost')) ?></span>
                                <?= form_input([
                                    'name'    => 'price',
                                    'aria-label' => lang('Receivings.cost'),
                                    'class'   => 'form-control input-sm',
                                    'value'   => to_currency_no_money($item['price']),
                                    'onClick' => 'this.select();'
                                ]) ?>
                            </td>
                        <?php } else { ?>
                            <td role="cell" class="pos-stock-register-cell is-price"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.cost')) ?></span>
                                <?= $item['price'] ?>
                                <?= form_hidden('price', to_currency_no_money($item['price'])) ?>
                            </td>
                        <?php } ?>

                        <td role="cell" class="pos-stock-register-cell is-quantity"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.quantity')) ?></span>
                            <?= form_input(['name' => 'quantity', 'aria-label' => lang('Receivings.quantity'), 'class' => 'form-control input-sm', 'value' => to_quantity_decimals($item['quantity']), 'onClick' => 'this.select();']) ?>
                        </td>
                        <td role="cell" class="pos-stock-register-cell is-pack"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.ship_pack')) ?></span>
                            <?= form_dropdown(
                                'receiving_quantity',
                                $item['receiving_quantity_choices'],
                                $item['receiving_quantity'],
                                ['class' => 'form-control input-sm', 'aria-label' => lang('Receivings.ship_pack')]
                            ) ?>
                        </td>

                        <?php if ($items_module_allowed && $mode != 'requisition') { ?>
                            <td role="cell" class="pos-stock-register-cell is-discount"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.discount')) ?></span>
                                <div class="input-group">
                                    <?= form_input(['name' => 'discount', 'aria-label' => lang('Receivings.discount'), 'class' => 'form-control input-sm', 'value' => $item['discount_type'] ? to_currency_no_money($item['discount']) : to_decimals($item['discount']), 'onClick' => 'this.select();']) ?>
                                    <span class="input-group-btn">
                                        <?= form_checkbox([
                                            'id'           => 'discount_toggle',
                                            'name'         => 'discount_toggle',
                                            'value'        => 1,
                                            'data-toggle'  => "toggle",
                                            'data-size'    => 'small',
                                            'data-onstyle' => 'success',
                                            'data-on'      => '<b>' . $config['currency_symbol'] . '</b>',
                                            'data-off'     => '<b>%</b>',
                                            'data-line'    => $line,
                                            'checked'      => $item['discount_type'] == 1
                                        ]) ?>
                                    </span>
                                </div>
                            </td>
                        <?php } else { ?>
                            <td role="cell" class="pos-stock-register-cell is-discount"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.discount')) ?></span><?= $item['discount'] ?></td>
                            <?= form_hidden('discount', (string)$item['discount']) ?>
                        <?php } ?>
                        <td role="cell" class="pos-stock-register-cell is-total"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.total')) ?></span>
                            <?= to_currency(($item['discount_type'] == PERCENT) ? $item['price'] * $item['quantity'] * $item['receiving_quantity'] - $item['price'] * $item['quantity'] * $item['receiving_quantity'] * $item['discount'] / 100 : $item['price'] * $item['quantity'] * $item['receiving_quantity'] - $item['discount']) ?>
                        </td>
                        <td role="cell" class="pos-stock-register-cell is-update"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.update')) ?></span>
                            <a href="javascript:$('#<?= esc("cart_$line", 'js') ?>').submit();" title="<?= esc(lang('Receivings.update'), 'attr') ?>" aria-label="<?= esc(lang('Receivings.update'), 'attr') ?>" >
                                <span class="glyphicon glyphicon-refresh"></span>
                            </a>
                        </td>
                    </tr>
                    <tr role="row" class="pos-stock-register-description">
                        <?php if ($item['allow_alt_description'] == 1) {
                        ?>
                            <td style="color: #2F4F4F;"><?= lang('Sales.description_abbrv') . ':' ?></td>
                        <?php } ?>
                        <td colspan="2" style="text-align: left;">
                            <?php
                            if ($item['allow_alt_description'] == 1) {
                                echo form_input([
                                    'name'  => 'description',
                                    'class' => 'form-control input-sm',
                                    'value' => $item['description']
                                ]);
                                } else {
                                    if ($item['description'] != '') {
                                        echo esc($item['description']);
                                        echo form_hidden('description', $item['description']);
                                    } else {
                                        echo '<i>' . lang('Sales.no_description') . '</i>';
                                        echo form_hidden('description', '');
                                    }
                                }
                            ?>
                        </td>
                        <td colspan="7"></td>
                    </tr>

                    <?= form_close() ?>

            <?php
                }
            }
            ?>
        </tbody>
    </table>
    </div>
    </section>
</div>

<!-- Overall Receiving -->

<aside id="overall_sale" class="panel panel-default" aria-labelledby="recv-summary-title">
    <div class="panel-body">
        <h2 id="recv-summary-title"><?= esc(lang('ReceivingUi.summary')) ?></h2>
        <?php if (isset($supplier)) { ?>

            <table class="sales_table_100">
                <tr>
                    <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.supplier') ?></th>
                    <th class="recv-value"><?= esc($supplier) ?></th>
                </tr>
                <?php if (!empty($supplier_email)) { ?>
                    <tr>
                        <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.supplier_email') ?></th>
                        <th class="recv-value"><?= esc($supplier_email) ?></th>
                    </tr>
                <?php } ?>
                <?php if (!empty($supplier_address)) { ?>
                    <tr>
                        <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.supplier_address') ?></th>
                        <th class="recv-value"><?= esc($supplier_address) ?></th>
                    </tr>
                <?php } ?>
                <?php if (!empty($supplier_location)) { ?>
                    <tr>
                        <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.supplier_location') ?></th>
                        <th class="recv-value"><?= esc($supplier_location) ?></th>
                    </tr>
                <?php } ?>
            </table>

            <?= anchor(
                "$controller_name/removeSupplier",
                '<span class="glyphicon glyphicon-remove">&nbsp;</span>' . lang('Common.remove') . ' ' . lang('Suppliers.supplier'),
                [
                    'class' => 'btn btn-danger btn-sm',
                    'id'    => 'remove_supplier_button',
                    'title' => lang('Common.remove') . ' ' . lang('Suppliers.supplier')
                ]
            ) ?>

        <?php } else { ?>

            <?= form_open("$controller_name/selectSupplier", ['id' => 'select_supplier_form', 'class' => 'form-horizontal']) ?>

            <div class="form-group" id="select_customer">
                <label id="supplier_label" for="supplier" class="control-label">
                    <?= lang(ucfirst($controller_name) . '.select_supplier') ?>
                </label>
                <?= form_input([
                    'name'  => 'supplier',
                    'id'    => 'supplier',
                    'class' => 'form-control input-sm',
                    'placeholder' => lang('Receivings.start_typing_supplier_name'),
                    'autocomplete' => 'off',
                    'enterkeyhint' => 'search'
                ]) ?>

                <button type="button" id="new_supplier_button" class="btn btn-info btn-sm modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "suppliers/view" ?>" title="<?= lang(ucfirst($controller_name) . '.new_supplier') ?>">
                    <span class="glyphicon glyphicon-user">&nbsp;</span><?= lang(ucfirst($controller_name) . '.new_supplier') ?>
                </button>

            </div>

            <?= form_close() ?>

        <?php } ?>

        <table class="sales_table_100" id="sale_totals">
            <tr>
                <?php if ($mode != 'requisition') { ?>
                    <th style="width: 55%;"><?= lang('Sales.total') ?></th>
                    <th class="recv-value"><?= to_currency($total) ?></th>
                <?php } else { ?>
                    <th style="width: 55%;"></th>
                    <th style="width: 45%; text-align: right;"></th>
                <?php } ?>
            </tr>
        </table>

        <?php if (count($cart) > 0) { ?>
            <div id="finish_sale">
                <?php if ($mode == 'requisition') { ?>

                    <?= form_open("$controller_name/requisitionComplete", ['id' => 'finish_receiving_form', 'class' => 'form-horizontal']) ?>
                    <?= form_hidden('receiving_request_key', $receiving_request_key) ?>
                    <?php if (!empty($can_control_inventory) && $mode === 'receive') { ?>
                        <label for="historical_effective_date"><?= esc(lang('InventoryControl.effective')) ?></label>
                        <input type="date" name="effective_date" id="historical_effective_date" class="form-control input-sm">
                        <label for="historical_reason"><?= esc(lang('InventoryControl.reason')) ?></label>
                        <input type="text" name="historical_reason" id="historical_reason" maxlength="250" class="form-control input-sm">
                    <?php } ?>

                    <div class="form-group form-group-sm">
                        <label id="comment_label" for="comment"><?= lang('Common.comments') ?></label>
                        <?= form_textarea([
                            'name'  => 'comment',
                            'id'    => 'comment',
                            'class' => 'form-control input-sm',
                            'value' => $comment,
                            'rows'  => '4'
                        ]) ?>

                        <div class="recv-actions">
                        <button type="button" class="btn btn-sm btn-danger pull-left" id="cancel_receiving_button">
                            <span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_receiving') ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-success pull-right" id="finish_receiving_button">
                            <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_receiving') ?>
                        </button>
                        </div>
                    </div>

                    <?= form_close() ?>

                <?php } else { ?>

                    <?= form_open("$controller_name/complete", ['id' => 'finish_receiving_form', 'class' => 'form-horizontal', 'data-plugin-form' => 'true']) ?>
                    <?= form_hidden('receiving_request_key', $receiving_request_key) ?>

                    <div class="form-group form-group-sm">
                        <label id="comment_label" for="comment"><?= lang('Common.comments') ?></label>
                        <?= form_textarea([
                            'name'  => 'comment',
                            'id'    => 'comment',
                            'class' => 'form-control input-sm',
                            'value' => $comment,
                            'rows'  => '4'
                        ]) ?>
                        <?php if ($mode === 'receive' && !empty($can_manage_purchase_fx)): ?>
                            <section class="pos-stock-form" aria-labelledby="purchase-invoice-heading">
                                <h3 id="purchase-invoice-heading"><?= esc(lang('PurchaseFx.invoice_title')) ?></h3>
                                <label for="purchase-currency"><?= esc(lang('PurchaseFx.currency')) ?></label>
                                <select id="purchase-currency" name="purchase_currency" class="form-control">
                                    <option value=""><?= esc(lang('PurchaseFx.invoice_legacy')) ?></option>
                                    <option value="YER">YER</option><option value="SAR">SAR</option><option value="USD">USD</option>
                                </select>
                                <fieldset id="purchase-invoice-fields" disabled hidden>
                                    <p><?= esc(lang('PurchaseFx.invoice_scope')) ?></p>
                                    <p><label><?= esc(lang('Receivings.reference')) ?> <input class="form-control" name="purchase_invoice_reference" maxlength="80" required></label></p>
                                    <p><label><?= esc(lang('PurchaseFx.invoice_date')) ?> <input class="form-control" type="date" name="purchase_invoice_date" value="<?= esc(date('Y-m-d'), 'attr') ?>" required></label></p>
                                    <?php foreach ($cart as $item): $invoiceLine = (int) $item['line']; ?>
                                        <fieldset class="well well-sm">
                                            <legend><?= esc($item['name']) ?></legend>
                                            <p><label><?= esc(lang('PurchaseFx.invoice_unit')) ?> <input class="form-control" name="purchase_unit_price[<?= $invoiceLine ?>]" inputmode="decimal" dir="ltr" required></label></p>
                                            <p><label><?= esc(lang('Sales.discount')) ?> <input class="form-control" name="purchase_discount[<?= $invoiceLine ?>]" inputmode="decimal" dir="ltr" value="0" required></label>
                                                <select class="form-control" name="purchase_discount_type[<?= $invoiceLine ?>]" aria-label="<?= esc(lang('Sales.discount'), 'attr') ?>">
                                                    <option value="fixed"><?= esc(lang('PurchaseFx.invoice_fixed')) ?></option><option value="rate">%</option>
                                                </select></p>
                                            <p><label><?= esc(lang('PurchaseFx.invoice_charges')) ?> <input class="form-control" name="purchase_charges[<?= $invoiceLine ?>]" inputmode="decimal" dir="ltr" value="0" required></label></p>
                                        </fieldset>
                                    <?php endforeach ?>
                                </fieldset>
                            </section>
                        <?php endif ?>
                        <div id="payment_details">
                            <table class="sales_table_100">
                                <tr>
                                    <td><?= lang(ucfirst($controller_name) . '.print_after_sale') ?></td>
                                    <td>
                                        <?= form_checkbox([
                                            'name'    => 'recv_print_after_sale',
                                            'id'      => 'recv_print_after_sale',
                                            'class'   => 'checkbox',
                                            'value'   => 1,
                                            'checked' => $print_after_sale == 1
                                        ]) ?>
                                    </td>
                                </tr>
                                <?php if ($mode == "receive") { ?>
                                    <tr class="purchase-invoice-legacy-field">
                                        <td><?= lang(ucfirst($controller_name) . '.reference') ?></td>
                                        <td>
                                            <?= form_input([
                                                'name'  => 'recv_reference',
                                                'id'    => 'recv_reference',
                                                'class' => 'form-control input-sm',
                                                'value' => $reference,
                                                'size'  => 5
                                            ]) ?>
                                        </td>
                                    </tr>
                                <?php } ?>
                                <tr class="purchase-invoice-legacy-field">
                                    <td><?= lang('Sales.payment') ?></td>
                                    <td>
                                        <?= form_dropdown(
                                            'payment_type',
                                            $payment_options,
                                            [],
                                            [
                                                'id'         => 'payment_types',
                                                'class'      => 'selectpicker show-menu-arrow',
                                                'data-style' => 'btn-default btn-sm',
                                                'data-width' => 'auto'
                                            ]
                                        ) ?>
                                    </td>
                                </tr>
                                <tr class="purchase-invoice-legacy-field">
                                    <td><?= lang('Sales.amount_tendered') ?></td>
                                    <td>
                                        <?= form_input([
                                            'name'  => 'amount_tendered',
                                            'value' => '',
                                            'class' => 'form-control input-sm',
                                            'size'  => '5'
                                        ]) ?>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <div class="recv-actions">
                        <button type="button" class="btn btn-sm btn-danger pull-left" id="cancel_receiving_button">
                            <span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_receiving') ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-success pull-right" id="finish_receiving_button">
                            <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_receiving') ?>
                        </button>
                        </div>
                    </div>

                    <?= form_close() ?>

                <?php } ?>
            </div>
        <?php } ?>
    </div>
</aside>
</div>

<script type="text/javascript">
    $(document).ready(function() {
        $("#item").autocomplete({
            source: '<?= esc("$controller_name/stockItemSearch") ?>',
            minChars: 0,
            delay: 10,
            autoFocus: false,
            select: function(a, ui) {
                $(this).val(ui.item.value);
                $("#add_item_form").submit();
                return false;
            }
        });

        $('#item').focus();

        $('#item, #supplier').keypress(function(event) {
            if (event.which === 13) {
                if (this.value.trim() !== '') {
                    $(this.form).submit();
                }
                return false;
            }
        });

        $('#comment').keyup(function() {
            $.post('<?= esc("$controller_name/setComment") ?>', {
                comment: $('#comment').val()
            });
        });

        $('#recv_reference').keyup(function() {
            $.post('<?= esc("$controller_name/setReference") ?>', {
                recv_reference: $('#recv_reference').val()
            });
        });

        $("#recv_print_after_sale").change(function() {
            $.post('<?= esc("$controller_name/setPrintAfterSale") ?>', {
                recv_print_after_sale: $(this).is(":checked")
            });
        });

        $("#supplier").autocomplete({
            source: '<?= "suppliers/suggest" ?>',
            minChars: 0,
            delay: 10,
            select: function(a, ui) {
                $(this).val(ui.item.value);
                $("#select_supplier_form").submit();
                return false;
            }
        });

        dialog_support.init("a.modal-dlg, button.modal-dlg");

        const purchaseCurrency = document.getElementById('purchase-currency');
        if (purchaseCurrency) {
            const fields = document.getElementById('purchase-invoice-fields');
            const togglePurchaseFields = () => {
                const active = purchaseCurrency.value !== '';
                fields.disabled = !active;
                fields.hidden = !active;
                $('.purchase-invoice-legacy-field').toggle(!active);
            };
            purchaseCurrency.addEventListener('change', togglePurchaseFields);
            togglePurchaseFields();
        }
        $("#finish_receiving_button").click(function() {
            const form = document.getElementById('finish_receiving_form');
            if (!purchaseCurrency || !purchaseCurrency.value || form.reportValidity()) {
                $('#finish_receiving_form').submit();
            }
        });

        $("#cancel_receiving_button").click(function() {
            if (confirm('<?= lang(ucfirst($controller_name) . '.confirm_cancel_receiving') ?>')) {
                $('#finish_receiving_form').attr('action', '<?= esc("$controller_name/cancelReceiving") ?>');
                $('#finish_receiving_form').submit();
            }
        });

        $("#cart_contents input").keypress(function(event) {
            if (event.which == 13) {
                $(this).parents("tr").prevAll("form:first").submit();
            }
        });

        table_support.handle_submit = function(resource, response, stay_open) {
            if (response.success) {
                if (resource.match(/suppliers$/)) {
                    $("#supplier").val(response.id);
                    $("#select_supplier_form").submit();
                } else {
                    $("#item").val(response.id);
                    if (stay_open) {
                        $("#add_item_form").ajaxSubmit();
                    } else {
                        $("#add_item_form").submit();
                    }
                }
            }
        }

        $('[name="price"],[name="quantity"],[name="receiving_quantity"],[name="discount"],[name="description"],[name="serialnumber"]').change(function() {
            $(this).parents("tr").prevAll("form:first").submit()
        });

        $('[name="discount_toggle"]').change(function() {
            const input = $("<input>").attr("type", "hidden").attr("name", "discount_type").val(($(this).prop('checked')) ? 1 : 0);
            $('#cart_' + $(this).attr('data-line')).append($(input));
            $('#cart_' + $(this).attr('data-line')).submit();
        });

    });
</script>

</section>
<?= view('partial/footer') ?>
