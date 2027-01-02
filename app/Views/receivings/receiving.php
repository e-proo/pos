<?php
use App\Libraries\ItemUnitMath;
use App\Libraries\PurchasePrint;

/**
 * @var string     $controller_name
 * @var array      $modes
 * @var string     $mode
 * @var bool       $show_stock_locations
 * @var array      $stock_locations
 * @var int        $stock_source
 * @var string     $stock_destination
 * @var array      $cart
 * @var bool       $items_module_allowed
 * @var float      $total
 * @var string     $comment
 * @var bool       $print_after_sale
 * @var string     $reference
 * @var array      $payment_options
 * @var array      $config
 * @var array|null $receivingDraft
 */
$inlinePurchase = $mode === 'receive' && !empty($can_manage_purchase_fx);
$currencyFormat = new NumberFormatter($config['number_locale'], NumberFormatter::DECIMAL);
$currencyFormat->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 4);
$currencyFormat->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
$currencyFormat->setAttribute(NumberFormatter::GROUPING_USED, 0);
$receivingDraft = $receivingDraft ?? [];
$draftValue = static function (string $name, string $default = '', ?int $line = null) use ($receivingDraft): string {
    $value = $receivingDraft[$name] ?? null;
    if ($line !== null) {
        $value = is_array($value) ? ($value[$line] ?? null) : null;
    }
    return is_string($value) ? $value : $default;
};
?>

<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<script src="<?= esc(base_url('js/pos-register-update.js?v=csrf1'), 'attr') ?>"></script>
<script src="<?= esc(base_url('js/pos-purchase-preview.js'), 'attr') ?>"></script>
<section class="pos-stock-page pos-stock-register recv-workspace pos-workspace pos-section-page" aria-labelledby="recv-title" data-pos-register="receivings"
    data-pos-canonical="<?= esc(site_url($controller_name), 'attr') ?>"
    data-pos-mode="<?= esc($mode, 'attr') ?>" data-pos-draft="<?= esc($receiving_request_key ?? '', 'attr') ?>"
    data-pos-supplier="<?= (int) ($supplier_id ?? -1) ?>" data-pos-wait="<?= esc(lang('RegisterUpdate.wait'), 'attr') ?>"
    data-pos-error="<?= esc(lang('RegisterUpdate.error'), 'attr') ?>">
    <p class="alert alert-info" data-pos-register-status role="status" hidden></p>
