<?php
use App\Libraries\ItemUnitMath;
use App\Libraries\ReceiptPrint;

/**
 * @var string $transaction_time
 * @var int    $sale_id
 * @var string $invoice_number
 * @var string $employee
 * @var array  $cart
 * @var float  $discount
 * @var float  $prediscount_subtotal
 * @var float  $subtotal
 * @var array  $taxes
 * @var float  $total
 * @var array  $payments
 * @var float  $amount_change
 * @var string $barcode
 * @var array  $config
 */
?>

<div id="receipt_wrapper" style="font-size: <?= $config['receipt_font_size'] ?>px;">
    <div id="receipt_header">

        <?php if ($config['receipt_show_company_name']) { ?>
            <div id="company_name"><?= nl2br(esc($config['company'])) ?></div>
        <?php } ?>

        <div id="company_address"><?= nl2br(esc($config['address'])) ?></div>
        <div id="company_phone"><?= esc($config['phone']) ?></div>
        <div id="sale_receipt"><?= !empty($receipt_is_return) ? esc(ReceiptPrint::label('return_receipt')) : lang('Sales.receipt') ?></div>
        <div id="sale_time"><?= ($transaction_time) ?></div>
    </div>

    <div id="receipt_general_info">
        <?php if (isset($customer)) { ?>
            <div id="customer"><?= lang('Customers.customer') . esc(": $customer") ?></div>
        <?php } ?>

        <div id="sale_id"><?= lang('Sales.id') . esc(": $sale_id") ?></div>
        <?php if (!empty($original_sale_id)): ?>
            <div><?= esc(lang('Receivables.original_receipt')) ?>: <?= esc('POS ' . $original_sale_id) ?></div>
        <?php endif ?>


        <?php if (!empty($invoice_number)) { ?>
            <div id="invoice_number"><?= lang('Sales.invoice_number') . esc(": $invoice_number") ?></div>
        <?php } ?>

        <div id="employee"><?= lang('Employees.employee') . esc(": $employee") ?></div>
    </div>

    <table id="receipt_items">
        <tr>
            <th style="width: 40%;"><?= lang('Sales.description_abbrv') ?></th>
            <th style="width: 20%;"><?= lang('Sales.price') ?></th>
            <th style="width: 20%;"><?= lang('Sales.quantity') ?></th>
            <th style="width: 20%;" class="total-value"><?= lang('Sales.total') ?></th>
            <?php if ($config['receipt_show_tax_ind']) { ?>
                <th style="width: 20%;"></th>
            <?php } ?>
        </tr>
        <?php
        foreach ($cart as $line => $item) {
            if ($item['print_option'] == PRINT_YES) {
                ?>
                <tr>
                    <td><?= esc(ucfirst($item['name'] . ' ' . $item['attribute_values'])) ?></td>
                    <td><?= to_currency($item['price']) ?></td>
                    <td><?= (isset($item['unit_snapshot']) ? ItemUnitMath::compact((string) $item['quantity']) : to_quantity_decimals($item['quantity'])) ?></td>
                    <td class="total-value"><?= to_currency($item[($config['receipt_show_total_discount'] ? 'total' : 'discounted_total')]) ?></td>
                    <?php if ($config['receipt_show_tax_ind']) { ?>
                        <td><?= esc($item['taxed_flag']) ?></td>
                    <?php } ?>
                </tr>
                <tr>
                    <?php if ($config['receipt_show_description']) { ?>
                        <td colspan="2"><?= esc($item['description']) ?></td>
                    <?php } ?>

                    <?php if ($config['receipt_show_serialnumber']) { ?>
                        <td><?= esc($item['serialnumber']) ?></td>
                    <?php } ?>
                </tr>
                <?php if ($item['discount'] > 0) { ?>
                    <tr>
                        <?php if ($item['discount_type'] == FIXED) { ?>
                            <td colspan="3" class="discount"><?= to_currency($item['discount']) . " " . lang('Sales.discount') ?></td>
                        <?php } elseif ($item['discount_type'] == PERCENT) { ?>
                            <td colspan="3" class="discount"><?= to_decimals($item['discount']) . " " . lang('Sales.discount_included') ?></td>
                        <?php } ?>
                        <td class="total-value"><?= to_currency($item['discounted_total']) ?></td>
                    </tr>
        <?php
                }
            }
        }
        ?>

        <?php if ($config['receipt_show_total_discount'] && $discount > 0) { ?>
            <tr>
                <td colspan="3" style="text-align: right; border-top: 2px solid #000000;"><?= lang('Sales.sub_total') ?></td>
                <td style="text-align: right; border-top:2px solid #000000;"><?= to_currency($prediscount_subtotal) ?></td>
            </tr>
            <tr>
                <td colspan="3" class="total-value"><?= lang('Sales.customer_discount') ?>:</td>
                <td class="total-value"><?= to_currency($discount * -1) ?></td>
            </tr>
        <?php } ?>

        <?php if ($config['receipt_show_taxes']) { ?>
            <tr>
                <td colspan="3" style="text-align: right; border-top: 2px solid #000000;"><?= lang('Sales.sub_total') ?></td>
                <td style="text-align: right; border-top: 2px solid #000000;"><?= to_currency($subtotal) ?></td>
            </tr>
            <?php foreach ($taxes as $tax_group_index => $tax) { ?>
                <tr>
                    <td colspan="3" class="total-value"><?= (float)$tax['tax_rate'] . '% ' . esc($tax['tax_group']) ?>:</td>
                    <td class="total-value"><?= to_currency_tax($tax['sale_tax_amount']) ?></td>
                </tr>
        <?php
            }
        }
        ?>

        <tr></tr>

        <?php $border = (!$config['receipt_show_taxes'] && !($config['receipt_show_total_discount'] && $discount > 0)); ?>
        <tr>
            <td colspan="3" style="text-align: right;<?= $border ? ' border-top: 2px solid black;' : '' ?>"><?= lang('Sales.total') ?></td>
            <td style="text-align: right;<?= $border ? ' border-top: 2px solid black;' : '' ?>"><?= to_currency($total) ?></td>
        </tr>

        <tr>
            <td colspan="4">&nbsp;</td>
        </tr>

        <?php if (!empty($receipt_is_return)): ?>
            <?php $rows = empty($receipt_return_settlement) ? [[ReceiptPrint::label('settlement'), lang('CustomerActivity.unknown'), false]] : ReceiptPrint::returnSettlement($receipt_return_settlement); ?>
            <?php foreach ($rows as [$label, $amount, $isMoney]): ?>
                <tr><td colspan="3"><?= esc($label) ?></td><td class="total-value"><?= esc($isMoney ? to_currency($amount) : $amount) ?></td></tr>
            <?php endforeach; ?>
        <?php elseif (isset($receipt_financial)): ?>
            <?php foreach ($receipt_financial['methods'] as $method => $amount): ?>
            <tr><td colspan="3"><?= esc($method) ?></td><td class="total-value"><?= esc(to_currency($amount)) ?></td></tr>
            <?php endforeach ?>
            <tr><td colspan="3"><?= esc(lang('SalesCheckout.paid')) ?></td><td class="total-value"><?= esc(to_currency($receipt_financial['paid'])) ?></td></tr>
            <?php if (bccomp($receipt_financial['due'], '0', 4) > 0): ?>
            <tr><td colspan="3"><?= esc(lang('SalesCheckout.unpaid')) ?></td><td class="total-value"><?= esc(to_currency($receipt_financial['due'])) ?></td></tr>
            <?php endif ?>
            <?php if (bccomp($receipt_financial['change'], '0', 4) > 0): ?>
            <tr><td colspan="3"><?= esc(lang('SalesCheckout.change')) ?></td><td class="total-value"><?= esc(to_currency($receipt_financial['change'])) ?></td></tr>
            <?php endif ?>
            <?php if (isset($cur_giftcard_value) && array_key_exists(lang('Sales.giftcard'), $receipt_financial['methods'])): ?>
            <tr><td colspan="3"><?= esc(lang('Sales.giftcard_balance')) ?></td><td class="total-value"><?= esc(to_currency($cur_giftcard_value)) ?></td></tr>
            <?php endif ?>
        <?php else: ?>
        <?php
        $only_sale_check = false;
        $show_giftcard_remainder = false;
        foreach ($payments as $payment_id => $payment) {
            $only_sale_check |= $payment['payment_type'] == lang('Sales.check');
            $splitpayment = explode(':', $payment['payment_type']);
            $show_giftcard_remainder |= $splitpayment[0] == lang('Sales.giftcard');
        ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= esc($splitpayment[0]) ?> </td>
                <td class="total-value"><?= to_currency($payment['payment_amount'] * -1) ?></td>
            </tr>
        <?php } ?>

        <tr>
            <td colspan="4">&nbsp;</td>
        </tr>

        <?php if (isset($cur_giftcard_value) && $show_giftcard_remainder) { ?>
            <tr>
                <td colspan="3" style="text-align: right;"><?= lang('Sales.giftcard_balance') ?></td>
                <td class="total-value"><?= to_currency($cur_giftcard_value) ?></td>
            </tr>
        <?php } ?>
        <tr>
            <td colspan="3" style="text-align: right;"> <?= lang($amount_change >= 0 ? ($only_sale_check ? 'Sales.check_balance' : 'Sales.change_due') : 'Sales.amount_due') ?> </td>
            <td class="total-value"><?= to_currency($amount_change) ?></td>
        </tr>
        <?php endif ?>
    </table>

    <?php if (ReceiptPrint::returnPolicy($config['return_policy'] ?? '') !== ''): ?>
        <div id="sale_return_policy"><?= nl2br(esc(ReceiptPrint::returnPolicy($config['return_policy'] ?? ''))) ?></div>
    <?php endif ?>

    <div id="barcode">
        <?= $barcode ?><br>
        <?= $sale_id ?>
    </div>
</div>
