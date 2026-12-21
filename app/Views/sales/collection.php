<?= view('partial/header') ?>
<section class="pos-credit">
<header class="pos-credit-hero"><div><h2><?= lang('Collections.title') ?></h2>
<p class="pos-credit-kicker"><?= esc(lang($opening ? 'OpeningBalances.record' : 'Collections.sale')) ?>: <?= esc($opening ? $debt['source_ref'] : $debt['sale_id']) ?> |
   <?= esc(lang('ReceivableAging.name')) ?>: <bdi><?= esc($customerName) ?></bdi> (#<?= (int) $debt['customer_id'] ?>)</p>
</div><dl class="pos-credit-kpis"><div><dt><?= lang('Collections.balance') ?></dt><dd><bdi><?= esc($debt['balance']) ?></bdi></dd></div></dl></header>
<?php if (bccomp($debt['balance'], '0', 2) > 0): ?>
    <?= form_open($opening ? 'collections/opening/' . $debt['opening_id'] : 'collections/collect/' . $debt['sale_id'], ['class' => 'pos-credit-entry', 'id' => 'customer-collection-form']) ?>
        <input type="hidden" name="request_key" value="<?= esc($requestKey, 'attr') ?>">
        <?php if ($bankEnabled): ?>
            <label for="collection-channel"><?= esc(lang('Collections.channel')) ?></label>
            <select class="form-control" id="collection-channel" name="channel">
                <option value="cash"><?= esc(lang('Sales.cash')) ?></option>
                <option value="bank"><?= esc(lang('SalesCheckout.bank_transfer')) ?></option>
            </select>
            <div id="collection-bank-fields">
                <label for="collection-reference"><?= esc(lang('Collections.reference')) ?></label>
                <input class="form-control" id="collection-reference" name="reference_code" type="text" maxlength="40">
                <label><input name="confirmed_received" type="checkbox" value="1"> <?= esc(lang('Collections.confirm_received')) ?></label>
            </div>
        <?php endif ?>
        <label for="collection-amount"><?= esc(lang('Collections.amount')) ?></label>
        <input class="form-control" inputmode="decimal" id="collection-amount" name="amount" type="number" min="0.01" step="0.01"
               max="<?= esc($debt['balance'], 'attr') ?>" required aria-describedby="collection-projected">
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
        amount.addEventListener('input', refresh);
        refresh();
    })();
    </script>
<?php endif ?>
</section>
<?= view('partial/footer') ?>
