<?php
/**
 * @var string    $controller_name
 * @var array     $modes
 * @var array     $mode
 * @var array     $empty_tables
 * @var array     $selected_table
 * @var array     $stock_locations
 * @var array     $stock_location
 * @var array     $cart
 * @var bool      $items_module_allowed
 * @var bool      $change_price
 * @var int       $customer_id
 * @var int       $customer_discount_type
 * @var float     $customer_discount
 * @var float     $customer_total
 * @var string    $customer_required
 * @var float|int $item_count
 * @var float|int $total_units
 * @var float     $subtotal
 * @var array     $taxes
 * @var float     $total
 * @var float     $payments_total
 * @var float     $amount_due
 * @var bool      $payments_cover_total
 * @var array     $payment_options
 * @var array     $reference_code_payment_types
 * @var array     $selected_payment_type
 * @var bool      $pos_mode
 * @var array     $payments
 * @var string    $mode_label
 * @var string    $comment
 * @var bool      $print_after_sale
 * @var bool      $email_receipt
 * @var bool      $price_work_orders
 * @var string    $invoice_number
 * @var int       $cash_mode
 * @var float     $non_cash_total
 * @var float     $cash_amount_due
 * @var array     $config
 */

use App\Libraries\BuiltAssetTags;
use App\Libraries\ItemUnitMath;
use App\Libraries\ReceiptPrint;
use App\Models\Employee;

$modernRegister = env('POS_MODERN_UI', 'on') !== 'off';

?>

<?= view('partial/header', ['salesLayout' => $modernRegister]) ?>
<?php if (!$modernRegister): ?><link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-mobile-sales.css'), 'attr') ?>"><?php endif ?>
<script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-register-update.js'), 'attr') ?>"></script>
<script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-checkout.js'), 'attr') ?>"></script>
<?php if ($modernRegister): ?><script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-sales-workspace.js'), 'attr') ?>"></script><?php endif ?>
<section class="pos-sale-workspace" aria-labelledby="pos-sale-title" data-pos-register="sales"
    data-pos-canonical="<?= esc(site_url($controller_name), 'attr') ?>"
    data-pos-mode="<?= esc($mode, 'attr') ?>" data-pos-draft="<?= esc($inventory_request_key ?? '', 'attr') ?>"
    data-pos-customer="<?= (int) ($customer_id ?? -1) ?>" data-pos-wait="<?= esc(lang('RegisterUpdate.wait'), 'attr') ?>"
    data-pos-error="<?= esc(lang('RegisterUpdate.error'), 'attr') ?>">
    <p class="alert alert-info" data-pos-register-status role="status" hidden></p>
    <header class="pos-sale-intro">
        <div><h1 id="pos-sale-title"><?= esc(lang('Module.sales')) ?></h1><p><?= esc(lang('SalesWorkspace.subtitle')) ?></p></div>
    </header>

<?php
if (isset($error)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error) . '</div>';
}

if (!empty($cash_shift_required)) {
    echo '<p>' . anchor('cash_drawers', esc(lang('CashDrawers.title')), ['class' => 'btn btn-default']) . '</p>';
}
if (!empty($error_message)) {
    echo '<div class="alert alert-dismissible alert-danger">' . esc($error_message) . '</div>';
}

if (!empty($warning)) {
    echo '<div class="alert alert-dismissible alert-warning">' . esc($warning) . '</div>';
}

if (isset($success)) {
    echo '<div class="alert alert-dismissible alert-success">' . esc($success) . '</div>';
}

helper('url');
$quickCheckout = isset($checkout_terms) && empty($fx_price_changes);
if ($quickCheckout) {
    unset($payment_options[lang('Sales.due')]);
}
?>

<?php if (!empty($fx_price_changes)): ?>
<section class="alert alert-warning" id="fx-sale-review" role="status">
    <p><?= esc(lang('FxRetail.cart_stale')) ?></p>
    <ul>
    <?php foreach ($fx_price_changes as $idx => $entry): ?>
        <li><?= esc($cart[$idx]['name']) ?>: <bdi><?= esc($cart[$idx]['price']) ?> YER</bdi> → <bdi><?= esc($entry['unit_price']) ?> YER</bdi></li>
    <?php endforeach ?>
    </ul>
    <?= form_open('sales/reviewRetailPrices', ['id' => 'fx-sale-review-form', 'data-pos-register-update' => '1']) ?>
    <?= form_hidden('review', $fx_price_review) ?>
    <button class="btn btn-default" type="submit"><?= esc(lang('FxRetail.cart_apply')) ?></button>
    <?= form_close() ?>
</section>
<?php endif ?>