<?= view('receivings/workspace_heading', ['headingId' => 'recv-title', 'sectionKey' => 'register', 'heading' => esc(lang('Module.receivings')),
    'intro' => esc(lang('ReceivingUi.register_intro'))]) ?>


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

    <div class="pw-panel recv-entry pw-fields">
        <?= form_open("$controller_name/changeMode", ['id' => 'mode_form', 'data-pos-register-update' => '1', 'class' => 'form-horizontal panel panel-default']) ?>

        <div class="panel-body form-group">
            <div class="recv-modes">
                <div>
                    <label for="recv-mode"><?= esc(lang(ucfirst($controller_name) . '.mode')) ?></label>
                    <?= form_dropdown('mode', $modes, $mode, ['id' => 'recv-mode', 'class' => 'form-control', 'onchange' => "$('#mode_form').submit();"]) ?>
                </div>
                <?php if ($show_stock_locations): ?>
                    <div>
                        <label for="recv-stock_source"><?= esc(lang(ucfirst($controller_name) . '.stock_source')) ?></label>
                        <?= form_dropdown('stock_source', $stock_locations, $stock_source, ['id' => 'recv-stock_source', 'class' => 'form-control', 'onchange' => "$('#mode_form').submit();"]) ?>
                    </div>
                    <?php if ($mode === 'requisition'): ?>
                        <div>
                            <label for="recv-stock_destination"><?= esc(lang(ucfirst($controller_name) . '.stock_destination')) ?></label>
                            <?= form_dropdown('stock_destination', $stock_locations, $stock_destination, ['id' => 'recv-stock_destination', 'class' => 'form-control', 'onchange' => "$('#mode_form').submit();"]) ?>
                        </div>
                    <?php endif ?>
                <?php endif ?>
            </div>
        </div>
        <?= form_close() ?>
        <?= form_open("$controller_name/add", ['id' => 'add_item_form', 'data-pos-register-update' => '1', 'class' => 'form-horizontal panel panel-default']) ?>
        <div class="panel-body form-group">
            <div class="recv-scan">
                <label for="item" class="control-label">
                    <?php if ($mode == 'receive' or $mode == 'requisition') { ?>
                        <?= esc(lang(ucfirst($controller_name) . '.find_or_scan_item')) ?>
                    <?php } else { ?>
                        <?= esc(lang(ucfirst($controller_name) . '.find_or_scan_item_or_receipt')) ?>
                    <?php } ?>
                </label>
                <?= form_input(['name' => 'item', 'id' => 'item', 'class' => 'form-control input-sm', 'size' => '50', 'placeholder' => lang('Sales.start_typing_item_name'), 'autocomplete' => 'off', 'enterkeyhint' => 'search']) ?>
                <button type="button" id="new_item_button" class="btn btn-info pw-btn pw-secondary btn-sm pull-right modal-dlg" data-btn-submit="<?= esc(lang('Common.submit'), 'attr') ?>" data-btn-new="<?= esc(lang('Common.new'), 'attr') ?>" data-href="<?= "items/view" ?>" title="<?= esc(lang('Sales.new_item'), 'attr') ?>">
                    <span class="glyphicon glyphicon-tag">&nbsp;</span><?= esc(lang('Sales.new_item')) ?>
                </button>
            </div>
        </div>
        <?= form_close() ?>
    </div>

    <!-- Receiving Items List -->
    <section class="recv-cart pw-panel" aria-labelledby="recv-cart-title">
    <div class="pw-head">
        <h2 id="recv-cart-title"><?= esc(lang('ReceivingUi.cart')) ?> <bdi>(<?= count($cart) ?>)</bdi></h2>
        <?php if ($cart): ?>
            <a class="pw-link recv-jump" data-pw-jump="overall_sale" href="<?= esc(current_url() . '#overall_sale', 'attr') ?>"><?= esc(lang('ReceivingUi.summary')) ?></a>
        <?php endif ?>
    </div>

    <div class="pos-stock-register-scroll" role="region" tabindex="0" aria-label="<?= esc(lang('ReceivingUi.cart'), 'attr') ?>">
    <?php foreach ($cart as $line => $item): ?>
        <?= form_open("$controller_name/editItem/$line", ['id' => "cart_$line"]) ?>
        <?= form_hidden('discount_type', (string) $item['discount_type']) ?>
        <?= form_close() ?>
    <?php endforeach ?>
    <table class="sales_table_100" id="register" role="table">
        <thead role="rowgroup">
            <tr role="row">
                <th scope="col" role="columnheader" style="width: 5%;"><?= lang('Common.delete') ?></th>
                <th scope="col" role="columnheader" style="width: 14%;"><?= lang('Sales.item_number') ?></th>
                <th scope="col" role="columnheader" style="width: 19%;"><?= lang(ucfirst($controller_name) . '.item_name') ?></th>
                <th scope="col" role="columnheader" data-pos-cost-heading style="width: <?= $inlinePurchase ? 22 : 10 ?>%;"><?= lang(ucfirst($controller_name) . '.cost') ?></th>
                <th scope="col" role="columnheader" style="width: 8%;"><?= lang(ucfirst($controller_name) . '.quantity') ?></th>
                <th scope="col" role="columnheader" style="width: 9%;"><?= lang(ucfirst($controller_name) . '.ship_pack') ?></th>
                <th scope="col" role="columnheader" style="width: <?= $inlinePurchase ? 10 : 22 ?>%;"><?= lang(ucfirst($controller_name) . '.discount') ?></th>
                <th scope="col" role="columnheader" class="recv-total-heading" style="width: 9%;"><?= lang(ucfirst($controller_name) . '.total') ?></th>
                <th scope="col" role="columnheader" style="width: 4%;"><?= lang(ucfirst($controller_name) . '.update') ?></th>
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

                    <?php
                            $lineForm = 'cart_' . $line;
                    $invoiceLine      = (int) $line;
                    $factor           = (string) $item['receiving_quantity'];
                    $formattedCost    = $currencyFormat->format((float) ($item['pack_price'] ?? $item['price']));
                    $past             = isset($item['unit_snapshot']) ? ($purchaseMeasureDefaults[(int) $item['item_id']] ?? []) : ($purchasePriceDefaults[(int) $item['item_id']] ?? []);
                    $currencyControl  = $inlinePurchase ? view('receivings/purchase_inline_cost', [
                        'invoiceLine' => $invoiceLine, 'past' => $past, 'draftValue' => $draftValue,
                    ]) : '';
                    ?>

                    <tr role="row" class="pos-stock-register-line" data-pos-purchase-row="<?= (int) $line ?>"
                        data-pos-invoice-line="<?= $invoiceLine ?>:<?= (int) $item['item_id'] ?>:<?= (int) $item['item_location'] ?>"
                        data-purchase-factor="<?= esc($factor, 'attr') ?>" data-purchase-measured="<?= isset($item['unit_snapshot']) ? '1' : '0' ?>">
                        <td role="cell" class="pos-stock-register-cell is-delete"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Common.delete')) ?></span><?= form_open("{$controller_name}/deleteItem/{$line}", ['data-pos-register-update' => '1', 'class' => 'pos-inline-action']) ?><button type="submit" class="btn btn-link btn-sm" aria-label="<?= esc(lang('Common.delete'), 'attr') ?>"><span class="glyphicon glyphicon-trash" aria-hidden="true"></span></button><?= form_close() ?></td>
                        <td role="cell" class="pos-stock-register-cell is-sku"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Sales.item_number')) ?></span><?= esc($item['item_number']) ?></td>
                        <td role="cell" class="pos-stock-register-cell is-name" style="text-align: center;"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.item_name')) ?></span>
                            <?= esc($item['name'] . ' ' . implode(' ', [$item['attribute_values'], $item['attribute_dtvalues']])) ?><br>
                            <small><?= esc($item['stock_name']) ?> · <bdi><?= esc(to_quantity_decimals($item['in_stock'])) ?></bdi></small>
                            <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'location', 'value' => (string) $item['item_location']]) ?>
                        </td>

                        <td role="cell" class="pos-stock-register-cell is-price">
                            <span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.cost')) ?></span>
                            <div class="recv-inline-costs">
                                <?php if (isset($item['unit_snapshot'])): ?><small class="pos-unit-help"><?= esc(lang('ItemUnits.price_per')) ?> <?= esc($item['unit_snapshot']['label']) ?></small><?php endif ?>
                                <?= $currencyControl ?>
                                <div class="recv-reference-cost">
                                    <?php if ($items_module_allowed && $mode !== 'requisition'): ?>
                                        <label for="recv-cost-<?= $invoiceLine ?>" data-purchase-yercost-label hidden><?= esc(lang('PurchaseFx.inline_yer')) ?></label>
                                    <?php else: ?>
                                        <small data-purchase-yercost-label hidden><?= esc(lang('PurchaseFx.inline_yer')) ?></small>
                                    <?php endif ?>
                                    <?php if ($items_module_allowed && $mode !== 'requisition'): ?>
                                        <?= form_input([
                                            'form' => $lineForm, 'name' => 'price', 'id' => "recv-cost-$invoiceLine",
                                            'aria-label' => lang('Receivings.cost'), 'class' => 'form-control input-sm',
                                            'value' => $formattedCost, 'inputmode' => 'decimal',
                                            'onClick' => 'this.select();',
                                        ]) ?>
                                    <?php else: ?>
                                        <bdi id="recv-cost-<?= $invoiceLine ?>"><?= esc($item['price']) ?></bdi>
                                        <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'price', 'value' => $formattedCost]) ?>
                                    <?php endif ?>
                                    <?php if ($inlinePurchase): ?>
                                        <span class="recv-converted-cost" data-purchase-comparison title="<?= esc(lang('PurchaseFx.inline_converted'), 'attr') ?>" hidden>
                                            <bdi data-purchase-cart-cost></bdi>
                                            <?php if ($can_control_inventory && $items_module_allowed): ?>
                                                <button type="button" data-purchase-apply class="btn btn-link btn-xs"><?= esc(lang('PurchaseFx.inline_apply')) ?></button>
                                            <?php endif ?>
                                        </span>
                                        <small data-purchase-applied hidden><?= esc(lang('PurchaseFx.inline_applied')) ?></small>
                                    <?php endif ?>
                                </div>
                            </div>
                        </td>

                        <td role="cell" class="pos-stock-register-cell is-quantity"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.quantity')) ?></span>
                            <?= form_input(['form' => $lineForm, 'name' => 'quantity', 'aria-label' => lang('Receivings.quantity'), 'class' => 'form-control input-sm', 'value' => isset($item['unit_snapshot']) ? ItemUnitMath::compact(number_format((float) $item['quantity'], 3, '.', '')) : to_quantity_decimals($item['quantity']), 'onClick' => 'this.select();']) ?>
                        </td>
                        <td role="cell" class="pos-stock-register-cell is-pack"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.ship_pack')) ?></span>
                            <?php if (isset($item['unit_snapshot'])): ?>
                                <span class="pos-unit-receive-label"><?= esc($item['unit_snapshot']['label']) ?> · ×<?= esc(ItemUnitMath::compact((string) $item['unit_snapshot']['factor'])) ?></span>
                                <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'receiving_quantity', 'value' => $item['receiving_quantity']]) ?>
                            <?php else: ?>
                            <?= form_dropdown(
                                'receiving_quantity',
                                $item['receiving_quantity_choices'],
                                $item['receiving_quantity'],
                                ['class' => 'form-control input-sm', 'aria-label' => lang('Receivings.ship_pack'), 'form' => $lineForm],
                            ) ?>
                            <?php endif ?>
                        </td>

                        <?php if ($items_module_allowed && $mode != 'requisition') { ?>
                            <td role="cell" class="pos-stock-register-cell is-discount"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.discount')) ?></span>
                                <div class="input-group" data-purchase-legacy>
                                    <?= form_input(['form' => $lineForm, 'name' => 'discount', 'aria-label' => lang('Receivings.discount'), 'class' => 'form-control input-sm', 'value' => $item['discount_type'] ? to_currency_no_money($item['discount']) : to_decimals($item['discount']), 'onClick' => 'this.select();']) ?>
                                    <span class="input-group-btn">
                                        <?= form_checkbox([
                                            'form'         => $lineForm,
                                            'id'           => 'recv-discount-' . $invoiceLine,
                                            'aria-label'   => lang('Receivings.discount'),
                                            'name'         => 'discount_toggle',
                                            'value'        => 1,
                                            'data-toggle'  => 'toggle',
                                            'data-size'    => 'small',
                                            'data-onstyle' => 'success',
                                            'data-on'      => '<b>' . $config['currency_symbol'] . '</b>',
                                            'data-off'     => '<b>%</b>',
                                            'data-line'    => $line,
                                            'checked'      => $item['discount_type'] === 1,
                                        ]) ?>
                                    </span>
                                </div>
                        <?php } else { ?>
                            <td role="cell" class="pos-stock-register-cell is-discount"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.discount')) ?></span><span data-purchase-legacy><?= esc($item['discount']) ?></span>
                                <?= form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'discount', 'value' => (string) $item['discount']]) ?>

                        <?php } ?>
                            <?php if ($inlinePurchase): ?>
                                <?= view('receivings/purchase_inline_adjustments', [
                                    'invoiceLine' => $invoiceLine, 'draftValue' => $draftValue,
                                ]) ?>
                            <?php endif ?>
                        </td>
                        <td role="cell" class="pos-stock-register-cell is-total"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.total')) ?></span>
                            <bdi data-purchase-legacy><?= to_currency($item['total']) ?></bdi>
                            <bdi data-purchase-cart-total hidden>—</bdi>
                        </td>
                        <td role="cell" class="pos-stock-register-cell is-update"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Receivings.update')) ?></span>
                            <button type="button" class="btn btn-link" data-pos-update-line="<?= (int) $line ?>" title="<?= esc(lang('Receivings.update'), 'attr') ?>" aria-label="<?= esc(lang('Receivings.update'), 'attr') ?>">
                                <span class="glyphicon glyphicon-refresh" aria-hidden="true"></span>
                            </button>
                        </td>
                    </tr>
                    <tr role="row" class="pos-stock-register-description"<?= !$item['allow_alt_description'] && ($item['description'] ?? '') === '' ? ' hidden' : '' ?>>
                        <?php if ($item['allow_alt_description'] == 1) {
                        ?>
                            <td style="color: #2F4F4F;"><?= lang('Sales.description_abbrv') . ':' ?></td>
                        <?php } ?>
                        <td colspan="2" style="text-align: left;">
                            <?php
                            if ($item['allow_alt_description'] == 1) {
                                echo form_input([
                                    'form' => $lineForm,
                                    'name'  => 'description',
                                    'class' => 'form-control input-sm',
                                    'value' => $item['description']
                                ]);
                                } else {
                                    if ($item['description'] != '') {
                                        echo esc($item['description']);
                                        echo form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'description', 'value' => $item['description']]);
                                    } else {
                                        echo '<i>' . lang('Sales.no_description') . '</i>';
                                        echo form_input(['type' => 'hidden', 'form' => $lineForm, 'name' => 'description', 'value' => '']);
                                    }
                                }
                            ?>
                        </td>
                        <td colspan="7"></td>
                    </tr>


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

