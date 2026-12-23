<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<?php
$label = static fn(string $key): string => esc(lang('CollectionCorrections.'.$key));
$action = 'collections/correction/'.(int)$receipt['receipt_id'];
$originalName = trim($receipt['first_name'].' '.$receipt['last_name']);
?>
<style>
    .collection-correction .pos-credit-entry { max-inline-size: 46rem; display: grid; gap: 8px; }
    .collection-correction .pos-credit-entry[style*="display:none"] { display:none; }
    .collection-correction .form-control, .collection-correction button, .collection-correction .btn { min-block-size: 44px; }
    .collection-correction :is(dd,dt,td,th) { overflow-wrap:anywhere; }
    .collection-correction #correction-confirm-form label { display:flex; gap:8px; align-items:center; min-block-size:44px; }
    .collection-correction #correction-replacement:not([hidden]), .collection-correction #correction-bank:not([hidden]) { display:grid; gap:6px; }
</style>
<main class="pos-credit customer-credit-workspace collection-correction">
    <header class="pos-credit-hero customer-balance-hero">
        <div><h1><?= $label('title') ?> #<?= (int)$receipt['receipt_id'] ?></h1>
            <p class="pos-credit-kicker"><?= esc($originalName) ?> · <bdi><?= esc($receipt['received_at']) ?></bdi></p></div>
        <dl class="pos-credit-kpis"><div><dt><?= $label('old_amount') ?></dt><dd><bdi><?= esc($receipt['amount']) ?></bdi></dd></div></dl>
    </header>
    <div class="pos-credit-actions"><a class="btn btn-default" href="<?= esc(site_url('collections/receipt/'.$receipt['receipt_id']),'attr') ?>"><?= $label('original') ?></a></div>
    <?php if ($error !== ''): ?><p class="alert alert-warning" role="alert" tabindex="-1" id="correction-error"><?= $label($error) ?></p><?php endif ?>
    <?php if ($plan !== null): ?>
        <section class="pw-panel pos-credit-entry">
            <h2><?= $label('preview') ?></h2>
            <dl class="pos-credit-detail">
                <dt><?= $label('old_amount') ?></dt><dd><bdi><?= esc($plan['old_amount']) ?></bdi></dd>
                <dt><?= $label('new_amount') ?></dt><dd><bdi><?= esc($plan['new_amount']) ?></bdi></dd>
                <dt><?= esc($originalName) ?> · <?= $label('before') ?></dt><dd><bdi><?= esc($plan['origin_before']) ?></bdi></dd>
                <dt><?= esc($originalName) ?> · <?= $label('after') ?></dt><dd><bdi><?= esc($plan['origin_after']) ?></bdi></dd>
                <?php if ($plan['origin'] !== $plan['target']): ?>
                    <dt><?= esc($targetName) ?> · <?= $label('target_before') ?></dt><dd><bdi><?= esc($plan['target_before']) ?></bdi></dd>
                    <dt><?= esc($targetName) ?> · <?= $label('target_after') ?></dt><dd><bdi><?= esc($plan['target_after']) ?></bdi></dd>
                <?php endif ?>
                <dt><?= $label('scope') ?></dt><dd><?= $label($plan['scope']==='refund'?'payout':$plan['scope']) ?>
                    <?php if ($plan['shift_name']!==''): ?><strong><?= esc($plan['shift_name']) ?> #<?= (int)$plan['shift_id'] ?></strong><?php endif ?></dd>
                <dt><?= $label('reversal') ?> · <?= esc(lang('Collections.channel')) ?></dt><dd><?= esc(lang($plan['reverse_channel']==='bank'?'SalesCheckout.bank_transfer':'Sales.cash')) ?></dd>
                <?php if ($plan['positive']!==[]): ?><dt><?= $label('replacement') ?> · <?= esc(lang('Collections.channel')) ?></dt><dd><?= esc(lang($draft['channel']==='bank'?'SalesCheckout.bank_transfer':'Sales.cash')) ?></dd><?php endif ?>
                <?php if ($draft['channel']==='bank'): ?><dt><?= esc(lang('Collections.reference')) ?></dt><dd><bdi><?= esc($draft['reference']) ?></bdi></dd><?php endif ?>
                <dt><?= $label('reason') ?></dt><dd><?= esc($draft['reason']) ?></dd>
            </dl>
            <?php foreach (['negative'=>'undo','positive'=>'replacement'] as $side=>$title): ?>
                <?php if ($plan[$side] !== []): ?>
                    <h3><?= $label($title) ?></h3>
                    <table class="table table-striped" style="table-layout:fixed;overflow-wrap:anywhere">
                        <thead><tr><th><?= esc(lang('ReceivableStatement.reference')) ?></th><th><?= esc(lang('Collections.amount')) ?></th></tr></thead>
                        <tbody><?php foreach ($plan[$side] as $part): ?>
                            <tr><td><bdi><?= esc($part['source']['invoice_number'] ?: 'POS '.$part['source']['sale_id']) ?></bdi></td><td><bdi><?= esc($part['amount']) ?></bdi></td></tr>
                        <?php endforeach ?></tbody>
                    </table>
                <?php endif ?>
            <?php endforeach ?>
            <?= form_open($action,['id'=>'correction-confirm-form']) ?>
                <?php foreach ($draft as $name=>$value): ?><input type="hidden" name="<?= esc($name,'attr') ?>" value="<?= esc($value,'attr') ?>"><?php endforeach ?>
                <input type="hidden" name="preview" value="<?= esc($plan['preview'],'attr') ?>">
                <input type="hidden" name="confirm" value="1">
                <label><input type="checkbox" name="acknowledged" value="1" required> <?= $label($draft['mode']==='refund'?'payout':'no_cash') ?></label>
                <div class="pos-credit-actions"><button class="btn btn-primary" type="submit"><?= $label('confirm') ?></button>
                    <button class="btn btn-default" type="button" id="correction-edit"><?= $label('edit') ?></button></div>
            <?= form_close() ?>
        </section>
    <?php endif ?>
    <?= form_open($action,['class'=>'pos-credit-entry pw-panel','id'=>'collection-correction-form','style'=>$plan!==null?'display:none':'']) ?>
        <input type="hidden" name="key" value="<?= esc($draft['key'],'attr') ?>">
        <label for="correction-mode"><?= $label('mode') ?></label>
        <select class="form-control" name="mode" id="correction-mode">
            <option value="correct" <?= $draft['mode']==='correct'?'selected':'' ?>><?= $label('correct') ?></option>
            <option value="refund" <?= $draft['mode']==='refund'?'selected':'' ?>><?= $label('refund') ?></option>
        </select>
        <p id="correction-mode-note" class="well"></p>
        <div id="correction-replacement">
            <label for="correction-customer"><?= $label('customer') ?></label>
            <input autocomplete="off" class="form-control" id="correction-customer" value="<?= esc($targetName,'attr') ?>">
            <input type="hidden" name="target" id="correction-target" value="<?= esc($draft['target'],'attr') ?>">
            <label for="correction-amount"><?= $label('amount') ?></label>
            <input class="form-control" type="number" min="0" step="0.01" inputmode="decimal" id="correction-amount" name="amount" value="<?= esc($draft['amount'],'attr') ?>" required>
        </div>
        <label for="correction-channel"><?= esc(lang('Collections.channel')) ?></label>
        <select class="form-control" id="correction-channel" name="channel">
            <option value="cash" <?= $draft['channel']==='cash'?'selected':'' ?>><?= esc(lang('Sales.cash')) ?></option>
            <?php if ($bankEnabled || $draft['channel']==='bank'): ?><option value="bank" <?= $draft['channel']==='bank'?'selected':'' ?>><?= esc(lang('SalesCheckout.bank_transfer')) ?></option><?php endif ?>
        </select>
        <div id="correction-bank"><label for="correction-reference"><?= esc(lang('Collections.reference')) ?></label>
            <input class="form-control" id="correction-reference" name="reference" maxlength="40" value="<?= esc($draft['reference'],'attr') ?>"></div>
        <label for="correction-reason"><?= $label('reason') ?></label>
        <textarea class="form-control" id="correction-reason" name="reason" rows="3" maxlength="240" required><?= esc($draft['reason']) ?></textarea>
        <button class="btn btn-primary" type="submit"><?= $label('preview') ?></button>
    <?= form_close() ?>