<?php if (!$modernRegister): ?>
<div class="pos-sale-columns">
<div id="register_wrapper" class="pos-sale-register">
<?php endif ?>

    <!-- Top register controls -->
    <?= form_open("{$controller_name}/changeMode", ['id' => 'mode_form', 'data-pos-register-update' => '1', 'class' => 'form-horizontal panel panel-default pos-sale-mode-bar']) ?>
        <div class="panel-body form-group">
            <ul>
                <li class="pull-left first_li">
                    <label class="control-label" for="pos-sale-operation"><?= esc(lang('SalesCheckout.operation')) ?></label>
                </li>
                <li class="pull-left">
                    <?= form_dropdown('mode', $modes, $mode, ['id' => 'pos-sale-operation', 'onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                </li>
                <?php if ($config['dinner_table_enable']) { ?>
                    <li class="pull-left first_li">
                        <label class="control-label"><?= lang(ucfirst($controller_name) . '.table') ?></label>
                    </li>
                    <li class="pull-left">
                        <?= form_dropdown('dinner_table', $empty_tables, $selected_table, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                    </li>
                <?php } ?>
                <?php if (count($stock_locations) > 1) { ?>
                    <li class="pull-left">
                        <label class="control-label"><?= lang(ucfirst($controller_name) . '.stock_location') ?></label>
                    </li>
                    <li class="pull-left">
                        <?= form_dropdown('stock_location', $stock_locations, $stock_location, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                    </li>
                <?php } ?>

                <li class="pull-right">
                    <button class="btn btn-default btn-sm modal-dlg" type="button" id="show_suspended_sales_button" data-href="<?= esc("{$controller_name}/suspended") ?>"
                        title="<?= lang(ucfirst($controller_name) . '.suspended_sales') ?>">
                        <span class="glyphicon glyphicon-align-justify">&nbsp;</span><?= lang(ucfirst($controller_name) . '.suspended_sales') ?>
                    </button>
                </li>

                <?php
                $employee = model(Employee::class);
if ($employee->has_grant('reports_sales', session('person_id'))) {
    ?>
                    <li class="pull-right">
                        <?= anchor(
                            "{$controller_name}/manage",
                            '<span class="glyphicon glyphicon-list-alt">&nbsp;</span>' . lang(ucfirst($controller_name) . '.takings'),
                            ['class' => 'btn btn-primary btn-sm', 'id' => 'sales_takings_button', 'title' => lang(ucfirst($controller_name) . '.takings')],
                        ) ?>
                    </li>
                <?php } ?>
            </ul>
        </div>
    <?= form_close() ?>

    <?php if ($modernRegister): ?>
    <div class="pos-sale-columns">
    <div id="register_wrapper" class="pos-sale-register">
    <?php endif ?>
    <?php $tabindex = 0; ?>

    <?= form_open("{$controller_name}/add", ['id' => 'add_item_form', 'data-pos-register-update' => '1', 'class' => 'form-horizontal panel panel-default']) ?>
        <div class="panel-body form-group">
            <ul>
                <li class="pull-left first_li">
                    <label for="item" class="control-label"><?= $mode === 'return' ? esc(lang('LinkedReturn.original')) : ($modernRegister ? esc(lang('SalesWorkspace.scan')) : lang(ucfirst($controller_name) . '.find_or_scan_item_or_receipt')) ?></label>
                </li>
                <li class="pull-left pos-sale-scan-field">
                    <?php if ($modernRegister): ?><span class="glyphicon glyphicon-barcode pos-sale-scan-icon" aria-hidden="true"></span><?php endif ?>
                    <?= form_input(['name' => 'item', 'id' => 'item', 'class' => 'form-control input-sm', 'size' => '50', 'placeholder' => $mode === 'return' ? 'POS 123' : ($modernRegister ? lang('SalesWorkspace.scan_placeholder') : lang('Sales.start_typing_item_name')), 'autocomplete' => 'off', 'enterkeyhint' => 'search', 'tabindex' => ++$tabindex]) ?>
                    <span class="ui-helper-hidden-accessible" role="status"></span><?php if ($modernRegister): ?><kbd class="pos-sale-key">F2</kbd><?php endif ?>
                </li>
                <?php if ($mode !== 'return'): ?><li class="pull-right">
                    <button type="button" id="new_item_button" class="btn btn-info btn-sm pull-right modal-dlg" data-btn-new="<?= lang('Common.new') ?>" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= 'items/view' ?>" title="<?= lang(ucfirst($controller_name) . '.new_item') ?>">
                        <span class="glyphicon glyphicon-plus" aria-hidden="true"></span><span class="pos-sale-new-label"><?= lang(ucfirst($controller_name) . '.new_item') ?></span>
                    </button>
                </li><?php endif; ?>
            </ul>
        </div>
    <?= form_close() ?>

    <?php if ($mode === 'return' && $cart): ?><p class="text-muted"><?= esc(lang('LinkedReturn.return_help')) ?></p><?php endif; ?>

    <!-- Sale Items List -->

    <?php foreach ($cart as $line => $item): ?>
        <?= form_open("{$controller_name}/editItem/{$line}", ['id' => "cart_{$line}"]) ?>
        <?= form_hidden('discount_type', (string) $item['discount_type']) ?>
        <?= form_close() ?>
    <?php endforeach ?>
    <?php if ($modernRegister): ?>
    <div class="pos-sale-cart-heading"><h2><span class="glyphicon glyphicon-shopping-cart" aria-hidden="true"></span> <?= esc(lang('SalesWorkspace.basket')) ?></h2><span class="pos-sale-count"><?= esc(lang('SalesWorkspace.item_count', [count($cart)])) ?></span></div>
    <?php endif ?>
    <div class="pos-sale-table-wrap">
    <table class="sales_table_100 pos-sale-cart" id="register" role="table">
        <thead role="rowgroup">
            <tr role="row">
                <?php if ($modernRegister): ?>
                <th class="pos-th-product" scope="col"><?= esc(lang('SalesWorkspace.product')) ?></th>
                <th class="pos-th-price" scope="col"><?= esc(lang('SalesWorkspace.unit_price')) ?></th>
                <th class="pos-th-qty" scope="col"><?= esc(lang('Sales.quantity')) ?></th>
                <th class="pos-th-discount" scope="col"><?= esc(lang('Sales.discount')) ?></th>
                <th class="pos-th-total" scope="col"><?= esc(lang('Sales.total')) ?></th>
                <th class="pos-th-delete" scope="col"><?= esc(lang('Common.delete')) ?></th>
                <?php else: ?>
                <th style="width: 5%;"><?= lang('Common.delete') ?></th>
                <th style="width: 15%;"><?= lang(ucfirst($controller_name) . '.item_number') ?></th>
                <th style="width: 30%;"><?= lang(ucfirst($controller_name) . '.item_name') ?></th>
                <th style="width: 10%;"><?= lang(ucfirst($controller_name) . '.price') ?></th>
                <th style="width: 10%;"><?= lang(ucfirst($controller_name) . '.quantity') ?></th>
                <th style="width: 15%;"><?= lang(ucfirst($controller_name) . '.discount') ?></th>
                <th style="width: 10%;"><?= lang(ucfirst($controller_name) . '.total') ?></th>
                <th style="width: 5%;"><?= lang(ucfirst($controller_name) . '.update') ?></th>
                <?php endif ?>
            </tr>
        </thead>

        <tbody id="cart_contents" role="rowgroup">
            <?php if (count($cart) === 0) { ?>
                <tr class="pos-sale-cart-empty" role="row">
                    <td role="cell" colspan="<?= $modernRegister ? 6 : 8 ?>">
                        <div class="alert alert-dismissible alert-info"><?= lang(ucfirst($controller_name) . '.no_items_in_cart') ?></div>
                    </td>
                </tr>
            <?php
            } else {
                foreach (array_reverse($cart, true) as $line => $item) {
                    ?>
                    <?php $lineForm = 'cart_' . $line; ?>
                        <tr class="pos-sale-line" role="row">
                            <?php if (!$modernRegister): ?>
                            <td role="cell" class="pos-sale-delete" data-pos-label="<?= esc(lang('Common.delete'), 'attr') ?>">
                                <?= form_open("{$controller_name}/deleteItem/{$line}", ['data-pos-register-update' => '1', 'class' => 'pos-inline-action']);
                                echo '<button type="submit" class="btn btn-link btn-sm" aria-label="' . esc(lang('Common.delete') . ': ' . $item['name'], 'attr') . '"><span class="glyphicon glyphicon-trash" aria-hidden="true"></span></button>';
                                echo form_close();
                                echo form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'location', 'value' => (string) $item['item_location']]);
                                echo form_input(['form' => $lineForm, 'type' => 'hidden', 'name' => 'item_id', 'value' => $item['item_id']]);
                                ?>
                            </td>
                            <?php endif ?>
                            <?php if ($modernRegister): ?>
                                <td role="cell" class="pos-sale-name" data-pos-label="<?= esc(lang('Sales.item_name'), 'attr') ?>">
                                    <?php if ((int) $item['item_type'] === ITEM_TEMP): ?>
                                        <?= form_input(['form' => $lineForm, 'name' => 'name', 'aria-label' => lang('Sales.item_name'), 'class' => 'form-control input-sm', 'value' => $item['name'], 'tabindex' => ++$tabindex]) ?>
                                        <?= form_input(['form' => $lineForm, 'name' => 'item_number', 'aria-label' => lang('Sales.item_number'), 'class' => 'form-control input-sm', 'value' => $item['item_number'], 'tabindex' => ++$tabindex]) ?>
                                        <?= form_input(['form' => $lineForm, 'name' => 'item_description', 'aria-label' => lang('Sales.description'), 'class' => 'form-control input-sm', 'value' => $item['description'], 'tabindex' => ++$tabindex]) ?>
                                    <?php else: ?>
                                        <strong class="pos-sale-product-name"><?= esc($item['name']) . ' ' . esc(implode(' ', [$item['attribute_values'], $item['attribute_dtvalues']])) ?></strong>
                                        <div class="pos-sale-product-meta">
                                            <?php if ($item['item_number'] !== ''): ?><bdi><?= esc($item['item_number']) ?></bdi><?php endif ?>
                                            <?php if ((int) $item['stock_type'] === HAS_STOCK): ?>
                                                <span><?= esc(lang('SalesWorkspace.stock')) ?>:
                                                    <?php if (isset($item['unit_snapshot'])):
                                                        $snapshot  = $item['unit_snapshot'];
                                                        $baseStock = ItemUnitMath::compact(ItemUnitMath::quantity((string) ($item['in_stock'] ?? '0'), true));
                                                        ?>
                                                        <bdi><?= esc($baseStock) ?></bdi> <?= esc(lang('ItemUnits.' . $snapshot['base_code'])) ?>
                                                        <?php if (bccomp($snapshot['factor'], '1', 3) > 0):
                                                            $packs = ItemUnitMath::split($baseStock, $snapshot['factor']);
                                                            ?>
                                                            (<?= esc(lang('SalesWorkspace.equivalent')) ?> <?= esc(($packs['negative'] ? '−' : '') . $packs['packs'] . ' ' . $snapshot['label']) ?><?= bccomp($packs['loose'], '0', 3) !== 0 ? esc(' + ' . ItemUnitMath::compact($packs['loose']) . ' ' . lang('ItemUnits.' . $snapshot['base_code'])) : '' ?>)
                                                        <?php endif ?>
                                                    <?php else: ?>
                                                        <bdi><?= to_quantity_decimals($item['in_stock']) ?></bdi> · <?= esc($item['stock_name']) ?>
                                                    <?php endif ?>
                                                </span>
                                            <?php endif ?>
                                        </div>
                                        <?php if (isset($source_cost_labels[$line])): ?>
                                            <small class="pos-sale-cost-reference" data-pos-source-cost><?= esc(lang($source_cost_labels[$line]['label'])) ?>: <bdi><?= esc($source_cost_labels[$line]['amount']) ?> <?= esc($source_cost_labels[$line]['currency']) ?></bdi></small>
                                        <?php endif ?>
                                        <?php if ($item['allow_alt_description']): ?>
                                            <?= form_input(['form' => $lineForm, 'name' => 'description', 'aria-label' => lang('Sales.description'), 'class' => 'form-control input-sm pos-line-description', 'value' => $item['description'], 'onClick' => 'this.select();']) ?>
                                        <?php else: ?>
                                            <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'description', 'value' => $item['description']]) ?>
                                        <?php endif ?>
                                        <?php if ($item['is_serialized'] && $mode !== 'return'): ?>
                                            <?= form_input(['form' => $lineForm, 'name' => 'serialnumber', 'aria-label' => lang('Sales.serial'), 'class' => 'form-control input-sm pos-line-serial', 'value' => $item['serialnumber'], 'onClick' => 'this.select();']) ?>
                                        <?php else: ?>
                                            <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'serialnumber', 'value' => '']) ?>
                                        <?php endif ?>
                                    <?php endif ?>
                                    <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'location', 'value' => (string) $item['item_location']]) ?>
                                    <?= form_input(['form' => $lineForm, 'type' => 'hidden', 'name' => 'item_id', 'value' => $item['item_id']]) ?>
                                </td>
                            <?php else: ?>
                            <?php if ((int) $item['item_type'] === ITEM_TEMP) { ?>
                                <td role="cell" class="pos-sale-sku" data-pos-label="<?= esc(lang('Sales.item_number'), 'attr') ?>"><?= form_input(['form' => $lineForm, 'name' => 'item_number', 'aria-label' => lang('Sales.item_number'), 'id' => 'item_number', 'class' => 'form-control input-sm', 'value' => $item['item_number'], 'tabindex' => ++$tabindex]) ?></td>
                                <td role="cell" class="pos-sale-name" data-pos-label="<?= esc(lang('Sales.item_name'), 'attr') ?>">
                                    <?= form_input(['form' => $lineForm, 'name' => 'name', 'aria-label' => lang('Sales.item_name'), 'id' => 'name', 'class' => 'form-control input-sm', 'value' => $item['name'], 'tabindex' => ++$tabindex]) ?>
                                </td>
                            <?php } else { ?>
                                <td role="cell" class="pos-sale-sku" data-pos-label="<?= esc(lang('Sales.item_number'), 'attr') ?>"><?= esc($item['item_number']) ?></td>
                                <td role="cell" class="pos-sale-name" data-pos-label="<?= esc(lang('Sales.item_name'), 'attr') ?>">
                                    <?= esc($item['name']) . ' ' . esc(implode(' ', [$item['attribute_values'], $item['attribute_dtvalues']])) ?>
                                    <br>
                                    <?php if ((int) $item['stock_type'] === HAS_STOCK): echo '[' . to_quantity_decimals($item['in_stock']) . ' in ' . esc($item['stock_name']) . ']';
                                    endif; ?>
                                    <?php if (isset($source_cost_labels[$line])): ?>
                                        <small class="pos-sale-cost-reference" data-pos-source-cost>
                                            <?= esc(lang($source_cost_labels[$line]['label'])) ?>:
                                            <bdi><?= esc($source_cost_labels[$line]['amount']) ?> <?= esc($source_cost_labels[$line]['currency']) ?></bdi>
                                        </small>
                                    <?php endif ?>
                                </td>
                            <?php } ?>

                            <?php endif ?>

                            <td role="cell" class="pos-sale-price" data-pos-label="<?= esc(lang('Sales.price'), 'attr') ?>">
                                <?php
                                if ($items_module_allowed && $change_price && $mode !== 'return') {
                                    echo form_input(['form' => $lineForm, 'name' => 'price', 'aria-label' => lang('Sales.price'), 'class' => 'form-control input-sm', 'value' => isset($item['unit_snapshot']) ? ItemUnitMath::compact((string) $item['price']) : to_currency_no_money($item['price']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']);
                                } else {
                                    echo to_currency($item['price']);
                                    echo form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'price', 'value' => isset($item['unit_snapshot']) ? ItemUnitMath::compact((string) $item['price']) : to_currency_no_money($item['price'])]);
                                }
                    ?>
                            </td>

                            <td role="cell" class="pos-sale-qty" data-pos-label="<?= esc(lang('Sales.quantity'), 'attr') ?>">
                                <?php $stepper = $modernRegister && !$item['is_serialized'] && $mode !== 'return'; ?>
                                <?php if ($stepper): ?><div class="pos-sale-stepper" dir="ltr" data-quantity-current="<?= esc((string) $item['quantity'], 'attr') ?>" data-quantity-step="<?= isset($item['unit_snapshot']) && $item['unit_snapshot']['key'] === 'base' && $item['unit_snapshot']['base_code'] !== 'piece' ? '0.5' : '1' ?>"><button type="button" data-pos-quantity="-1" class="btn" aria-label="<?= esc(lang('SalesWorkspace.quantity_down'), 'attr') ?>">−</button><?php endif ?>
                                <?php
                    if ($item['is_serialized']) {
                        echo to_quantity_decimals($item['quantity']);
                        echo form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'quantity', 'value' => $item['quantity']]);
                    } else {
                        echo form_input(['form' => $lineForm, 'name' => 'quantity', 'aria-label' => lang('Sales.quantity'), 'class' => 'form-control input-sm', 'value' => isset($item['unit_snapshot']) ? ItemUnitMath::compact(number_format(abs((float) $item['quantity']), 3, '.', '')) : to_quantity_decimals($mode === 'return' ? ltrim((string) $item['quantity'], '-') : $item['quantity']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']);
                    }
                    ?>
                                <?php if ($stepper): ?><button type="button" data-pos-quantity="1" class="btn" aria-label="<?= esc(lang('SalesWorkspace.quantity_up'), 'attr') ?>">+</button></div><?php endif ?>
                                <?php if ($modernRegister): ?><small class="pos-sale-unit"><?= esc($item['unit_snapshot']['label'] ?? lang('SalesWorkspace.unit')) ?><?php if (isset($item['unit_snapshot']) && bccomp($item['unit_snapshot']['factor'], '1', 3) !== 0): ?> · <?= esc(ItemUnitMath::compact($item['unit_snapshot']['factor']) . ' ' . lang('ItemUnits.' . $item['unit_snapshot']['base_code'])) ?><?php endif ?></small><?php endif ?>
                            </td>

                            <td role="cell" class="pos-sale-discount" data-pos-label="<?= esc(lang('Sales.discount'), 'attr') ?>">
                                <?php if ($mode === 'return'): ?>
                                    <?= esc((int) $item['discount_type'] === PERCENT ? to_decimals($item['discount']) . '%' : to_currency($item['discount'])) ?>
                                    <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'discount', 'value' => $item['discount']]) ?>
                                <?php elseif ($modernRegister): ?>
                                    <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'discount', 'value' => $item['discount_type'] ? to_currency_no_money($item['discount']) : to_decimals($item['discount'])]) ?>
                                    <button class="btn pos-sale-discount-button<?= (float) $item['discount'] > 0 ? ' has-discount' : '' ?>" type="button" data-pos-discount-line="<?= (int) $line ?>" data-discount-amount="<?= esc($item['discount'], 'attr') ?>" data-discount-unit-price="<?= esc($item['price'], 'attr') ?>" aria-haspopup="dialog" aria-label="<?= esc(lang('SalesWorkspace.discount_title') . ': ' . $item['name'], 'attr') ?>"><?= (float) $item['discount'] > 0 ? esc((int) $item['discount_type'] === 1 ? to_currency($item['discount']) : to_decimals($item['discount']) . '%') : '—' ?></button>
                                <?php else: ?>
                                <div class="input-group">
                                    <?= form_input(['form' => $lineForm, 'name' => 'discount', 'aria-label' => lang('Sales.discount'), 'class' => 'form-control input-sm', 'value' => $item['discount_type'] ? to_currency_no_money($item['discount']) : to_decimals($item['discount']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']) ?>
                                    <span class="input-group-btn">
                                        <?= form_checkbox(['form' => $lineForm, 'id' => 'discount_toggle', 'name' => 'discount_toggle', 'value' => 1, 'data-toggle' => 'toggle', 'data-size' => 'small', 'data-onstyle' => 'success', 'data-on' => '<b>' . $config['currency_symbol'] . '</b>', 'data-off' => '<b>%</b>', 'data-line' => $line, 'checked' => $item['discount_type'] === 1]) ?>
                                    </span>
                                </div>
                                <?php endif; ?>
                            </td>

                            <td role="cell" class="pos-sale-line-total" data-pos-label="<?= esc(lang('Sales.total'), 'attr') ?>">
                                <?php
                                if ((int) $item['item_type'] === ITEM_AMOUNT_ENTRY) {
                                    echo form_input(['form' => $lineForm, 'name' => 'discounted_total', 'aria-label' => lang('Sales.total'), 'class' => 'form-control input-sm', 'value' => to_currency_no_money($item['discounted_total']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']);
                                } else {
                                    if ($modernRegister) {
                                        echo '<bdi>' . esc(to_currency_no_money($item['discounted_total'])) . '</bdi><small>' . esc($config['currency_symbol']) . '</small>';
                                    } else {
                                        echo to_currency($item['discounted_total']);
                                    }
                                }
                    ?>
                            </td>

                            <?php if ($modernRegister): ?>
                                <td role="cell" class="pos-sale-delete" data-pos-label="<?= esc(lang('Common.delete'), 'attr') ?>">
                                    <?= form_open("{$controller_name}/deleteItem/{$line}", ['data-pos-register-update' => '1', 'class' => 'pos-inline-action']) ?>
                                    <button type="submit" class="btn btn-link btn-sm" aria-label="<?= esc(lang('Common.delete') . ': ' . $item['name'], 'attr') ?>"><span class="glyphicon glyphicon-trash" aria-hidden="true"></span></button>
                                    <?= form_close() ?>
                                </td>
                            <?php else: ?>
                            <td role="cell" class="pos-sale-update" data-pos-label="<?= esc(lang('Sales.update'), 'attr') ?>">
                                <button type="button" class="btn btn-link" data-pos-update-line="<?= (int) $line ?>" title="<?= esc(lang('Sales.update'), 'attr') ?>" aria-label="<?= esc(lang('Sales.update'), 'attr') ?>">
                                    <span class="glyphicon glyphicon-refresh" aria-hidden="true"></span>
                                </button>
                            </td>
                            <?php endif ?>
                        </tr>
                        <?php if (!$modernRegister): ?>
                        <tr class="pos-sale-line-detail" role="row">
                            <?php if ((int) $item['item_type'] === ITEM_TEMP) { ?>
                                <td class="pos-sale-blank"><?= form_input(['form' => $lineForm, 'type' => 'hidden', 'name' => 'item_id', 'value' => $item['item_id']]) ?></td>
                                <td style="text-align: center;" colspan="6">
                                    <?= form_input(['form' => $lineForm, 'name' => 'item_description', 'aria-label' => lang('Sales.description'), 'id' => 'item_description', 'class' => 'form-control input-sm', 'value' => $item['description'], 'tabindex' => ++$tabindex]) ?>
                                </td>
                                <td class="pos-sale-blank"> </td>
                            <?php } else { ?>
                                <td class="pos-sale-blank">&nbsp;</td>
                                <?php if ($item['allow_alt_description']) { ?>
                                    <td style="color: #2F4F4F;"><?= lang(ucfirst($controller_name) . '.description_abbrv') ?></td>
                                <?php } ?>

                                <td colspan="2" style="text-align: left;">
                                    <?php
                        if ($item['allow_alt_description']) {
                            echo form_input(['form' => $lineForm, 'name' => 'description', 'aria-label' => lang('Sales.description'), 'class' => 'form-control input-sm', 'value' => $item['description'], 'onClick' => 'this.select();']);
                        } else {
                            if ((string) ($item['description'] ?? '') !== '') {
                                echo esc($item['description']);
                                echo form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'description', 'value' => $item['description']]);
                            } else {
                                echo lang(ucfirst($controller_name) . '.no_description');
                                echo form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'description', 'value' => '']);
                            }
                        }
                                ?>
                                </td>
                                <td>&nbsp;</td>
                                <td style="color: #2F4F4F;">
                                    <?php
                                if ($item['is_serialized']) {
                                    echo lang(ucfirst($controller_name) . '.serial');
                                }
                                ?>
                                </td>
                                <td colspan="4" style="text-align: left;">
                                    <?php
                                if ($item['is_serialized'] && $mode !== 'return') {
                                    echo form_input(['form' => $lineForm, 'name' => 'serialnumber', 'aria-label' => lang('Sales.serial'), 'class' => 'form-control input-sm', 'value' => $item['serialnumber'], 'onClick' => 'this.select();']);
                                } else {
                                    echo form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'serialnumber', 'value' => '']);
                                }
                                ?>
                                </td>
                            <?php } ?>
                        </tr>
                        <?php endif ?>
            <?php
                }
            }
