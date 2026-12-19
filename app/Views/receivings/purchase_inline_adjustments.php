<details data-purchase-adjustments hidden id="purchase-adjustments-<?= $invoiceLine ?>">
    <summary><?= esc(lang('PurchaseFx.inline_adjustments')) ?></summary>
    <label for="recv-off-<?= $invoiceLine ?>"><?= esc(lang('Sales.discount')) ?></label>
    <input id="recv-off-<?= $invoiceLine ?>" class="form-control input-sm" name="purchase_discount[<?= $invoiceLine ?>]"
           form="finish_receiving_form" inputmode="decimal" dir="ltr" disabled
           value="<?= esc($draftValue('purchase_discount', '0', $invoiceLine), 'attr') ?>">
    <select class="form-control input-sm" name="purchase_discount_type[<?= $invoiceLine ?>]" form="finish_receiving_form"
            aria-label="<?= esc(lang('Sales.discount'), 'attr') ?>" disabled>
        <option value="fixed"><?= esc(lang('PurchaseFx.invoice_fixed')) ?></option>
        <option value="rate"<?= $draftValue('purchase_discount_type', 'fixed', $invoiceLine) === 'rate' ? ' selected' : '' ?>>%</option>
    </select>
    <label for="recv-charges-<?= $invoiceLine ?>"><?= esc(lang('PurchaseFx.invoice_charges')) ?></label>
    <input id="recv-charges-<?= $invoiceLine ?>" class="form-control input-sm" name="purchase_charges[<?= $invoiceLine ?>]"
           form="finish_receiving_form" inputmode="decimal" dir="ltr" disabled
           value="<?= esc($draftValue('purchase_charges', '0', $invoiceLine), 'attr') ?>">
</details>