</main>
<script>
(() => {
    const form=document.getElementById('collection-correction-form');
    const mode=document.getElementById('correction-mode'), channel=document.getElementById('correction-channel');
    const ref=document.getElementById('correction-reference'), amount=document.getElementById('correction-amount');
    const target=document.getElementById('correction-target'), customer=document.getElementById('correction-customer');
    const original=<?= (int)$receipt['customer_id'] ?>, originalAmount=<?= json_encode($receipt['amount'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    let previous=amount.value, previousMode=mode.value;
    const sync=()=>{
        const refund=mode.value==='refund';
        document.getElementById('correction-replacement').hidden=refund;
        if(refund && previousMode!=='refund')ref.value='';
        previousMode=mode.value;
        if(refund){amount.value='0'; target.value=original;customer.value=<?= json_encode($originalName,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;}
        else if(amount.value==='0' && previous!=='0') amount.value=previous||originalAmount;
        document.getElementById('correction-bank').hidden=channel.value!=='bank';
        ref.required=channel.value==='bank'; if(!ref.required)ref.value='';
        document.getElementById('correction-mode-note').textContent=refund?<?= json_encode(lang('CollectionCorrections.payout'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>:<?= json_encode(lang('CollectionCorrections.no_cash'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    };
    amount.addEventListener('input',()=>previous=amount.value);
    mode.addEventListener('change',sync);channel.addEventListener('change',sync);sync();
    customer.addEventListener('input',()=>target.value='');
    $(customer).autocomplete({source:<?= json_encode(site_url('customers/suggest'),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,minLength:2,focus:()=>false,
        select:(_e,ui)=>{customer.value=ui.item.label;target.value=ui.item.value;return false;}});
    form.addEventListener('submit',()=>{if(!target.value && amount.value==='0')target.value=original;});
    document.getElementById('correction-edit')?.addEventListener('click',()=>{form.style.display='';form.scrollIntoView();});
    document.getElementById('correction-error')?.focus();
})();
</script>
<?= view('partial/footer') ?>