?>
        </tbody>
    </table>
    </div>
    <?php if ($modernRegister && count($cart) > 0): ?>
        <div class="pos-sale-cart-footer">
            <span class="pos-sale-last-item"><span class="glyphicon glyphicon-ok" aria-hidden="true"></span> <?= esc(lang('SalesWorkspace.cart_updated')) ?></span>
            <?php if ($mode !== 'return'): ?><button type="button" class="btn btn-default" id="suspend_sale_button"><span class="glyphicon glyphicon-pause" aria-hidden="true"></span> <?= esc(lang('Sales.suspend_sale')) ?></button><?php endif ?>
            <button type="button" class="btn btn-link pos-sale-cancel" id="cancel_sale_button"><span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?= esc(lang('Sales.cancel_sale')) ?></button>
        </div>
    <?php endif ?>
</div>

<!-- Overall Sale -->

<div id="overall_sale" class="panel panel-default pos-sale-summary" tabindex="-1">
    <div class="panel-body">
        <?php if ($modernRegister): ?>
        <h2 class="pos-sale-summary-title"><?= esc(lang('SalesWorkspace.checkout')) ?><span class="glyphicon glyphicon-list-alt" aria-hidden="true"></span></h2>
        <?php endif ?>
        <?php if ($modernRegister): ?>
        <div class="pos-sale-hero">
            <span class="pos-sale-hero-label"><?= esc(lang('Sales.amount_due')) ?></span>
            <strong id="pos-sale-hero-value"><bdi><?= to_currency_no_money($amount_due) ?></bdi><small><?= esc($config['currency_symbol']) ?></small></strong>
            <div class="pos-sale-hero-sub"><span><?= esc(lang('SalesWorkspace.before_discount')) ?> <bdi><?= to_currency($prediscount_subtotal ?? $subtotal) ?></bdi></span><span><?= esc(lang('Sales.discount')) ?> <bdi><?= to_currency($total_discount ?? '0') ?></bdi></span></div>
            <?php if ((float) $payments_total !== 0.0): ?><div class="pos-sale-hero-sub"><span><?= esc(lang('Sales.total')) ?> <bdi><?= to_currency($total) ?></bdi></span><span><?= esc(lang('SalesCheckout.paid')) ?> <bdi><?= to_currency($payments_total) ?></bdi></span></div><?php endif ?>
            <?php foreach ($taxes as $tax): ?><div class="pos-sale-hero-tax"><?= (float) $tax['tax_rate'] ?>% <?= esc($tax['tax_group']) ?> <bdi><?= to_currency_tax($tax['sale_tax_amount']) ?></bdi></div><?php endforeach ?>
        </div>
        <?php endif ?>
        <div class="pos-sale-customer-block">
            <?php if (isset($customer)) { ?>
                <table class="sales_table_100">
                    <tr>
                        <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer') ?></th>
                        <th style="width: 45%; text-align: right;"><?= anchor("customers/view/{$customer_id}", esc($customer), ['class' => 'modal-dlg', 'data-btn-submit' => lang('Common.submit'), 'title' => lang('Customers.update')]) ?></th>
                    </tr>
                    <?php if (!empty($customer_email)) { ?>
                        <tr>
                            <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_email') ?></th>
                            <th style="width: 45%; text-align: right;"><?= esc($customer_email) ?></th>
                        </tr>
                    <?php } ?>
                    <?php if (!empty($customer_address)) { ?>
                        <tr>
                            <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_address') ?></th>
                            <th style="width: 45%; text-align: right;"><?= esc($customer_address) ?></th>
                        </tr>
                    <?php } ?>
                    <?php if (!empty($customer_location)) { ?>
                        <tr>
                            <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_location') ?></th>
                            <th style="width: 45%; text-align: right;"><?= esc($customer_location) ?></th>
                        </tr>
                    <?php } ?>
                    <tr>
                        <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_discount') ?></th>
                        <th style="width: 45%; text-align: right;"><?= ((int) $customer_discount_type === FIXED) ? to_currency($customer_discount) : $customer_discount . '%' ?></th>
                    </tr>
                    <?php if ($config['customer_reward_enable']): ?>
                        <?php if (!empty($customer_rewards)) { ?>
                            <tr>
                                <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.rewards_package') ?></th>
                                <th style="width: 45%; text-align: right;"><?= esc($customer_rewards['package_name']) ?></th>
                            </tr>
                            <tr>
                                <th style="width: 55%;"><?= lang('Customers.available_points') ?></th>
                                <th style="width: 45%; text-align: right;"><?= esc($customer_rewards['points']) ?></th>
                            </tr>
                        <?php } ?>
                    <?php endif; ?>
                    <?php if (isset($customer_total)): ?>
                        <tr data-customer-purchase-total>
                            <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.customer_total') ?></th>
                            <th style="width: 45%; text-align: right;"><?= to_currency($customer_total) ?></th>
                        </tr>
                    <?php endif; ?>
                </table>

                <?= form_open("{$controller_name}/removeCustomer", ['data-pos-register-update' => '1', 'class' => 'pos-inline-action']) ?>
                    <button type="submit" class="btn btn-danger btn-sm" id="remove_customer_button"><span class="glyphicon glyphicon-remove">&nbsp;</span><?= esc(lang('Common.remove') . ' ' . lang('Customers.customer')) ?></button>
                <?= form_close() ?>
            <?php } else { ?>
                <?= form_open("{$controller_name}/selectCustomer", ['id' => 'select_customer_form', 'data-pos-register-update' => '1', 'class' => 'form-horizontal']) ?>
                <div class="form-group" id="select_customer">
                    <label id="customer_label" for="customer" class="control-label" style="margin-bottom: 1em; margin-top: -1em;">
                        <?= $modernRegister ? esc(lang('Customers.customer')) : lang(ucfirst($controller_name) . '.select_customer') . esc(" {$customer_required}") ?><?php if ($modernRegister): ?><small class="pos-customer-optional"><?= esc(lang('SalesWorkspace.customer_optional')) ?></small><?php endif ?>
                    </label>
                    <?php if ($modernRegister): ?><div class="pos-customer-search"><span class="glyphicon glyphicon-user" aria-hidden="true"></span><?php endif ?>
                    <?= form_input(['name' => 'customer', 'id' => 'customer', 'class' => 'form-control input-sm', 'placeholder' => $modernRegister ? lang('SalesWorkspace.customer_search') : lang('Sales.start_typing_customer_name'), 'autocomplete' => 'off', 'enterkeyhint' => 'search']) ?>
                    <?php if ($modernRegister): ?></div><?php endif ?>

                    <button type="button" class="btn btn-info btn-sm modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= 'customers/view' ?>" title="<?= lang(ucfirst($controller_name) . '.new_customer') ?>" aria-label="<?= esc(lang('Sales.new_customer'), 'attr') ?>">
                        <span class="glyphicon glyphicon-user">&nbsp;</span><?= lang(ucfirst($controller_name) . '.new_customer') ?>
                    </button>
                    <button type="button" class="btn btn-default btn-sm modal-dlg" id="show_keyboard_help" data-href="<?= esc("{$controller_name}/salesKeyboardHelp") ?>" title="<?= lang(ucfirst($controller_name) . '.key_title') ?>" aria-label="<?= esc(lang('Sales.key_help'), 'attr') ?>">
                        <span class="glyphicon glyphicon-share-alt">&nbsp;</span><?= lang(ucfirst($controller_name) . '.key_help') ?>
                    </button>
                </div>
                <?= form_close() ?>
            <?php } ?>

        </div>
        <table class="sales_table_100<?= $modernRegister ? ' pos-sale-legacy-totals' : '' ?>" id="sale_totals">
            <tr>
                <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.quantity_of_items', [$item_count]) ?></th>
                <th style="width: 45%; text-align: right;"><?= $total_units ?></th>
            </tr>
            <tr>
                <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.sub_total') ?></th>
                <th style="width: 45%; text-align: right;"><?= to_currency($subtotal) ?></th>
            </tr>
            <?php foreach ($taxes as $tax_group_index => $tax) { ?>
                <tr>
                    <th style="width: 55%;"><?= (float) $tax['tax_rate'] . '% ' . esc($tax['tax_group']) ?></th>
                    <th style="width: 45%; text-align: right;"><?= to_currency_tax($tax['sale_tax_amount']) ?></th>
                </tr>
            <?php } ?>
            <tr>
                <th style="width: 55%; font-size: 150%"><?= lang(ucfirst($controller_name) . '.total') ?></th>
                <th style="width: 45%; font-size: 150%; text-align: right;"><span id="sale_total"><?= to_currency($total) ?></span></th>
            </tr>
        </table>

        <?php if (count($cart) > 0) { // Only show this part if there are Items already in the register?>
            <?php if ($mode !== 'return'): ?>
            <table class="sales_table_100<?= $modernRegister ? ' pos-sale-legacy-totals' : '' ?>" id="payment_totals">
                <tr>
                    <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.payments_total') ?></th>
                    <th style="width: 45%; text-align: right;"><?= to_currency($payments_total) ?></th>
                </tr>
                <tr>
                    <th style="width: 55%; font-size: 120%"><?= lang(ucfirst($controller_name) . '.amount_due') ?></th>
                    <th style="width: 45%; font-size: 120%; text-align: right;"><span id="sale_amount_due"><?= to_currency($amount_due) ?></span></th>
                </tr>
            </table>

            <?php if ($quickCheckout): ?>
                <?= view('sales/checkout_controls', ['modernRegister' => $modernRegister]) ?>
                <details class="pos-checkout-methods" id="checkout-other-payments">
                    <summary><?= esc(lang('SalesCheckout.additional_payments')) ?></summary>
            <?php endif ?>
            <div id="payment_details" tabindex="-1">
                <?php if (!empty($fx_price_changes)) { ?>
                    <a class="btn btn-default" href="#fx-sale-review"><?= esc(lang('FxRetail.cart_apply')) ?></a>
                <?php } elseif ($payments_cover_total) { // Show Complete sale button instead of Add Payment if there is no amount due left?>
                    <?= form_open("{$controller_name}/addPayment", ['id' => 'add_payment_form', 'data-pos-register-update' => '1', 'class' => 'form-horizontal']) ?>
                        <input type="hidden" name="complete_after_payment" value="0">
                        <table class="sales_table_100">
                            <tr>
                                <td><?= lang(ucfirst($controller_name) . '.payment') ?></td>
                                <td>
                                    <?= form_dropdown('payment_type', $payment_options, $selected_payment_type, ['id' => 'payment_types', 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => '100%', 'disabled' => 'disabled']) ?>
                                </td>
                            </tr>
                            <tr>
                                <td><span id="amount_tendered_label"><?= lang(ucfirst($controller_name) . '.amount_tendered') ?></span></td>
                                <td>
                                    <?= form_input([
                                        'name'     => 'amount_tendered',
                                        'id'       => 'amount_tendered',
                                        'class'    => 'form-control input-sm disabled',
                                        'disabled' => 'disabled',
                                        'value'    => '0',
                                        'size'     => '5',
                                        'tabindex' => ++$tabindex,
                                        'onClick'  => 'this.select();',
                                    ]) ?>
                                </td>
                            </tr>
                            <tr class="reference-code-input reference-code-input-hidden">
                                <td style="padding-top: 8px;"><span id='reference_code_label'><?= lang('Sales.reference_code') ?></span></td>
                                <td style="padding-top: 8px;">
                                    <?= form_input([
                                        'name'     => 'reference_code',
                                        'id'       => 'reference_code',
                                        'class'    => 'form-control input-sm non-giftcard-input',
                                        'disabled' => true,
                                        'value'    => '',
                                        'size'     => 5,
                                        'tabindex' => ++$tabindex,
                                        'onClick'  => 'this.select();']);
                    ?>
                                </td>
                            </tr>
                        </table>
                    <?= form_close() ?>

                    <?php
                    // Only show this part if in sale or return mode
                    if ($pos_mode) {
                        $due_payment = false;

                        if (count($payments) > 0) {
                            foreach ($payments as $payment_id => $payment) {
                                if ($payment['payment_type'] === lang(ucfirst($controller_name) . '.due')) {
                                    $due_payment = true;
                                }
                            }
                        }

                        if (!$quickCheckout && (!$due_payment || ($due_payment && isset($customer)))) {
                            ?>
                            <button type="button" class="btn btn-sm btn-success pull-right" id="finish_sale_button" tabindex="<?= ++$tabindex ?>">
                                <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_sale') ?>
                            </button>
                    <?php
                        }
                    }
                    ?>
                <?php } else { ?>
                    <?= form_open("{$controller_name}/addPayment", ['id' => 'add_payment_form', 'data-pos-register-update' => '1', 'class' => 'form-horizontal']) ?>
                        <input type="hidden" name="complete_after_payment" value="0">
                        <table class="sales_table_100">
                            <tr>
                                <td><?= lang(ucfirst($controller_name) . '.payment') ?></td>
                                <td>
                                    <?= form_dropdown('payment_type', $payment_options, $selected_payment_type, ['id' => 'payment_types', 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => '100%']) ?>
                                </td>
                            </tr>
                            <tr>
                                <td><span id="amount_tendered_label"><?= lang(ucfirst($controller_name) . '.amount_tendered') ?></span></td>
                                <td>
                                    <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'class' => 'form-control input-sm non-giftcard-input', 'value' => to_currency_no_money($amount_due), 'size' => '5', 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']) ?>
                                    <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'class' => 'form-control input-sm giftcard-input', 'disabled' => true, 'value' => to_currency_no_money($amount_due), 'size' => '5', 'tabindex' => ++$tabindex]) ?>
                                </td>
                            </tr>
                            <tr class="reference-code-input reference-code-input-hidden">
                                <td style="padding-top: 8px;"><span id='reference_code_label'><?= lang('Sales.reference_code') ?></span></td>
                                <td style="padding-top: 8px;">
                                    <?= form_input([
                                        'name'     => 'reference_code',
                                        'id'       => 'reference_code',
                                        'class'    => 'form-control input-sm non-giftcard-input',
                                        'disabled' => true,
                                        'value'    => '',
                                        'size'     => 5,
                                        'tabindex' => ++$tabindex,
                                        'onClick'  => 'this.select();']);
                    ?>
                                </td>
                            </tr>
                        </table>
                    <?= form_close() ?>

                    <button type="button" class="btn btn-sm btn-success pull-right" id="add_payment_button" tabindex="<?= ++$tabindex ?>">
                        <span class="glyphicon glyphicon-credit-card">&nbsp;</span><?= lang(ucfirst($controller_name) . '.add_payment') ?>
                    </button>
                <?php } ?>

                <?php if (count($payments) > 0) { // Only show this part if there is at least one payment entered.?>
                    <table class="sales_table_100" id="register">
                        <thead>
                            <tr>
                                <th style="width: 10%;"><?= lang('Common.delete') ?></th>
                                <th style="width: 60%;"><?= lang(ucfirst($controller_name) . '.payment_type') ?></th>
                                <th style="width: 20%;"><?= lang(ucfirst($controller_name) . '.payment_amount') ?></th>
                            </tr>
                        </thead>

                        <tbody id="payment_contents">
                            <?php foreach ($payments as $payment_id => $payment) { ?>
                                <tr>
                                    <td><?= form_open("{$controller_name}/deletePayment/" . base64url_encode($payment_id), ['data-pos-register-update' => '1', 'class' => 'pos-inline-action']) ?><button type="submit" class="btn btn-link btn-sm" aria-label="<?= esc(lang('Common.delete'), 'attr') ?>"><span class="glyphicon glyphicon-trash" aria-hidden="true"></span></button><?= form_close() ?></td>
                                    <td><?= $payment['payment_type'] ?></td>
                                    <td style="text-align: right;"><?= to_currency($payment['payment_amount']) ?></td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                <?php } ?>
            </div>

            <?php if ($quickCheckout): ?></details><?php endif ?>
            <?php endif; ?>
            <?= form_open($quickCheckout || $mode === 'return' ? "{$controller_name}/complete" : "{$controller_name}/cancel", ['id' => 'buttons_form', 'data-plugin-form' => 'true']) ?>
            <?php if ($mode === 'return'): ?>
                <?= view('sales/linked_return_review') ?>
            <?php endif; ?>
            <?php if ($quickCheckout): ?>
                <?= form_hidden('checkout_review', $checkout_terms['review']) ?>
                <input type="hidden" name="checkout_intent" id="checkout-intent" value="pay">
            <?php endif ?>
            <?= form_hidden('inventory_request_key', $inventory_request_key ?? '') ?>
            <?php if (!($modernRegister && $quickCheckout) && !empty($can_stock_exception) && in_array($mode, ['sale', 'sale_invoice'], true) && !empty($cart)) { ?>
                <details class="form-group" id="pos-stock-exception">
                    <summary><?= esc(lang('InventoryScoped.exception')) ?></summary>
                    <label for="stock_exception_reason"><?= esc(lang('InventoryScoped.reason')) ?></label>
                    <input class="form-control input-sm" id="stock_exception_reason" name="stock_exception_reason" maxlength="240">
                    <small><?= esc(lang('InventoryScoped.reason_help')) ?></small>
                </details>
            <?php } ?>
            <?php if ($mode === 'sale_invoice' && isset($customer) && !$payments_cover_total) { ?>
                <div class="form-group">
                    <label for="receivable_due_date"><?= esc(lang('ReceivableAging.optional_due_date')) ?></label>
                    <input class="form-control input-sm" type="date" id="receivable_due_date"
                           name="receivable_due_date" min="<?= esc(date('Y-m-d'), 'attr') ?>">
                </div>
            <?php } ?>
            <div class="form-group" id="buttons_sale">
                <?php if (!$modernRegister && $mode !== 'return'): ?><button type="button" class="btn btn-sm btn-default pull-left" id="suspend_sale_button"><span class="glyphicon glyphicon-align-justify">&nbsp;</span><?= lang(ucfirst($controller_name) . '.suspend_sale') ?></button><?php endif; ?>
                <?php if (empty($fx_price_changes) && !$pos_mode && isset($customer)) { // Only show this part if the payment covers the total?>
                    <button type="button" class="btn btn-sm btn-success" id="finish_invoice_quote_button"><span class="glyphicon glyphicon-ok">&nbsp;</span><?= esc($mode_label) ?></button>
                <?php } ?>

                <?php if (!$modernRegister): ?><button type="button" class="btn btn-sm btn-danger pull-right" id="cancel_sale_button"><span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_sale') ?></button><?php endif ?>
            </div>
            <?= form_close() ?>

            <?php if ($quickCheckout || $payments_cover_total || !$pos_mode) { // Only show this part if the payment cover the total?>
                <div class="container-fluid pos-sale-document-options">
                    <?php if ($modernRegister): ?>
                    <div class="pos-sale-print-toggle">
                        <span class="glyphicon glyphicon-print pos-sale-print-icon" aria-hidden="true"></span>
                        <div><strong><?= esc(lang('SalesWorkspace.receipt_after')) ?></strong><small><?= esc(ReceiptPrint::label('auto_download')) ?> · <?= esc(ReceiptPrint::paper($config) === 'a4' ? 'A4' : ReceiptPrint::label(ReceiptPrint::paper($config) === 'thermal-80' ? 'thermal_80' : 'thermal_58')) ?></small></div>
                        <label class="pos-sale-switch" for="sales_print_after_sale"><?= form_checkbox(['name' => 'sales_print_after_sale', 'id' => 'sales_print_after_sale', 'value' => 1, 'checked' => $print_after_sale, 'aria-label' => ReceiptPrint::label('auto_download')]) ?><span aria-hidden="true"></span></label>
                    </div>
                    <details id="pos-sale-document-extra"<?= !empty($can_stock_exception) && !empty($error) ? ' open' : '' ?>><summary><?= esc(lang('SalesWorkspace.document_options')) ?></summary>
                    <?php if ($quickCheckout && !empty($can_stock_exception) && in_array($mode, ['sale', 'sale_invoice'], true) && !empty($cart)): ?>
                        <details class="form-group" id="pos-stock-exception">
                            <summary><?= esc(lang('InventoryScoped.exception')) ?></summary>
                            <label for="stock_exception_reason"><?= esc(lang('InventoryScoped.reason')) ?></label>
                            <input form="buttons_form" class="form-control input-sm" id="stock_exception_reason" name="stock_exception_reason" maxlength="240">
                            <small><?= esc(lang('InventoryScoped.reason_help')) ?></small>
                        </details>
                    <?php endif ?>
                    <?php endif ?>
                    <div class="no-gutter row">
                        <div class="form-group form-group-sm">
                            <div class="col-xs-12">
                                <?= form_label(lang('Common.comments'), 'comments', ['class' => 'control-label', 'id' => 'comment_label', 'for' => 'comment']) ?>
                                <?= form_textarea(['name' => 'comment', 'id' => 'comment', 'class' => 'form-control input-sm', 'value' => $comment, 'rows' => '2']) ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="form-group form-group-sm">
                            <?php if (!$modernRegister): ?><div class="col-xs-6">
                                <label for="sales_print_after_sale" class="control-label checkbox">
                                    <?= form_checkbox(['name' => 'sales_print_after_sale', 'id' => 'sales_print_after_sale', 'value' => 1, 'checked' => $print_after_sale]) ?>
                                    <?= ReceiptPrint::label('auto_download') ?>
                                </label>
                            </div><?php endif ?>
                            <?php if (!empty($customer_email)) { ?>
                                <div class="col-xs-6">
                                    <label for="email_receipt" class="control-label checkbox">
                                        <?= form_checkbox(['name' => 'email_receipt', 'id' => 'email_receipt', 'value' => 1, 'checked' => $email_receipt]) ?>
                                        <?= lang(ucfirst($controller_name) . '.email_receipt') ?>
                                    </label>
                                </div>
                            <?php } ?>
                            <?php if ($mode === 'sale_work_order') { ?>
                                <div class="col-xs-6">
                                    <label for="price_work_orders" class="control-label checkbox">
                                        <?= form_checkbox(['name' => 'price_work_orders', 'id' => 'price_work_orders', 'value' => 1, 'checked' => $price_work_orders]) ?>
                                        <?= lang(ucfirst($controller_name) . '.include_prices') ?>
                                    </label>
                                </div>
                            <?php } ?>
                            <?= pluginContent('sales_register_buttons') ?>
                        </div>
                    </div>
                    <?php if (($mode === 'sale_invoice') && $config['invoice_enable']) { ?>
                        <div class="row">
                            <div class="form-group form-group-sm">
                                <div class="col-xs-6">
                                    <label for="sales_invoice_number" class="control-label checkbox">
                                        <?= lang(ucfirst($controller_name) . '.invoice_enable') ?>
                                    </label>
                                </div>

                                <div class="col-xs-6">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-addon input-sm">#</span>
                                        <?= form_input(['name' => 'sales_invoice_number', 'id' => 'sales_invoice_number', 'class' => 'form-control input-sm', 'value' => $invoice_number]) ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php } ?>
                    <?php if ($modernRegister): ?></details><?php endif ?>
                </div>
        <?php
            }
        }