<aside id="overall_sale" class="panel panel-default pw-panel pw-fields" tabindex="-1" aria-labelledby="recv-summary-title">
    <div class="panel-body">
        <div class="pw-head">
            <h2 id="recv-summary-title"><?= esc(lang('ReceivingUi.summary')) ?></h2>
            <a class="pw-link recv-jump" data-pw-jump="item" href="<?= esc(current_url() . '#item', 'attr') ?>"><?= esc(lang('ReceivingUi.add_item')) ?></a>
        </div>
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

            <?= form_open("$controller_name/removeSupplier", ['data-pos-register-update' => '1', 'class' => 'pos-inline-action']) ?>
                <button class="btn btn-danger btn-sm" id="remove_supplier_button" type="submit"><span class="glyphicon glyphicon-remove">&nbsp;</span><?= esc(lang('Common.remove') . ' ' . lang('Suppliers.supplier')) ?></button>
            <?= form_close() ?>

        <?php } else { ?>

            <?= form_open("$controller_name/selectSupplier", ['id' => 'select_supplier_form', 'data-pos-register-update' => '1', 'class' => 'form-horizontal']) ?>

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

                <button type="button" id="new_supplier_button" class="btn btn-info pw-btn pw-secondary btn-sm modal-dlg" data-btn-submit="<?= esc(lang('Common.submit'), 'attr') ?>" data-href="<?= "suppliers/view" ?>" title="<?= lang(ucfirst($controller_name) . '.new_supplier') ?>">
                    <span class="glyphicon glyphicon-user">&nbsp;</span><?= lang(ucfirst($controller_name) . '.new_supplier') ?>
                </button>

            </div>

            <?= form_close() ?>

        <?php } ?>

        <p data-purchase-invoice-total hidden class="alert alert-info" role="status"></p>
        <table class="sales_table_100" id="sale_totals" data-purchase-legacy>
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
                            'value' => $draftValue('comment', $comment),
                            'rows'  => '2'
                        ]) ?>

                        <div class="recv-actions">
                        <button type="button" class="btn btn-sm btn-danger pull-left" id="cancel_receiving_button">
                            <span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_receiving') ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-success pw-btn pull-right" id="finish_receiving_button">
                            <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_receiving') ?>
                        </button>
                        </div>
                    </div>

                    <?= form_close() ?>

                <?php } else { ?>

                    <?= form_open("$controller_name/complete", ['id' => 'finish_receiving_form', 'class' => 'form-horizontal', 'data-plugin-form' => 'true']) ?>
                    <?= form_hidden('receiving_request_key', $receiving_request_key) ?>

                    <div class="form-group form-group-sm">
                        <?php if ($mode === 'receive' && !empty($can_manage_purchase_fx)): ?>
                            <section class="pos-stock-form pw-fields" aria-labelledby="purchase-invoice-heading">
                                <h3 id="purchase-invoice-heading"><?= esc(lang('PurchaseFx.invoice_title')) ?></h3>
                                <label for="purchase-currency"><?= esc(lang('PurchaseFx.currency')) ?></label>
                                <select id="purchase-currency" name="purchase_currency" class="form-control">
                                    <option value=""><?= esc(lang('PurchaseFx.invoice_legacy')) ?></option>
                                    <?php foreach (['YER', 'SAR', 'USD'] as $currency): ?>
                                        <option value="<?= $currency ?>"<?= $draftValue('purchase_currency') === $currency ? ' selected' : '' ?>><?= $currency ?></option>
                                    <?php endforeach ?>
                                </select>
                                <fieldset id="purchase-invoice-fields" disabled hidden>
                                    <div data-purchase-review hidden
                                         data-url="<?= esc(site_url('receivings/purchasePreview'), 'attr') ?>"
                                         data-csrf="<?= esc(csrf_token(), 'attr') ?>"
                                         data-decimal="<?= esc($currencyFormat->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL), 'attr') ?>"
                                         data-group="<?= esc($currencyFormat->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL), 'attr') ?>"
                                         data-cost-sar="<?= esc(lang('PurchaseFx.inline_sar'), 'attr') ?>"
                                         data-cost-usd="<?= esc(lang('PurchaseFx.inline_usd'), 'attr') ?>"
                                         data-wait="<?= esc(lang('PurchaseFx.preview_wait'), 'attr') ?>"
                                         data-check="<?= esc(lang('PurchaseFx.preview_check'), 'attr') ?>"
                                         data-retry="<?= esc(lang('PurchaseFx.preview_retry'), 'attr') ?>"
                                         data-rate-label="<?= esc(lang('PurchaseFx.preview_rate'), 'attr') ?>"
                                         data-total-label="<?= esc(lang('PurchaseFx.preview_total'), 'attr') ?>">
                                        <input type="hidden" name="purchase_preview_fingerprint" value="" disabled>
                                        <p><?= esc(lang('PurchaseFx.preview_keep')) ?></p>
                                        <p data-purchase-status role="status" aria-live="polite" tabindex="-1"></p>
                                        <button type="button" data-purchase-refresh class="btn btn-default pw-btn pw-secondary"><?= esc(lang('PurchaseFx.preview_refresh')) ?></button>
                                    </div>
                                    <p><?= esc(lang('PurchaseFx.invoice_scope')) ?></p>
                                    <p><label><?= esc(lang('Receivings.reference')) ?> <input class="form-control" name="purchase_invoice_reference" value="<?= esc($draftValue('purchase_invoice_reference'), 'attr') ?>" maxlength="80" required></label></p>
                                    <p><label><?= esc(lang('PurchaseFx.invoice_date')) ?> <input class="form-control" type="date" name="purchase_invoice_date" value="<?= esc($draftValue('purchase_invoice_date', date('Y-m-d')), 'attr') ?>" required></label></p>
                                    <input type="hidden" name="purchase_inline" value="1">

                                </fieldset>
                            </section>
                        <?php endif ?>
                        <div id="payment_details">
                            <table class="sales_table_100">
                                <tr>
                                    <td><label for="recv_print_after_sale"><?= esc(PurchasePrint::label('auto_download')) ?></label></td>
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
                                        <td><label for="recv_reference"><?= esc(lang(ucfirst($controller_name) . '.reference')) ?></label></td>
                                        <td>
                                            <?= form_input([
                                                'name'  => 'recv_reference',
                                                'id'    => 'recv_reference',
                                                'class' => 'form-control input-sm',
                                                'value' => $draftValue('recv_reference', $reference),
                                                'size'  => 5
                                            ]) ?>
                                        </td>
                                    </tr>
                                <?php } ?>
                                <tr class="purchase-invoice-legacy-field">
                                    <td><label for="payment_types"><?= esc(lang('Sales.payment')) ?></label></td>
                                    <td>
                                        <?= form_dropdown(
                                            'payment_type',
                                            $payment_options,
                                            $draftValue('payment_type'),
                                            [
                                                'id'         => 'payment_types',
                                                'class'      => 'form-control'
                                            ]
                                        ) ?>
                                    </td>
                                </tr>
                                <tr class="purchase-invoice-legacy-field">
                                    <td><label for="amount_tendered"><?= esc(lang('Sales.amount_tendered')) ?></label></td>
                                    <td>
                                        <?= form_input([
                                            'name'  => 'amount_tendered',
                                            'id' => 'amount_tendered',
                                            'inputmode' => 'decimal',
                                            'value' => $draftValue('amount_tendered'),
                                            'class' => 'form-control input-sm',
                                            'size'  => '5'
                                        ]) ?>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <details class="pw-disclosure" id="recv-notes"<?= trim($draftValue('comment', $comment)) !== '' ? ' open' : '' ?>>
                            <summary><?= esc(lang('Common.comments')) ?></summary>
                            <label id="comment_label" class="sr-only" for="comment"><?= lang('Common.comments') ?></label>
                            <?= form_textarea([
                                'name'  => 'comment',
                                'id'    => 'comment',
                                'class' => 'form-control input-sm',
                                'value' => $draftValue('comment', $comment),
                                'rows'  => '2'
                            ]) ?>
                        </details>
                        <div class="recv-actions">
                        <button type="button" class="btn btn-sm btn-danger pull-left" id="cancel_receiving_button">
                            <span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_receiving') ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-success pw-btn pull-right" id="finish_receiving_button">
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

