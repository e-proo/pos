<?php
/** @var array $checkout_terms */
$due = bcsub($checkout_terms['cash_total'], $checkout_terms['paid'], $checkout_terms['scale']);
?>
<div class="pos-checkout" id="pos-checkout"
     data-cash-total="<?= esc($checkout_terms['cash_total'], 'attr') ?>"
     data-total="<?= esc($checkout_terms['total'], 'attr') ?>"
     data-paid="<?= esc($checkout_terms['paid'], 'attr') ?>"
     data-scale="<?= (int) $checkout_terms['scale'] ?>"
     data-customer="<?= isset($customer) ? '1' : '0' ?>"
     data-check-help="<?= esc(lang('SalesCheckout.check_default'), 'attr') ?>"
     data-check-label="<?= esc(lang('SalesCheckout.check_received'), 'attr') ?>"
     data-bank-help="<?= esc(lang('SalesCheckout.bank_default'), 'attr') ?>"
     data-cash-help="<?= esc(lang('SalesCheckout.cash_default'), 'attr') ?>"
     data-cash-label="<?= esc(lang('SalesCheckout.amount_entered'), 'attr') ?>"
     data-bank-label="<?= esc(lang('SalesCheckout.bank_received'), 'attr') ?>"
     data-over-label="<?= esc(lang('SalesCheckout.non_cash_overpayment'), 'attr') ?>"
     data-pay-label="<?= esc(lang('SalesCheckout.pay'), 'attr') ?>"
     data-credit-label="<?= esc(lang('SalesCheckout.pay_credit'), 'attr') ?>"
     data-invalid-label="<?= esc(lang('SalesCheckout.invalid_amount'), 'attr') ?>"
     data-change-label="<?= esc(lang('SalesCheckout.change'), 'attr') ?>"
     data-balance-label="<?= esc(lang('Sales.amount_due'), 'attr') ?>"
     data-currency="<?= esc($config['currency_symbol'] ?? '', 'attr') ?>">
    <div class="pos-checkout-method"<?= !$checkout_bank_enabled && !$checkout_check_enabled ? ' hidden' : '' ?>>
        <label for="checkout-method"><?= esc(lang('Sales.payment')) ?></label>
        <select form="buttons_form" name="checkout_method" id="checkout-method" class="form-control">
            <option value="cash"><?= esc(lang('Sales.cash')) ?></option>
            <?php if ($checkout_bank_enabled): ?>
                <option value="bank"><?= esc(lang('SalesCheckout.bank_transfer')) ?></option>
            <?php endif ?>
            <?php if ($checkout_check_enabled): ?>
                <option value="check"><?= esc(lang('Sales.check')) ?></option>
            <?php endif ?>
        </select>
    </div>
    <label for="checkout-amount" id="checkout-amount-label"><?= esc(lang('SalesCheckout.amount_entered')) ?></label>
    <input form="buttons_form" name="checkout_amount" id="checkout-amount" class="form-control"
           type="text" dir="ltr" inputmode="decimal" autocomplete="off" maxlength="20"
           placeholder="<?= esc(lang('SalesCheckout.exact'), 'attr') ?>" aria-describedby="checkout-cash-help checkout-feedback">
    <small id="checkout-cash-help"><?= esc(lang('SalesCheckout.cash_default')) ?></small>
    <div id="checkout-feedback" role="status" aria-live="polite"></div>
    <?php if ($checkout_terms['paid'] === bcadd('0', '0', $checkout_terms['scale']) && bccomp($due, '0', $checkout_terms['scale']) > 0): ?>
        <button type="button" class="btn btn-link" id="checkout-full-credit"><?= esc(lang('SalesCheckout.full_credit')) ?></button>
    <?php endif ?>
    <div id="checkout-credit-options" hidden>
        <label class="pos-checkout-confirm">
            <input type="checkbox" id="checkout-credit-confirm"<?= isset($customer) ? '' : ' disabled' ?>>
            <?= esc(lang('SalesCheckout.confirm_credit')) ?>
        </label>
        <?php if (!isset($customer)): ?>
            <a href="#customer" class="pos-checkout-customer"><?= esc(lang('SalesCheckout.select_customer')) ?></a>
        <?php else: ?>
            <label for="checkout-due-date"><?= esc(lang('ReceivableAging.optional_due_date')) ?></label>
            <input form="buttons_form" class="form-control input-sm" type="date" id="checkout-due-date"
                   name="receivable_due_date" min="<?= esc(date('Y-m-d'), 'attr') ?>" disabled>
        <?php endif ?>
    </div>
    <p id="checkout-short-note" hidden><?= esc(lang('SalesCheckout.short_payment')) ?></p>
    <button type="submit" form="buttons_form" class="btn btn-success pos-checkout-desktop" data-checkout-submit>
        <span><?= esc(lang('SalesCheckout.pay')) ?></span>
    </button>
</div>