?>
        <?php if ($modernRegister && $quickCheckout): ?>
            <button type="submit" form="buttons_form" class="btn btn-success pos-sale-primary-finish" data-checkout-submit><span class="pos-sale-finish-label"><span class="glyphicon glyphicon-ok" aria-hidden="true"></span><span data-checkout-button-label><?= esc(lang('SalesCheckout.pay')) ?></span></span><bdi id="pos-sale-finish-amount"><?= to_currency($amount_due) ?></bdi><kbd>F9</kbd></button>
            <p class="pos-sale-finish-hint"><?= esc(lang('SalesWorkspace.finish_hint')) ?></p>
        <?php endif ?>
    </div>
</div>
</div>
<?php if (count($cart) > 0): ?>
    <nav class="pos-sale-quick-actions" aria-label="<?= esc(lang('Sales.register'), 'attr') ?>">
        <div class="pos-sale-quick-amount">
            <span><?= esc(lang('Sales.total')) ?></span>
            <strong><bdi><?= to_currency($total) ?></bdi></strong>
        </div>
        <?php if (!$modernRegister): ?><a href="#item" class="btn btn-default" id="pos-sale-item-shortcut">
            <span class="glyphicon glyphicon-barcode" aria-hidden="true"></span>
            <span><?= esc(lang('Sales.item_name')) ?></span>
        </a>
        <?php if ($quickCheckout): ?>
            <a href="#checkout-amount" class="btn btn-default" id="pos-sale-payment-shortcut">
                <?= esc(lang('Sales.payment')) ?>
            </a>
            <button type="submit" form="buttons_form" class="btn btn-success" data-checkout-submit>
                <span><?= esc(lang('SalesCheckout.pay')) ?></span>
            </button>
        <?php else: ?>
            <a href="#overall_sale" class="btn btn-success" id="pos-sale-payment-shortcut">
                <span class="glyphicon glyphicon-credit-card" aria-hidden="true"></span>
                <span><?= esc(lang('Sales.payment')) ?></span>
            </a>
        <?php endif ?>
        <?php else: ?><a href="#overall_sale" class="btn btn-success" id="pos-sale-payment-shortcut"><?= esc(lang('SalesWorkspace.checkout')) ?></a><?php endif ?>
    </nav>
