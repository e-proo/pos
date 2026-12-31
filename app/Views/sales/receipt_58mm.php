<?php
use App\Libraries\ItemUnitMath;
use App\Libraries\ReceiptPrint;
use App\Libraries\SaleTenderPolicy;

/** Compact thermal printout. The cart, taxes and payment amounts are the same as in the sale. */
$compact         = !empty($compact_checkout);
$originalDue     = $compact ? (string) $checkout_original_due : '0';
$credit          = bccomp($originalDue, '0', 2) > 0;
$receiptFontSize = $config['receipt_font_size'] ?? null;
$fontSize        = is_numeric($receiptFontSize) && (float) $receiptFontSize > 0
    ? max(11, (float) $receiptFontSize) : 12;
$showDiscounts         = !empty($config['receipt_show_total_discount']);
$displayTax            = !empty($config['receipt_show_taxes']);
$currency              = trim((string) ($config['currency_code'] ?? ''));
$itemMoney             = static fn ($value): string => $currency === '' ? to_currency($value) : to_currency_no_money($value);
$count                 = '0';
$paid                  = '0';
$methods               = [];
$onlySaleCheck         = false;
$showGiftcardRemainder = false;

foreach ($cart as $item) {
    $count = bcadd($count, (string) $item['quantity'], quantity_decimals());
}

foreach ($payments as $payment) {
    $method = explode(':', $payment['payment_type'], 2)[0];
    if ($compact) {
        if (empty($payment['cash_adjustment']) && $payment['payment_type'] !== lang('Sales.cash_adjustment')) {
            $paid  = bcadd($paid, (string) $payment['payment_amount'], 2);
            $label = in_array($method, SaleTenderPolicy::bankTypes(), true)
                ? lang('SalesCheckout.bank_transfer') : $method;
            $methods[$label] = true;
        }
    } else {
        $onlySaleCheck         = $onlySaleCheck         || $payment['payment_type'] === lang('Sales.check');
        $showGiftcardRemainder = $showGiftcardRemainder || $method === lang('Sales.giftcard');
    }
}
$change = bccomp((string) $amount_change, '0', 2) > 0 ? (string) $amount_change : '0';

