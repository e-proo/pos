<?php
use App\Libraries\BuiltAssetTags;
use App\Libraries\PurchasePrint;

$t             = static fn (string $key): string => esc(lang('SupplierPayables.' . $key));
$id            = (int) $invoice['invoice_id'];
$path          = "supplier-payables/invoice/{$id}";
$opened        = $invoice['terms_id'] !== null;
$posted        = $invoice['status'] === 'posted';
$draft         = $payment_draft ?? [];
$value         = static fn (string $key, string $fallback = ''): string => is_string($draft[$key] ?? null) ? $draft[$key] : $fallback;
$withPayment   = $opened || $value('first_payment_mode') === '1' || $value('invoice_amount') !== '' || $value('payment_amount') !== '' || $value('reference') !== '';
$currency      = $invoice['currency_code'];
$drawerChoices = static function (array $drawers, string $id, callable $t, string $selected = ''): void {
    ?>
    <label for="<?= esc($id, 'attr') ?>"><?= $t('drawer') ?></label>
    <select class="form-control" name="cash_up_id" id="<?= esc($id, 'attr') ?>">
        <option value=""><?= $t('no_drawer') ?></option>
        <?php foreach ($drawers as $drawer): ?>
            <option value="<?= (int) $drawer['cashup_id'] ?>" <?= $selected === (string) $drawer['cashup_id'] ? 'selected' : '' ?>>#<?= (int) $drawer['cashup_id'] ?> · <?= esc($drawer['description']) ?> · <?= esc($drawer['open_date']) ?></option>
        <?php endforeach ?>
    </select>
    <?php
};
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace pos-workspace pos-section-page" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" aria-labelledby="supplier-invoice-title">
<?= view('receivings/workspace_heading', ['headingId' => 'supplier-invoice-title', 'sectionKey' => 'payables', 'heading' => esc($invoice['company_name']) . ' · <bdi>' . esc($invoice['invoice_reference']) . '</bdi>', 'backPath' => 'supplier-payables?supplier=' . (int) $invoice['supplier_id'], 'backLabel' => $t('title'), 'supplierId' => (int) $invoice['supplier_id'], 'supplierName' => $invoice['company_name'], 'documentLabel' => $invoice['invoice_reference']]) ?>
    <?php if ($saved): ?><p class="alert alert-success" role="status"><?= $t('saved') ?></p><?php endif ?>
    <?php if ($error !== null): ?>
        <?php $label = $error === 'shift_required' ? 'CashDrawers.error_shift_required' : 'SupplierPayables.error_' . $error; ?>
        <p class="alert alert-danger" role="alert"><?= lang($label) === $label ? $t('error_invalid_payment') : esc(lang($label)) ?></p>
    <?php endif ?>
    <div class="pw-actions print_hide">
        <?= anchor('purchase-invoices/' . $id . '/document', '<span class="glyphicon glyphicon-print" aria-hidden="true"></span> ' . esc(PurchasePrint::label('open_invoice')), ['class' => 'btn btn-primary pw-btn']) ?>
    </div>
    <div class="recv-columns recv-payment">
    <section class="pos-stock-module pw-panel">
        <h2><?= $t('summary') ?></h2>
        <dl>
            <dt><?= $t('invoice_total') ?></dt><dd><bdi><?= esc($invoice['invoice_total'] . ' ' . $invoice['currency_code']) ?></bdi></dd>
            <dt><?= $t('invoice_date') ?></dt><dd><bdi><?= esc($invoice['invoice_date']) ?></bdi></dd>
            <?php if ($opened): ?>
                <dt><?= $t('due') ?></dt><dd><bdi><?= esc($invoice['due_date'] ?? lang('SupplierPayables.undated')) ?></bdi></dd>
                <dt><?= $t('balance') ?></dt><dd data-testid="supplier-balance"><bdi><?= esc($balance . ' ' . $invoice['currency_code']) ?></bdi></dd>
                <dt><?= $t('base_balance') ?></dt><dd><bdi><?= esc($base . ' YER') ?></bdi></dd>
            <?php endif ?>
        </dl>
        <?php if (!$opened): ?><p class="pos-stock-badge"><?= $t('unopened') ?></p><?php endif ?>
        <?php if (!$posted): ?><p class="alert alert-warning"><?= $t('not_posted') ?></p><?php endif ?>
    </section>
    <?php if ($posted && bccomp($balance, '0', 4) > 0): ?>
        <section class="pos-stock-module pw-panel" aria-labelledby="supplier-pay-title">
            <h2 id="supplier-pay-title"><?= $opened ? $t('pay') : $t('open') ?></h2>
            <?= form_open($path . ($opened ? '/pay' : '/open'), ['class' => 'pos-stock-form pw-fields supplier-payment-form', 'id' => 'supplier-payment-form', 'data-invoice-currency' => $currency, 'data-balance' => $balance]) ?>
            <?= form_hidden('request_key', bin2hex(random_bytes(24))) ?>
            <?php if (!$opened): ?>
                <p><?= $t('initial_optional') ?></p>
                <div class="supplier-field supplier-date"><label for="supplier-due"><?= $t('due') ?></label>
                    <input class="form-control" id="supplier-due" name="due_date" type="date" min="<?= esc($invoice['invoice_date'], 'attr') ?>" value="<?= esc($value('due_date'), 'attr') ?>"></div>
                <details id="supplier-first-payment" class="pw-disclosure supplier-first-payment" <?= $withPayment ? 'open' : '' ?>>
                    <summary><?= $t('first_payment') ?></summary>
                    <input type="hidden" name="first_payment_mode" id="supplier-first-payment-mode" value="">
            <?php endif ?>
            <div class="supplier-payment-fields" id="supplier-payment-fields">
                <div class="supplier-field">
                    <label for="supplier-invoice-amount"><?= $t('invoice_amount') ?> (<bdi><?= esc($currency) ?></bdi>)</label>
                    <div class="supplier-amount-row">
                        <input class="form-control" name="invoice_amount" id="supplier-invoice-amount" dir="ltr" inputmode="decimal" maxlength="20" value="<?= esc($value('invoice_amount'), 'attr') ?>" <?= $opened ? 'required' : '' ?>>
                        <button class="btn btn-default pw-btn pw-secondary" type="button" id="supplier-pay-full" hidden><?= $t('pay_full') ?></button>
                    </div>
                    <small><?= $t('pay_hint') ?></small>
                </div>
                <div class="supplier-payment-grid">
                    <div class="supplier-field"><label for="supplier-method"><?= $t('method') ?></label>
                        <select class="form-control" id="supplier-method" name="payment_method">
                            <option value="bank"><?= $t('bank') ?></option>
                            <?php if ($use_automatic_shift || $cash_drawers !== []): ?><option value="cash" <?= $value('payment_method') === 'cash' ? 'selected' : '' ?>><?= $t('cash') ?></option><?php endif ?>
                        </select>
                    </div>
                    <div class="supplier-field" id="supplier-currency-field"><label for="supplier-currency"><?= $t('payment_currency') ?></label>
                        <select class="form-control" id="supplier-currency" name="payment_currency">
                            <option value="YER">YER</option>
                            <?php if ($currency !== 'YER'): ?>
                                <option value="<?= esc($currency, 'attr') ?>" <?= $value('payment_currency') === $currency ? 'selected' : '' ?>><?= esc($currency) ?></option>
                            <?php endif ?>
                        </select>
                    </div>
                    <div class="supplier-field" id="supplier-paid-field"><label for="supplier-amount"><?= $t('payment_amount') ?> (<bdi id="supplier-paid-currency">YER</bdi>)</label>
                        <input class="form-control" name="payment_amount" id="supplier-amount" dir="ltr" inputmode="decimal" maxlength="20" value="<?= esc($value('payment_amount'), 'attr') ?>" <?= $opened ? 'required' : '' ?>>
                        <small><?= $t('paid_hint') ?></small>
                    </div>
                    <?php if ($currency !== 'YER'): ?>
                        <div class="supplier-field" id="supplier-foreign-field"><label for="supplier-yereq"><?= $t('actual_yer') ?> (YER)</label>
                            <input class="form-control" name="actual_yer_amount" id="supplier-yereq" dir="ltr" inputmode="decimal" maxlength="20" value="<?= esc($value('actual_yer_amount'), 'attr') ?>">
                            <small><?= $t('foreign_hint') ?></small>
                        </div>
                    <?php endif ?>
                    <div class="supplier-field supplier-date"><label for="supplier-payment-date"><?= $t('payment_date') ?></label>
                        <input class="form-control" name="payment_date" id="supplier-payment-date" type="date" value="<?= esc($value('payment_date', $today), 'attr') ?>" min="<?= esc($invoice['invoice_date'], 'attr') ?>" max="<?= esc($today, 'attr') ?>" <?= $opened ? 'required' : '' ?>>
                    </div>
                    <div class="supplier-field supplier-reference"><label for="supplier-ref"><?= $t('reference') ?></label>
                        <input class="form-control" name="reference" id="supplier-ref" maxlength="160" value="<?= esc($value('reference'), 'attr') ?>" <?= $opened ? 'required' : '' ?>>
                        <small><?= $t('reference_hint') ?></small>
                    </div>
                </div>
                <?php if ($use_automatic_shift): ?><p id="supplier-cash-details"><?= esc(lang('CashDrawers.automatic_withdraw')) ?></p>
                <?php elseif ($cash_drawers !== []): ?><div id="supplier-cash-details" class="supplier-field"><?php $drawerChoices($cash_drawers, 'supplier-drawer', $t, $value('cash_up_id')); ?></div><?php endif ?>
            </div>
            <?php if (!$opened): ?></details><?php endif ?>
            <button class="btn btn-primary pw-btn" id="supplier-payment-submit" type="submit"
                data-unpaid-label="<?= $t('open_unpaid') ?>" data-paid-label="<?= $t('open_with_payment') ?>"><?= $opened ? $t('pay') : $t('open') ?></button>
            <?= form_close() ?>
        </section>
    <?php endif ?>
    </div>
    <section class="pos-stock-module pw-panel" aria-labelledby="supplier-history">
        <h2 id="supplier-history"><?= $t('history') ?></h2>
        <?php if ($payments === []): ?><p><?= $t('none') ?></p><?php else: ?>
        <div class="table-responsive pos-data-viewport">
        <table id="supplier-payment-history" class="table table-striped table-hover table-bordered pos-data-table"
               data-pos-grid="local" aria-labelledby="supplier-history">
            <thead><tr>
                <th scope="col"><?= esc(lang('Common.id')) ?></th><th scope="col"><?= $t('payment_date') ?></th>
                <th scope="col"><?= $t('invoice_amount') ?></th><th scope="col"><?= $t('payment_amount') ?></th>
                <th scope="col"><?= $t('reference') ?></th><th scope="col" data-pos-essential data-pos-nosort><?= esc(lang('ReceivingUi.table_actions')) ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($payments as $row): $payId = (int) $row['payment_id']; ?>
            <tr>
                <td data-sort-value="<?= $payId ?>"><?= $row['reversal_of_id'] === null ? $t('payment') : $t('reversal') ?> <bdi>#<?= $payId ?></bdi>
                    <?php if (isset($reversed[$payId])): ?><small class="pos-table-unit"><?= $t('already_reversed') ?></small><?php endif ?></td>
                <td><time class="pos-table-date"><?= esc($row['payment_date']) ?></time></td>
                <td data-sort-value="<?= esc($row['invoice_amount'], 'attr') ?>"><bdi class="pos-table-money"><?= esc($row['invoice_amount'] . ' ' . $invoice['currency_code']) ?></bdi></td>
                <td><bdi class="pos-table-money"><?= esc($row['payment_amount'] . ' ' . $row['payment_currency']) ?></bdi></td>
                <td><?= esc($row['reference']) ?></td>
                <td class="pos-table-row-actions">
                <?= anchor("{$path}/voucher/{$payId}", $t('voucher'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?>
                <?php if ($posted && $row['reversal_of_id'] === null && !isset($reversed[$payId]) && ($row['payment_method'] !== 'cash' || $use_automatic_shift || $cash_drawers !== [])): ?>
                    <details class="pw-disclosure pw-danger">
                        <summary><?= $t('reverse') ?></summary>
                        <?= form_open("{$path}/reverse/{$payId}", ['class' => 'pos-stock-form pw-fields', 'id' => "supplier-reversal-{$payId}"]) ?>
                        <?= form_hidden('request_key', bin2hex(random_bytes(24))) ?>
                        <p><label for="reverse-date-<?= $payId ?>"><?= $t('reversal_date') ?></label>
                            <input class="form-control" type="date" id="reverse-date-<?= $payId ?>" name="payment_date" value="<?= esc($today, 'attr') ?>" min="<?= esc($row['payment_date'], 'attr') ?>" max="<?= esc($today, 'attr') ?>" required></p>
                        <?php if ($row['payment_method'] === 'cash' && !$use_automatic_shift): ?><p><?php $drawerChoices($cash_drawers, "reverse-drawer-{$payId}", $t); ?></p><?php endif ?>
                        <p><label for="reverse-reason-<?= $payId ?>"><?= $t('reason') ?></label>
                            <input class="form-control" id="reverse-reason-<?= $payId ?>" name="reason" minlength="3" maxlength="250" required></p>
                        <button class="btn btn-warning" type="submit"><?= $t('reverse') ?></button>
                        <?= form_close() ?>
                    </details>
                <?php endif ?>
                </td>
            </tr>
            <?php endforeach ?>
            </tbody>
        </table>
        </div>
        <?php endif ?>
    </section>
</section>
<script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-supplier-payment.js'), 'attr') ?>" defer></script>
<?= view('partial/footer') ?>