<?php endif; ?>
<?php if ($modernRegister): ?>
<dialog id="pos-sale-discount-dialog" class="pos-sale-discount-dialog" aria-labelledby="pos-sale-discount-title"
        data-number-locale="<?= esc($config['number_locale'], 'attr') ?>"
        data-currency="<?= esc($config['currency_symbol'], 'attr') ?>"
        data-percent-label="<?= esc(lang('SalesWorkspace.discount_percent'), 'attr') ?>"
        data-fixed-label="<?= esc(lang('SalesWorkspace.discount_fixed'), 'attr') ?>"
        data-percent-help="<?= esc(lang('SalesWorkspace.discount_percent_help'), 'attr') ?>"
        data-fixed-help="<?= esc(lang('SalesWorkspace.discount_fixed_help'), 'attr') ?>"
        data-invalid="<?= esc(lang('SalesWorkspace.discount_invalid'), 'attr') ?>"
        data-percent-max="<?= esc(lang('SalesWorkspace.discount_percent_max'), 'attr') ?>"
        data-fixed-max="<?= esc(lang('SalesWorkspace.discount_fixed_max'), 'attr') ?>">
    <div class="pos-sale-modal-heading">
        <h2 id="pos-sale-discount-title"><?= esc(lang('SalesWorkspace.discount_title')) ?></h2>
        <button type="button" class="btn btn-link" data-pos-discount-cancel aria-label="<?= esc(lang('Common.close'), 'attr') ?>">×</button>
    </div>
    <div class="pos-sale-modal-body">
        <p class="pos-sale-discount-product"><span class="glyphicon glyphicon-tag" aria-hidden="true"></span><strong id="pos-discount-product"></strong></p>
        <div class="pos-sale-discount-field">
            <label for="pos-discount-type"><?= esc(lang('SalesWorkspace.discount_type')) ?></label>
            <select id="pos-discount-type" class="form-control">
                <option value="0"><?= esc(lang('SalesWorkspace.discount_percent')) ?> (%)</option>
                <option value="1"><?= esc(lang('SalesWorkspace.discount_fixed')) ?></option>
            </select>
        </div>
        <div class="pos-sale-discount-field">
            <label for="pos-discount-value" id="pos-discount-label"><?= esc(lang('SalesWorkspace.discount_value')) ?></label>
            <div class="pos-sale-discount-input">
                <input id="pos-discount-value" class="form-control" inputmode="decimal" type="text" dir="ltr" autocomplete="off" maxlength="24" aria-describedby="pos-discount-help pos-discount-error">
                <span id="pos-discount-suffix" aria-hidden="true">%</span>
            </div>
            <small id="pos-discount-help"><?= esc(lang('SalesWorkspace.discount_percent_help')) ?></small>
            <p id="pos-discount-error" role="alert" hidden></p>
        </div>
    </div>
    <div class="pos-sale-modal-actions">
        <button type="button" class="btn btn-success" id="pos-discount-apply"><?= esc(lang('Common.submit')) ?></button>
        <button type="button" class="btn btn-default" data-pos-discount-cancel><?= esc(lang('FormDesign.cancel')) ?></button>
    </div>
