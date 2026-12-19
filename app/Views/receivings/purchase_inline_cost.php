<div data-purchase-foreign hidden>
    <label for="recv-foreign-<?= $invoiceLine ?>" data-purchase-label><?= esc(lang('PurchaseFx.invoice_unit')) ?></label>
    <input id="recv-foreign-<?= $invoiceLine ?>" class="form-control input-sm" data-purchase-input
           name="purchase_unit_price[<?= $invoiceLine ?>]" form="finish_receiving_form" inputmode="decimal" dir="ltr"
           autocomplete="off" disabled value="<?= esc($draftValue('purchase_unit_price', '', $invoiceLine), 'attr') ?>"
           data-purchase-defaults="<?= esc(json_encode($past, JSON_THROW_ON_ERROR), 'attr') ?>">
</div>
<input name="purchase_reference_cost[<?= $invoiceLine ?>]" type="hidden" form="finish_receiving_form" disabled
       value="<?= esc($draftValue('purchase_reference_cost', '', $invoiceLine), 'attr') ?>">