$detail = static function (string $label, $value, string $class = '', string $id = ''): void { ?>
    <div class="thermal-line <?= esc($class, 'attr') ?>"<?= $id !== '' ? ' id="' . esc($id, 'attr') . '"' : '' ?>>
        <dt><?= esc($label) ?></dt>
        <dd><bdi><?= esc($value) ?></bdi></dd>
    </div>
<?php };
?>
<div id="receipt_wrapper_58" class="receipt_wrapper_58 thermal-receipt"
     style="--thermal-font-size: <?= $fontSize ?>px;">
    <div class="thermal-heading">
        <div class="thermal-title"><?= esc((!empty($receipt_is_return) ? ReceiptPrint::label('return_receipt') : lang($credit ? 'SalesCheckout.credit_receipt' : 'SalesCheckout.thermal_sale_receipt'))) ?></div>
        <?php if (!empty($config['receipt_show_company_name'])): ?>
            <div class="thermal-shop"><?= esc($config['company']) ?></div>
        <?php endif ?>
        <?php if (!empty($config['address'])): ?>
            <div><?= nl2br(esc($config['address'])) ?></div>
        <?php endif ?>
        <?php if (!empty($config['phone'])): ?>
            <div class="thermal-phone"><bdi><?= esc($config['phone']) ?></bdi></div>
        <?php endif ?>
    </div>

    <dl id="receipt_general_info" class="thermal-details">
        <?php if (!empty($customer)) { $detail(lang('Customers.customer'), $customer, '', 'customer'); } ?>
        <?php $detail(lang('Sales.id'), $sale_id, '', 'sale_id'); ?>
        <?php if (!empty($receipt_return_settlement['original_sale_id'])) { $detail(lang('Receivables.original_receipt'), 'POS ' . $receipt_return_settlement['original_sale_id']); } ?>
        <?php if (!empty($invoice_number)) { $detail(lang('Sales.invoice_number'), $invoice_number, '', 'invoice_number'); } ?>
        <?php $detail(lang('Sales.date'), $transaction_time); ?>
        <?php $detail(lang('Employees.employee'), $employee, '', 'employee'); ?>
    </dl>

    <table class="thermal-items">
        <colgroup><col class="thermal-col-item"><col class="thermal-col-qty"><col class="thermal-col-money"><col class="thermal-col-money"></colgroup>
        <thead>
            <tr>
                <th scope="col"><?= esc(lang('SalesCheckout.thermal_item')) ?></th>
                <th scope="col"><?= esc(lang('Sales.quantity')) ?></th>
                <th scope="col"><?= esc(lang('Items.unit_price')) ?></th>
                <th scope="col"><?= esc(lang('Sales.total')) ?></th>
            </tr>
        </thead>
        <?php foreach ($cart as $item): ?>
            <tbody class="thermal-item">
                <tr>
                    <td>
                        <bdi class="thermal-product-name"><?= esc(trim($item['name'] . ' ' . ($item['attribute_values'] ?? ''))) ?></bdi>
                        <?php if (!empty($config['receipt_show_serialnumber']) && !empty($item['serialnumber'])): ?>
                            <bdi class="thermal-product-code"><?= esc($item['serialnumber']) ?></bdi>
                        <?php endif ?>
                    </td>
                    <td><bdi><?= esc((isset($item['unit_snapshot']) ? ItemUnitMath::compact((string) $item['quantity']) : to_quantity_decimals($item['quantity']))) ?></bdi></td>
                    <td><bdi><?= esc($itemMoney($item['price'])) ?></bdi></td>
                    <td><bdi><?= esc($itemMoney($item[$showDiscounts ? 'total' : 'discounted_total'])) ?></bdi></td>
                </tr>
                <?php if ($item['discount'] > 0): ?>
                    <tr class="thermal-item-discount">
                        <td colspan="3">
                            <?= esc(lang('Sales.discount')) ?>
                            <bdi><?= esc($item['discount_type'] == FIXED ? $itemMoney($item['discount']) : to_decimals($item['discount']) . '%') ?></bdi>
                        </td>
                        <td><bdi><?= esc($itemMoney($item['discounted_total'])) ?></bdi></td>
                    </tr>
                <?php endif ?>
            </tbody>
        <?php endforeach ?>
    </table>

    <dl class="thermal-summary">
        <?php $detail(lang('SalesCheckout.thermal_quantity_total'), to_quantity_decimals($count)); ?>
        <?php if ($showDiscounts && $discount > 0): ?>
            <?php $detail(lang('Sales.sub_total'), to_currency($prediscount_subtotal)); ?>
            <?php $detail(lang('Sales.discount'), to_currency($discount * -1)); ?>
        <?php endif ?>
        <?php if ($displayTax): ?>
            <?php $detail(lang('Sales.sub_total'), to_currency($subtotal)); ?>
            <?php foreach ($taxes as $tax): ?>
                <?php $detail((float) $tax['tax_rate'] . '% ' . $tax['tax_group'], to_currency_tax($tax['sale_tax_amount'])); ?>
            <?php endforeach ?>
        <?php endif ?>
        <?php $detail(lang('SalesCheckout.thermal_final_total'), to_currency($total), 'thermal-grand-total'); ?>
    </dl>

    <dl class="totals_58 thermal-payment">
        <?php if (!empty($receipt_is_return)): ?>
            <?php if (!empty($receipt_return_settlement)): ?>
                <?php foreach (ReceiptPrint::returnSettlement($receipt_return_settlement) as [$label, $amount, $isMoney]) {
                    $detail($label, $isMoney ? to_currency($amount) : $amount, 'thermal-balance');
                } ?>
            <?php else: ?>
                <?php $detail(ReceiptPrint::label('settlement'), lang('CustomerActivity.unknown')); ?>
            <?php endif ?>
        <?php elseif (isset($receipt_financial)): ?>
            <?php foreach ($receipt_financial['methods'] as $method => $amount) { $detail($method, to_currency($amount)); } ?>
            <?php $detail(lang('SalesCheckout.paid'), to_currency($receipt_financial['paid'])); ?>
            <?php if (bccomp($receipt_financial['due'], '0', 4) > 0) { $detail(lang('SalesCheckout.unpaid'), to_currency($receipt_financial['due']), 'thermal-balance'); } ?>
            <?php if (bccomp($receipt_financial['change'], '0', 4) > 0) { $detail(lang('SalesCheckout.change'), to_currency($receipt_financial['change']), 'thermal-balance'); } ?>
        <?php elseif ($compact): ?>
            <?php if ($methods !== []): ?>
                <?php $detail(lang('SalesCheckout.thermal_payment_method'), implode(' / ', array_keys($methods))); ?>
            <?php endif ?>
            <?php $detail(lang('SalesCheckout.paid'), to_currency(bcsub($paid, $change, 2))); ?>
            <?php if ($credit): ?>
                <?php $detail(lang('SalesCheckout.unpaid'), to_currency($originalDue), 'thermal-balance'); ?>
            <?php elseif (bccomp($change, '0', 2) > 0): ?>
                <?php $detail(lang('SalesCheckout.change'), to_currency($change), 'thermal-balance'); ?>
            <?php endif ?>
        <?php else: ?>
            <?php foreach ($payments as $payment): ?>
                <?php $detail(explode(':', $payment['payment_type'], 2)[0], to_currency($payment['payment_amount'] * -1)); ?>
            <?php endforeach ?>
            <?php if (isset($cur_giftcard_value) && $showGiftcardRemainder): ?>
                <?php $detail(lang('Sales.giftcard_balance'), to_currency($cur_giftcard_value)); ?>
            <?php endif ?>
            <?php $detail(lang($amount_change >= 0 ? ($onlySaleCheck ? 'Sales.check_balance' : 'Sales.change_due') : 'Sales.amount_due'), to_currency($amount_change)); ?>
        <?php endif ?>
    </dl>

    <?php if (ReceiptPrint::returnPolicy($config['return_policy'] ?? '') !== ''): ?>
        <div class="thermal-footnote"><?= nl2br(esc(ReceiptPrint::returnPolicy($config['return_policy'] ?? ''))) ?></div>
    <?php endif ?>
</div>