</dialog>
<?php endif ?>
<script data-pos-register-init>
PosRegister.configure(function(root) {
    const keyboardShortcuts = <?= json_encode($keyboardShortcuts ?? []) ?>;
    const paymentsCoverTotal = <?= json_encode((bool) $payments_cover_total) ?>;
    const referenceCodePaymentTypes = <?= json_encode($reference_code_payment_types) ?>;
    const shortcutCodes = {
        items: keyboardShortcuts?.items?.code ?? null,
        customers: keyboardShortcuts?.customers?.code ?? null,
        suspend: keyboardShortcuts?.suspend?.code ?? null,
        suspended: keyboardShortcuts?.suspended?.code ?? null,
        amount: keyboardShortcuts?.amount?.code ?? null,
        payment: keyboardShortcuts?.payment?.code ?? null,
        complete: keyboardShortcuts?.complete?.code ?? null,
        finish: keyboardShortcuts?.finish?.code ?? null,
        help: keyboardShortcuts?.help?.code ?? null,
        cancel: keyboardShortcuts?.cancel?.code ?? null
    };

    {
        const item = document.getElementById('item');
        <?php if ($modernRegister): ?>
        window.PosSalesWorkspace?.mount(root);
        <?php endif ?>
        $('#pos-sale-item-shortcut').on('click', function(event) {
            if (item) {
                event.preventDefault();
                item.focus({ preventScroll: true });
                item.scrollIntoView({ block: 'center' });
            }
        });
        $('#pos-sale-payment-shortcut').on('click', function(event) {
            const payment = document.getElementById('checkout-amount') ?? document.getElementById('payment_details') ?? document.getElementById('overall_sale');
            if (payment) {
                event.preventDefault();
                payment.focus({ preventScroll: true });
                payment.scrollIntoView({ block: 'start' });
            }
        });
        const viewport = window.visualViewport;
        const workspace = document.querySelector('.pos-sale-workspace');
        if (viewport && workspace) {
            const adjustSaleKeyboard = function() {
                const active = document.activeElement;
                const editing = active && workspace.contains(active) && active.matches('input:not([type="checkbox"],[type="hidden"]), textarea');
                workspace.classList.toggle('pos-sale-keyboard', Boolean(editing) && window.innerHeight - viewport.height > 160);
            };
            if (window.posSaleViewportListener) viewport.removeEventListener('resize', window.posSaleViewportListener);
            window.posSaleViewportListener = adjustSaleKeyboard;
            viewport.addEventListener('resize', adjustSaleKeyboard);
            workspace.addEventListener('focusin', adjustSaleKeyboard);
            workspace.addEventListener('focusout', function() {
                window.requestAnimationFrame(adjustSaleKeyboard);
            });
        }
        $("input[name='item_number']").change(function() {
            const item_id = $(this).parents('tr').find("input[name='item_id']").val();
            const item_number = $(this).val();
            $.ajax({
                url: "<?= site_url('sales/changeItemNumber') ?>",
                method: 'post',
                data: {
                    'item_id': item_id,
                    'item_number': item_number,
                },
                dataType: 'json'
            });
        });

        $("input[name='name']").change(function() {
            const item_id = $(this).parents('tr').find("input[name='item_id']").val();
            const item_name = $(this).val();
            $.ajax({
                url: "<?= site_url('sales/changeItemName') ?>",
                method: 'post',
                data: {
                    'item_id': item_id,
                    'item_name': item_name,
                },
                dataType: 'json'
            });
        });

        $("input[name='item_description']").change(function() {
            const item_id = $(this).parents('tr').find("input[name='item_id']").val();
            const item_description = $(this).val();
            $.ajax({
                url: "<?= site_url('sales/changeItemDescription') ?>",
                method: 'post',
                data: {
                    'item_id': item_id,
                    'item_description': item_description,
                },
                dataType: 'json'
            });
        });

        $('#item').focus();

        $('#item').autocomplete({
            source: "<?= esc("{$controller_name}/itemSearch") ?>",
            minChars: 0,
            autoFocus: false,
            delay: 500,
            select: function(a, ui) {
                $(this).val(ui.item.value);
                $('#add_item_form').submit();
                return false;
            }
        });

        $('#item, #customer').dblclick(function() {
            $(this).autocomplete('search');
        });

        $('#customer').autocomplete({
            source: "<?= site_url('customers/suggest') ?>",
            minChars: 0,
            delay: 10,
            select: function(a, ui) {
                $(this).val(ui.item.value);
                $('#select_customer_form').submit();
                return false;
            }
        });

        $('#item, #customer').keypress(function(event) {
            if (event.which === 13) {
                if (this.value.trim() !== '') {
                    $(this.form).submit();
                }
                return false;
            }
        });

        $('.giftcard-input').autocomplete({
            source: "<?= site_url('giftcards/suggest') ?>",
            minChars: 0,
            delay: 10,
            select: function(a, ui) {
                $(this).val(ui.item.value);
                $('#add_payment_form').submit();
                return false;
            }
        });

        $('#comment').on('input', function() {
            $.post("<?= esc(site_url("{$controller_name}/setComment")) ?>", {
                comment: $('#comment').val()
            });
        });

        <?php if ($config['invoice_enable']) { ?>
            $('#sales_invoice_number').keyup(function() {
                $.post("<?= esc(site_url("{$controller_name}/setInvoiceNumber")) ?>", {
                    sales_invoice_number: $('#sales_invoice_number').val()
                });
            });

        <?php } ?>

        $('#sales_print_after_sale').change(function() {
            $.post("<?= esc(site_url("{$controller_name}/setPrintAfterSale")) ?>", {
                sales_print_after_sale: $(this).is(':checked')
            });
        });

        $('#price_work_orders').change(function() {
            $.post("<?= esc(site_url("{$controller_name}/setPriceWorkOrders")) ?>", {
                price_work_orders: $(this).is(':checked')
            });
        });

        $('#email_receipt').change(function() {
            $.post("<?= esc(site_url("{$controller_name}/setEmailReceipt")) ?>", {
                email_receipt: $(this).is(':checked')
            });
        });

        $('#receivable_due_date').on('keydown', function(event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });

        const returnChannel = document.getElementById('return-channel');
        if (returnChannel) {
            const syncRefundReference = () => {
                const bank = returnChannel.value === 'bank';
                const field = document.getElementById('return-reference-field');
                const input = document.getElementById('return-reference');
                if (field) field.hidden = !bank;
                if (input) {
                    input.required = bank;
                    input.disabled = !bank;
                    if (!bank) input.value = '';
                }
                const confirmation = document.querySelector('[name="return_confirmed"]');
                if (confirmation) confirmation.checked = false;
            };
            returnChannel.addEventListener('change', syncRefundReference);
            syncRefundReference();
        }
        $('#finish_sale_button').click(function() {
            const form = document.getElementById('buttons_form');
            if (form && !form.reportValidity()) return;
            $('#buttons_form').attr('action', "<?= "{$controller_name}/complete" ?>");
            $('#buttons_form').submit();
        });

        $('#finish_invoice_quote_button').click(function() {
            $('#buttons_form').attr('action', "<?= "{$controller_name}/complete" ?>");
            $('#buttons_form').submit();
        });

        $('#suspend_sale_button').click(function() {
            $('#buttons_form').attr('action', "<?= site_url("{$controller_name}/suspend") ?>");
            $('#buttons_form').submit();
        });

        $('#cancel_sale_button').click(function() {
            if (confirm("<?= lang(ucfirst($controller_name) . '.confirm_cancel_sale') ?>")) {
                $('#buttons_form').attr('action', "<?= site_url("{$controller_name}/cancel") ?>");
                $('#buttons_form').submit();
            }
        });

        $('#add_payment_button').click(function() {
            $('#add_payment_form').find('input[name="complete_after_payment"]').val('0');
            $('#add_payment_form').submit();
        });

        $('#payment_types').change(check_payment_type);
        check_payment_type();

        $('#cart_contents input').keypress(function(event) {
            if (event.which == 13) {
                event.preventDefault();
                if (this.form) $(this.form).submit();
            }
        });

        $('#amount_tendered').keypress(function(event) {
            if (event.which == 13) {
                $('#add_payment_form').submit();
            }
        });

        $('#finish_sale_button').keypress(function(event) {
            if (event.which == 13) {
                $('#finish_sale_form').submit();
            }
        });

        dialog_support.init('a.modal-dlg, button.modal-dlg');

        table_support.handle_submit = function(resource, response) {
            $.notify({
                message: response.message
            }, {
                type: response.success ? 'success' : 'danger'
            })

            if (response.success) {
                if (resource.match(/customers$/)) {
                    $('#customer').val(response.id);
                    $('#select_customer_form').submit();
                } else {
                    const $stock_location = $("select[name='stock_location']").val();
                    $('#item_location').val($stock_location);
                    $('#item').val(response.id);
                    $('#add_item_form').submit();
                }
            }
        }

        $(root).find('[data-pos-update-line]').on('click', function() {
            $('#cart_' + this.dataset.posUpdateLine).submit();
        });

        $(root).find('[name="price"],[name="quantity"],[name="discount"],[name="description"],[name="serialnumber"],[name="discounted_total"]').on('change', function() {
            if (this.form?.id.startsWith('cart_')) $(this.form).submit();
        });

        $(root).find('[name="discount_toggle"]').on('change', function() {
            const form = document.getElementById('cart_' + this.dataset.line);
            if (!form) return;
            form.elements.namedItem('discount_type').value = this.checked ? '1' : '0';
            $(form).submit();
        });
    }

    function check_payment_type() {
        const cash_mode = <?= json_encode($cash_mode) ?>;
        const paymentType = $("#payment_types").val();
        const isGiftCard = paymentType == "<?= lang(ucfirst($controller_name) . '.giftcard') ?>";
        const isCash = paymentType == "<?= lang(ucfirst($controller_name) . '.cash') ?>";
        const needsReferenceCode = referenceCodePaymentTypes.indexOf(paymentType) !== -1;

        if (isGiftCard) {
            $("#sale_total").html("<?= to_currency($total) ?>");
            $("#sale_amount_due").html("<?= to_currency($amount_due) ?>");
            $("#amount_tendered_label").html("<?= lang(ucfirst($controller_name) . '.giftcard_number') ?>");
            $("#amount_tendered:enabled").val('').focus();
            $(".giftcard-input").attr('disabled', false);
            $(".non-giftcard-input").attr('disabled', true);
            $(".giftcard-input:enabled").val('').focus();
            $(".reference-code-input").hide();
        } else if (isCash && cash_mode == '1') {
            $("#sale_total").html("<?= to_currency($non_cash_total) ?>");
            $("#sale_amount_due").html("<?= to_currency($cash_amount_due) ?>");
            $("#amount_tendered_label").html("<?= lang(ucfirst($controller_name) . '.amount_tendered') ?>");
            $("#amount_tendered:enabled").val("<?= to_currency_no_money($cash_amount_due) ?>");
            $(".giftcard-input").attr('disabled', true);
            $(".non-giftcard-input").attr('disabled', false);
            $(".reference-code-input").hide();
        } else {
            $("#sale_total").html("<?= to_currency($non_cash_total) ?>");
            $("#sale_amount_due").html("<?= to_currency($amount_due) ?>");
            $("#amount_tendered_label").html("<?= lang(ucfirst($controller_name) . '.amount_tendered') ?>");
            $("#amount_tendered:enabled").val("<?= to_currency_no_money($amount_due) ?>");
            $(".giftcard-input").attr('disabled', true);
            $(".non-giftcard-input").attr('disabled', false);
            if (needsReferenceCode) {
                $("#reference_code_label").html("<?= lang(ucfirst($controller_name) . '.reference_code') ?>");
                $(".reference-code-input").show();
                $(".reference-code-input input").attr('disabled', false);
            } else {
                $(".reference-code-input").hide();
                $(".reference-code-input input").attr('disabled', true);
            }
        }
    }

    // Add Keyboard Shortcuts/Hotkeys to Sale Register
    document.body.onkeyup = function(event) {
        <?php if ($modernRegister): ?>
        if (!event.altKey && ['F2', 'F4', 'F9'].includes(event.key)) return;
        <?php endif ?>
        if ($(event.target).closest('.modal, dialog').length || $('.modal.in, dialog[open]').length) {
            return;
        }
        if (event.altKey) {
            switch (event.keyCode) {
                case shortcutCodes.items:
                    $("#item").focus();
                    $("#item").select();
                    break;
                case shortcutCodes.customers:
                    $("#customer").focus();
                    $("#customer").select();
                    break;
                case shortcutCodes.suspend:
                    $("#suspend_sale_button").click();
                    break;
                case shortcutCodes.suspended:
                    $("#show_suspended_sales_button").click();
                    break;
                case shortcutCodes.amount:
                    $("#checkout-amount, #amount_tendered").filter(":visible").first().trigger("focus").trigger("select");
                    break;
                case shortcutCodes.payment:
                    $("#add_payment_button").click();
                    break;
                case shortcutCodes.complete:
                    const quickFinish = document.querySelector('.pos-sale-primary-finish, #pos-checkout [data-checkout-submit]');
                    if (quickFinish) {
                        quickFinish.click();
                    } else if (paymentsCoverTotal && $("#finish_sale_button").length) {
                        $("#finish_sale_button").click();
                    } else {
                        $("#add_payment_button").click();
                    }
                    break;
                case shortcutCodes.finish:
                    $("#finish_invoice_quote_button").click();
                    break;
                case shortcutCodes.help:
                    $("#show_keyboard_help").click();
                    break;
            }
        }

        switch (event.keyCode) {
            case shortcutCodes.cancel:
                $("#cancel_sale_button").click();
                break;
        }
    }
});
</script>
</section>
<script>$(PosRegister.start);</script>

<?= view('partial/footer') ?>
