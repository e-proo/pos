<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<main id="inventory-controls" class="pos-stock-page recv-workspace pos-workspace pos-section-page" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" aria-labelledby="recv-stock-title">
<?= view('receivings/workspace_heading', ['headingId' => 'recv-stock-title', 'sectionKey' => 'controls', 'heading' => esc(lang('InventoryControl.title')), 'backPath' => 'receivings']) ?>
<div class="recv-columns">
<section class="pos-stock-module pw-panel">
<h2><?= esc(lang('ReceivingUi.period')) ?></h2>
<p><?= esc(lang('InventoryControl.window_note')) ?></p>
<p><?= esc(lang('InventoryControl.open_from')) ?>: <?= esc($window['open_from'] ?? '—') ?>
   · <?= esc(lang('InventoryControl.closed_through')) ?>: <?= esc($window['closed_through'] ?? '—') ?></p>
<?= form_open('receivings/stockWindow', ['class' => 'pos-stock-form pw-fields']) ?>
<label><?= esc(lang('InventoryControl.kind')) ?>
    <select name="kind"><option value="open"><?= esc(lang('InventoryControl.open_from')) ?></option>
        <option value="close"><?= esc(lang('InventoryControl.closed_through')) ?></option></select>
</label>
<label><?= esc(lang('InventoryControl.effective')) ?> <input type="date" name="effective_date" required></label>
<label><?= esc(lang('InventoryControl.reason')) ?> <input name="reason" maxlength="250" required></label>
<button type="submit" class="btn btn-primary pw-btn"><?= esc(lang('ReceivingUi.save_window')) ?></button>
<p class="recv-status" role="status" aria-live="polite"></p>
<?= form_close() ?>

</section>
<section class="pos-stock-module pw-panel">
<h2><?= esc(lang('InventoryControl.as_of')) ?></h2>
<p><?= esc(lang('InventoryControl.balance_note')) ?></p>
<form id="inventory-as-of-form" class="pos-stock-form pw-fields" action="<?= esc(site_url('receivings/stockAsOf'), 'attr') ?>" method="get">
<label><?= esc(lang('ReceivingUi.stock_id')) ?> <input name="item_id" type="number" min="1" required></label>
<label><?= esc(lang('Items.stock_location')) ?> <?= form_dropdown('location_id', $locations) ?></label>
<label><?= esc(lang('InventoryControl.effective')) ?> <input type="date" name="as_of" required></label>
<button type="submit" class="btn btn-primary pw-btn"><?= esc(lang('ReceivingUi.show_balance')) ?></button>
<p class="recv-status" role="status" aria-live="polite"></p>
</form>
</section>
</div>
<section id="inventory-as-of-result" class="pos-stock-module pw-panel" tabindex="-1" hidden>
    <p><?= esc(lang('InventoryControl.ledger_balance')) ?>: <strong id="inventory-ledger-balance"></strong></p>
    <p><?= esc(lang('Items.current_quantity')) ?>: <strong id="inventory-current-balance"></strong></p>
    <p id="inventory-not-reconciled" role="alert" hidden><?= esc(lang('InventoryControl.balance_note')) ?></p>
    <div class="table-responsive" tabindex="0" role="region" aria-label="<?= esc(lang('InventoryControl.as_of'), 'attr') ?>">
        <table data-pos-grid="style" class="table table-striped pos-card-grid">
            <thead><tr>
                <th scope="col"><?= esc(lang('InventoryControl.effective')) ?></th>
                <th scope="col"><?= esc(lang('InventoryControl.recorded')) ?></th>
                <th scope="col"><?= esc(lang('InventoryControl.reference')) ?></th>
                <th scope="col"><?= esc(lang('InventoryControl.delta')) ?></th>
            </tr></thead>
            <tbody id="inventory-as-of-movements"></tbody>
        </table>
    </div>
</section>
<details class="pos-stock-module pw-panel pw-disclosure pw-danger recv-caution">
<summary><?= esc(lang('InventoryControl.reverse')) ?></summary>
<p><?= esc(lang('InventoryControl.reverse_note')) ?></p>
<?= form_open('receivings/delete', ['class' => 'pos-stock-form pw-fields']) ?>
<label><?= esc(lang('InventoryControl.receipt_number')) ?> <input name="receiving_id" type="number" min="1" required></label>
<label><?= esc(lang('InventoryControl.reason')) ?> <input name="reason" maxlength="250" required></label>
<button type="submit" class="btn btn-danger"><?= esc(lang('ReceivingUi.reverse')) ?></button>
<p class="recv-status" role="status" aria-live="polite"></p>
<?= form_close() ?>

</details>
</main>
<script>
document.getElementById('inventory-controls').addEventListener('submit', async function (event) {
    event.preventDefault();
    const form = event.target;
    const submit = form.querySelector('button[type="submit"]');
    const status = form.querySelector('.recv-status');
    const payload = new URLSearchParams(new FormData(form));
    const asOf = form.id === 'inventory-as-of-form';
    const result = document.getElementById('inventory-as-of-result');
    if (submit.disabled) {
        return;
    }
    submit.disabled = true;
    status.textContent = '';
    if (asOf) {
        result.hidden = true;
    }
    try {
        const response = await fetch(asOf ? form.action + '?' + payload : form.action, {
            method: asOf ? 'GET' : 'POST',
            body: asOf ? undefined : payload,
            headers: { 'Accept': 'application/json' }
        });
        const data = await response.json();
        status.textContent = data.message;
        if (!response.ok || !data.success) {
            return;
        }
        if (!asOf) {
            if (data.reversal_id) {
                status.textContent += ' RECV ' + data.reversal_id;
            }
            return;
        }
        document.getElementById('inventory-ledger-balance').textContent = data.ledger_balance;
        document.getElementById('inventory-current-balance').textContent = data.current_stock;
        document.getElementById('inventory-not-reconciled').hidden = data.reconciled_current;
        const movements = document.getElementById('inventory-as-of-movements');
        movements.replaceChildren();
        const headings = result.querySelectorAll('thead th');
        data.recent_movements.forEach(function (movement) {
            const row = document.createElement('tr');
            ['effective_date', 'recorded_at', 'trans_comment', 'trans_inventory'].forEach(function (field, index) {
                const cell = document.createElement('td');
                cell.dataset.posLabel = headings[index].textContent.trim();
                cell.textContent = movement[field];
                row.appendChild(cell);
            });
            movements.appendChild(row);
        });
        result.hidden = false;
        result.focus();
    } catch (error) {
        status.textContent = <?= json_encode(lang('InventoryControl.blocked'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    } finally {
        submit.disabled = false;
    }
});
</script>
<?= view('partial/footer') ?>
