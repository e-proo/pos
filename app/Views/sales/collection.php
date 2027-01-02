<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<?php
$account = !empty($debt['account']);
$action = $account ? 'collections/account/' . $debt['customer_id']
    : ($opening ? 'collections/opening/' . $debt['opening_id'] : 'collections/collect/' . $debt['sale_id']);
$draft = $draft ?? [];
$error = $error ?? '';
$retry = $error === 'Collections.retry_same';
$bankSelected = ($draft['channel'] ?? '') === 'bank';
$showBank = $bankEnabled || ($retry && $bankSelected);
?>
<section class="pos-credit customer-credit-workspace" aria-label="<?= esc(lang('Collections.title'), 'attr') ?>">
<?php if ($canOpenCustomer ?? true): ?><?= view('customers/flow_back', ['customerId' => (int) $debt['customer_id'], 'customerName' => $customerName, 'operationLabel' => lang('CustomerExperience.collect_now')]) ?><?php endif ?>
<header class="pos-credit-hero customer-balance-hero"><div><h2><?= esc(lang($account ? 'CustomerExperience.collect_now' : 'Collections.title')) ?></h2>
<p class="pos-credit-kicker"><?php if (!$account): ?><?= esc(lang($opening ? 'OpeningBalances.record' : 'Collections.sale')) ?>: <?= esc($opening ? $debt['source_ref'] : $debt['sale_id']) ?> |
   <?php endif ?><?= esc(lang('ReceivableAging.name')) ?>: <bdi><?= esc($customerName) ?></bdi> (#<?= (int) $debt['customer_id'] ?>)</p>
</div><dl class="pos-credit-kpis"><div><dt><?= esc(lang($account ? 'CustomerExperience.outstanding' : 'Collections.balance')) ?></dt><dd><bdi><?= esc($debt['balance']) ?></bdi></dd></div></dl></header>
<?php if ($account): ?>
    <p class="well"><?= esc(lang('AccountPayment.fifo')) ?></p>
<?php endif ?>
<?php if ($error !== ''): ?>
    <p class="alert alert-warning" role="alert" tabindex="-1" id="collection-error"><?= esc(lang($error)) ?></p>
<?php endif ?>
<?php if ($error === 'Collections.conflict'): ?>
    <a class="btn btn-default" href="<?= esc(site_url($action), 'attr') ?>"><?= esc(lang('CustomerExperience.restart')) ?></a>
<?php elseif ($retry || bccomp($debt['balance'], '0', 2) > 0): ?>
    <?= form_open($action, ['class' => 'pos-credit-entry', 'id' => 'customer-collection-form']) ?>
        <input type="hidden" name="collection_form" value="1">
        <input type="hidden" name="request_key" value="<?= esc($requestKey, 'attr') ?>">
        <?php if ($showBank): ?>
            <label for="collection-channel"><?= esc(lang('Collections.channel')) ?></label>
            <select class="form-control" id="collection-channel" name="channel">
                <option value="cash"><?= esc(lang('Sales.cash')) ?></option>
                <option value="bank" <?= $bankSelected ? 'selected' : '' ?>><?= esc(lang('SalesCheckout.bank_transfer')) ?></option>
            </select>
            <div id="collection-bank-fields">
                <label for="collection-reference"><?= esc(lang('Collections.reference')) ?></label>
                <input class="form-control" id="collection-reference" name="reference_code" type="text" maxlength="40" value="<?= esc($draft['reference'] ?? '', 'attr') ?>">
                <label><input name="confirmed_received" type="checkbox" value="1" <?= !empty($draft['confirmed']) ? 'checked' : '' ?>> <?= esc(lang('Collections.confirm_received')) ?></label>
            </div>
        <?php endif ?>
        <div class="credit-quick">
            <label for="collection-amount"><?= esc(lang('Collections.amount')) ?></label>
            <?php if (!$retry && env('POS_MODERN_UI', 'on') !== 'off'): ?>
                <button class="btn btn-default" id="collection-full" type="button"><?= esc(lang('CustomerExperience.full_amount')) ?></button>
            <?php endif ?>
        </div>
        <input class="form-control" inputmode="decimal" id="collection-amount" name="amount" type="number" min="0.01" step="0.01"
               value="<?= esc($draft['amount'] ?? '', 'attr') ?>"
               <?= $retry ? '' : 'max="' . esc($debt['balance'], 'attr') . '"' ?> required aria-describedby="collection-projected">
        <div id="collection-projected" aria-live="polite">
            <?= esc(lang('CustomerCollectionWorkspace.after')) ?>:
            <bdi id="collection-projected-amount">—</bdi>
        </div>
        <button class="btn btn-primary" type="submit"><?= lang('Collections.record') ?></button>
    <?= form_close() ?>
    <script>
    (() => {
        const amount = document.getElementById('collection-amount');
        const output = document.getElementById('collection-projected-amount');
        const cents = value => {
            const parts = /^(\d{1,13})(?:\.(\d{1,2}))?$/.exec(value);
            return parts ? BigInt(parts[1]) * 100n + BigInt((parts[2] || '').padEnd(2, '0')) : null;
        };
        const before = cents(amount.max);
        const refresh = () => {
            const paid = cents(amount.value);
            const after = before === null || paid === null || paid === 0n || paid > before ? null : before - paid;
            output.textContent = after === null ? '—' : `${after / 100n}.${String(after % 100n).padStart(2, '0')}`;
        };
        const channel = document.getElementById('collection-channel');
        document.getElementById('collection-error')?.focus();
        if (channel) {
            const fields = document.getElementById('collection-bank-fields');
            const syncChannel = () => {
                fields.hidden = channel.value !== 'bank';
                for (const field of fields.querySelectorAll('input')) {
                    field.disabled = fields.hidden;
                    field.required = !fields.hidden;
                }
            };
            channel.addEventListener('change', syncChannel);
            syncChannel();
        }
        document.getElementById('collection-full')?.addEventListener('click', () => {
            amount.value = amount.max;
            refresh();
            amount.focus();
        });
        amount.addEventListener('input', refresh);
        refresh();
    })();
    </script>
<?php else: ?>
    <p class="well" role="status"><?= esc(lang('CustomerExperience.no_open_debt')) ?></p>
<?php endif ?>
</section>
<?= view('partial/footer') ?>
