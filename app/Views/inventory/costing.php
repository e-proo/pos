<?php
$rtl = in_array(explode('-', current_language_code())[0], ['ar', 'ckb', 'fa', 'he', 'ur'], true);
$label = static fn (string $key): string => esc(lang('InventoryCosting.' . $key));
$url = site_url('inventorycosting');
$pageUrl = static fn (int $p): string => esc($url . '?' . http_build_query(['location' => $location, 'from' => $from, 'through' => $through, 'page' => $p]), 'attr');
?>

<?= view('partial/header') ?>
<main class="container pos-stock-page" id="inventory-costing" dir="<?= $rtl ? 'rtl' : 'ltr' ?>">
    <h1><?= $label('title') ?></h1>
    <p><?= $label('explanation') ?></p>
    <a href="<?= esc(site_url('items/negativeStock'), 'attr') ?>"><?= esc(lang('NegativeStock.title')) ?></a>
    <form method="get" action="<?= esc($url, 'attr') ?>" class="form-inline pos-stock-filter">
        <label for="cost-location"><?= esc(lang('Items.stock_location')) ?></label>
        <select name="location" id="cost-location" class="form-control">
            <?php foreach ($locations as $id => $name): ?>
                <option value="<?= (int) $id ?>"<?= (int) $id === $location ? ' selected' : '' ?>><?= esc($name) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="cost-from"><?= $label('from') ?></label>
        <input type="date" id="cost-from" name="from" value="<?= esc($from, 'attr') ?>" required>
        <label for="cost-through"><?= $label('through') ?></label>
        <input type="date" id="cost-through" name="through" value="<?= esc($through, 'attr') ?>" required>
        <button type="submit" class="btn btn-default"><?= esc(lang('Common.submit')) ?></button>
    </form>

    <h2><?= $label('deficits') ?></h2>
    <div class="table-responsive">
        <table data-pos-grid="local" role="table" class="table table-striped pos-stock-card-table">
            <thead role="rowgroup"><tr role="row"><th role="columnheader"><?= $label('deficit_id') ?></th><th role="columnheader"><?= $label('sale_line') ?></th><th role="columnheader"><?= esc(lang('Items.name')) ?></th><th role="columnheader"><?= $label('detected_at') ?></th><th role="columnheader"><?= $label('pending_quantity') ?></th><th role="columnheader"><?= $label('saved_cost') ?></th><th role="columnheader"><?= $label('status') ?></th></tr></thead>
            <tbody role="rowgroup">
            <?php foreach (array_slice($data['deficits'], 0, 50) as $d): ?>
                <tr role="row">
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('deficit_id') ?></span><div class="pos-stock-cell-value"><?= (int) $d['deficit_id'] ?></div></td>
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('sale_line') ?></span><div class="pos-stock-cell-value"><bdi>POS <?= (int) $d['sale_id'] ?> / <?= (int) $d['line'] ?></bdi></div></td>
                    <td role="cell" class="pos-stock-card-title"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.name')) ?></span><div class="pos-stock-cell-value"><?= esc($d['item_name']) ?></div></td>
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('detected_at') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($d['recorded_at']) ?></bdi></div></td>
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('pending_quantity') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($d['open_quantity']) ?></bdi></div></td>
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('saved_cost') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($d['saved_unit_cost'] ?? '—') ?></bdi></div></td>
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('status') ?></span><div class="pos-stock-cell-value"><?= $label($d['linked_return'] ? 'return_review' : ($d['saved_unit_cost'] === null ? 'unknown' : (bccomp($d['open_quantity'], '0', 3) === 0 ? 'settled' : 'provisional'))) ?></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <h2><?= $label('sources') ?></h2>
    <div class="table-responsive">
        <table data-pos-grid="local" role="table" class="table table-striped pos-stock-card-table">
            <thead role="rowgroup"><tr role="row"><th role="columnheader"><?= $label('invoice_line_id') ?></th><th role="columnheader"><?= $label('supplier_invoice') ?></th><th role="columnheader"><?= esc(lang('Items.name')) ?></th><th role="columnheader"><?= $label('pending_quantity') ?></th><th role="columnheader"><?= $label('net_cost') ?></th></tr></thead>
            <tbody role="rowgroup">
            <?php foreach (array_slice($data['sources'], 0, 50) as $s): ?>
                <tr role="row"><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('invoice_line_id') ?></span><div class="pos-stock-cell-value"><?= (int) $s['invoice_line_id'] ?></div></td><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('supplier_invoice') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($s['invoice_reference']) ?> / <?= (int) $s['supplier_id'] ?></bdi></div></td><td role="cell" class="pos-stock-card-title"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= esc(lang('Items.name')) ?></span><div class="pos-stock-cell-value"><?= esc($s['item_name']) ?></div></td><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('pending_quantity') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($s['open_quantity']) ?></bdi></div></td><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('net_cost') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($s['net_unit_price']) ?></bdi></div></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <h2><?= $label('adjust') ?></h2>
    <?= form_open('inventorycosting/settle', ['id' => 'cost-settlement-form', 'class' => 'pos-stock-form']) ?>
        <?= form_hidden('location', (string) $location) ?>
        <?= form_hidden('request_key', bin2hex(random_bytes(16))) ?>
        <label for="deficit-id"><?= $label('deficit_id') ?></label>
        <input id="deficit-id" name="deficit_id" inputmode="numeric" pattern="[1-9][0-9]{0,17}" required>
        <label for="invoice-line-id"><?= $label('invoice_line_id') ?></label>
        <input id="invoice-line-id" name="invoice_line_id" inputmode="numeric" pattern="[1-9][0-9]{0,17}" required>
        <label for="base-quantity"><?= $label('quantity') ?></label>
        <input id="base-quantity" name="quantity" type="number" min="0.001" step="0.001" required>
        <label for="settlement-reason"><?= $label('reason') ?></label>
        <input id="settlement-reason" name="reason" maxlength="250" required>
        <button type="submit" class="btn btn-primary"><?= $label('adjust') ?></button>
    <?= form_close() ?>

    <h2><?= $label('adjustments') ?></h2>
    <p><?= $label('period_cost_delta') ?>: <strong id="inventory-cost-delta"><bdi><?= esc($data['total']) ?></bdi></strong></p>
    <div class="table-responsive">
        <table data-pos-grid="local" role="table" class="table table-striped pos-stock-card-table">
            <thead role="rowgroup"><tr role="row"><th role="columnheader"><?= $label('entry_id') ?></th><th role="columnheader"><?= $label('sale_line') ?></th><th role="columnheader"><?= $label('invoice_line_id') ?></th><th role="columnheader"><?= $label('quantity') ?></th><th role="columnheader"><?= $label('delta') ?></th><th role="columnheader"><?= $label('posting_date') ?></th><th role="columnheader"><?= $label('recorded_at') ?></th><th role="columnheader"><?= $label('actor') ?></th><th role="columnheader"><?= $label('reason') ?></th><th role="columnheader"><?= $label('reversal_of') ?></th></tr></thead>
            <tbody role="rowgroup">
            <?php foreach (array_slice($data['entries'], 0, 50) as $e): ?>
                <tr role="row" id="cost-entry-<?= (int) $e['entry_id'] ?>">
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('entry_id') ?></span><div class="pos-stock-cell-value"><?= (int) $e['entry_id'] ?></div></td><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('sale_line') ?></span><div class="pos-stock-cell-value"><bdi>POS <?= (int) $e['sale_id'] ?> / <?= (int) $e['line'] ?></bdi></div></td>
                    <td role="cell" class="pos-stock-card-title"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('invoice_line_id') ?></span><div class="pos-stock-cell-value"><?= (int) $e['invoice_line_id'] ?></div></td><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('quantity') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($e['base_quantity']) ?></bdi></div></td>
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('delta') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($e['cost_delta']) ?></bdi></div></td><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('posting_date') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($e['posting_date']) ?></bdi></div></td>
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('recorded_at') ?></span><div class="pos-stock-cell-value"><bdi><?= esc($e['recorded_at']) ?></bdi></div></td><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('actor') ?></span><div class="pos-stock-cell-value"><?= (int) $e['employee_id'] ?></div></td>
                    <td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('reason') ?></span><div class="pos-stock-cell-value"><?= esc($e['reason']) ?></div></td><td role="cell"><span class="pos-stock-cell-label" hidden aria-hidden="true"><?= $label('reversal_of') ?></span><div class="pos-stock-cell-value"><?= esc($e['reversal_of'] ?? '—') ?></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <h2><?= $label('reverse') ?></h2>
    <?= form_open('inventorycosting/reverse', ['id' => 'cost-reversal-form', 'class' => 'pos-stock-form']) ?>
        <?= form_hidden('location', (string) $location) ?>
        <?= form_hidden('request_key', bin2hex(random_bytes(16))) ?>
        <label for="cost-entry-id"><?= $label('entry_id') ?></label>
        <input id="cost-entry-id" name="entry_id" inputmode="numeric" pattern="[1-9][0-9]{0,17}" required>
        <label for="reversal-reason"><?= $label('reason') ?></label>
        <input id="reversal-reason" name="reason" maxlength="250" required>
        <button type="submit" class="btn btn-default"><?= $label('reverse') ?></button>
    <?= form_close() ?>
    <nav>
        <?php if ($page > 1): ?>
            <a rel="prev" href="<?= $pageUrl($page - 1) ?>"><?= esc(lang('NegativeStock.previous')) ?></a>
        <?php endif; ?>
        <?php if (count($data['deficits']) > 50 || count($data['entries']) > 50 || count($data['sources']) > 50): ?>
            <a rel="next" href="<?= $pageUrl($page + 1) ?>"><?= esc(lang('NegativeStock.next')) ?></a>
        <?php endif; ?>
    </nav>
</main>
<?= view('partial/footer') ?>