<script data-pos-register-init>
    PosRegister.configure(function(root) {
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

        if (!window.matchMedia('(pointer: coarse)').matches) {
            $('#item').focus();
        }

        $('#item, #supplier').keypress(function(event) {
            if (event.which === 13) {
                if (this.value.trim() !== '') {
                    $(this.form).submit();
                }
                return false;
            }
        });

        $('#comment').on('input', function() {
            $.post('<?= esc("$controller_name/setComment") ?>', {
                comment: $('#comment').val()
            });
        });

        $('#recv_reference').on('input', function() {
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
            purchaseCurrency.addEventListener('pos:currency-restored', togglePurchaseFields);
            togglePurchaseFields();
        }
        window.PosPurchasePreview.mount(root);
        $("#finish_receiving_button").click(function() {
            const form = document.getElementById('finish_receiving_form');
            form.requestSubmit();
        });

        $("#cancel_receiving_button").click(function() {
            if (confirm('<?= lang(ucfirst($controller_name) . '.confirm_cancel_receiving') ?>')) {
                $('#finish_receiving_form').attr('action', '<?= esc("$controller_name/cancelReceiving") ?>');
                $('#finish_receiving_form').submit();
            }
        });

        $("#cart_contents input").keypress(function(event) {
            if (event.which == 13) {
                event.preventDefault();
                if (this.form?.id.startsWith('cart_')) $(this.form).submit();
            }
        });

        table_support.handle_submit = function(resource, response) {
            if (response.success) {
                if (resource.match(/suppliers$/)) {
                    $("#supplier").val(response.id);
                    $("#select_supplier_form").submit();
                } else {
                    $("#item").val(response.id);
                    $("#add_item_form").submit();
                }
            }
        }

        $(root).find('[data-pos-update-line]').on('click', function() {
            $('#cart_' + this.dataset.posUpdateLine).submit();
        });

        $(root).find('[name="price"],[name="quantity"],[name="receiving_quantity"],[name="discount"],[name="description"],[name="serialnumber"]').on('change', function() {
            if (this.name === 'price' && ['SAR', 'USD'].includes(purchaseCurrency?.value)) return;
            if (this.form?.id.startsWith('cart_')) $(this.form).submit();
        });

        $(root).find('[name="discount_toggle"]').on('change', function() {
            const form = document.getElementById('cart_' + this.dataset.line);
            if (!form) return;
            form.elements.namedItem('discount_type').value = this.checked ? '1' : '0';
            $(form).submit();
        });

    });
</script>

</section>
<script>$(PosRegister.start);</script>
<?= view('partial/footer') ?>
