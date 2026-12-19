<?php
$t = static fn(string $name): string => esc(lang('FxRetail.' . $name));
$money = static fn(string $value): string => '<bdi>' . esc(\App\Libraries\FxRetailMath::visible($value)) . ' YER</bdi>';
$unit = static fn(array $row): string => esc($row['name']) . ' · <bdi>#' . (int)$row['item_id'] . ' ' . esc($row['sku'] ?? $row['item_number'] ?? '') . '</bdi> ' . esc($row['unit'] ?? $row['pack_name'] ?? '');
$label = static fn(string $key): string => esc(lang('ReceivingUi.' . $key));
$amount = static fn(string $value): array => ['sort' => $value, 'html' => $money($value)];
$itemLabel = esc(lang('Items.name'));
$actionsLabel = esc(lang('ReceivingUi.table_actions'));
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace" aria-labelledby="fx-retail-title">
<?= view('receivings/workspace_heading', ['headingId' => 'fx-retail-title', 'sectionKey' => 'pricing', 'heading' => $t('title'),
    'intro' => $t('scope'), 'backPath' => 'receivings']) ?>
<?php if ($saved): ?><p class="alert alert-success print_hide" role="status"><?= $t('saved') ?></p><?php endif ?>
<?php if ($error): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>
<?php if ($batch): ?>
<section class="pos-stock-module" id="fx-printed-batch">
<h2><?= $t('batch') ?> #<?= (int)$batch['batch_id'] ?></h2>
<p><bdi><?= esc($batch['recorded_at']) ?> UTC</bdi></p>
<?php if ($batch['reason']): ?><p><?= $t('reason') ?>: <?= esc($batch['reason']) ?></p><?php endif ?>
<?= view('partial/pos_data_table', [
    'id' => 'fx-batch-lines', 'mode' => 'style',
    'headers' => ['item' => $itemLabel, 'old' => $t('price'), 'new' => $t('new')],
    'rows' => array_map(static fn(array $line): array => [
        'item' => $unit($line), 'old' => $amount($line['old_price']), 'new' => $amount($line['new_price']),
    ], $batch['lines']),
], ['saveData' => false]) ?>
<button type="button" id="fx-print" class="btn btn-default print_hide"><?= $t('print') ?></button>
<?php if ($batch['reversed']): ?><p class="print_hide"><?= $t('reversed') ?></p>
<?php elseif ($batch['reverses_batch_id'] === null): ?>
<?= form_open('fx-retail/reverse/' . (int)$batch['batch_id'], ['class' => 'pos-stock-form print_hide', 'id' => 'fx-reverse-form']) ?>
<?= form_hidden('request_key', $batch_key) ?>
<label for="fx-reason"><?= $t('reason') ?></label>
<input id="fx-reason" class="form-control" name="reason" minlength="2" maxlength="160" required>
<button type="submit" class="btn btn-default"><?= $t('reverse') ?></button>
<?= form_close() ?>
<?php endif ?>
</section>
<script>document.getElementById('fx-print').addEventListener('click', () => window.print());</script>
<?php endif ?>
<div class="print_hide">
<?php if ($preview): ?>
<section class="pos-stock-module" aria-labelledby="fx-review">
<h2 id="fx-review"><?= $t('preview') ?> · <bdi><?= (int)$preview['step'] ?> YER</bdi></h2>
<?php if (!$preview['enabled']): ?><p class="alert alert-info"><?= $t('disabled') ?></p><?php endif ?>
<?= form_open('fx-retail/approve', ['class' => 'recv-price-review', 'id' => 'fx-approve-form']) ?>
<?= form_hidden('request_key', $preview['key']) ?>
<?php
$hasChoices = false;
$reviewRows = [];
foreach ($preview['lines'] as $row):
    $ready = $row['status'] === 'ready';
    $hasChoices = $hasChoices || $ready;
    $c = $ready ? $row['calculation'] : null;
    $line = [
        'item' => $unit($row),
        'status' => '<span class="pos-stock-badge" data-state="' . ($ready ? 'received' : 'draft') . '">' . $t($row['status']) . '</span>',
        'old' => $amount($row['old_price']),
    ];
    if ($ready):
        $line['cost'] = $amount($c['replacement']);
        $line['nearest'] = ['sort' => $c['nearest'], 'html' => $money($c['nearest'])
            . '<small class="pos-table-unit">' . $t('gain') . ': ' . $money($c['nearest_margin']) . '</small>'
            . ($c['nearest_eligible'] ? '' : '<small class="text-danger">' . $t('below_target') . '</small>')];
        $line['safe'] = ['sort' => $c['safe'], 'html' => $money($c['safe'])
            . '<small class="pos-table-unit">' . $t('gain') . ': ' . $money($c['safe_margin']) . '</small>'];
        ob_start();
?>
        <div class="pos-table-row-actions">
            <details>
                <summary><?= esc(lang('ReceivingUi.rate_details')) ?></summary>
                <p><?= $t('reference') ?>: <?= esc($row['source']['source_reference']) ?> · <bdi><?= esc($row['source']['source_cost']) ?> <?= esc($row['source']['currency_code']) ?></bdi></p>
                <p><bdi>1 <?= esc($row['rate']['currency_code']) ?> = <?= esc($row['rate']['yer_per_unit']) ?> YER</bdi> · <?= esc($row['rate']['source_reference']) ?> · <bdi><?= esc($row['rate']['effective_at']) ?> UTC</bdi></p>
                <p><?= $t('before') ?>: <?= $money($c['raw']) ?></p>
            </details>
            <?php if ($preview['enabled']): ?>
                <div>
                    <label for="fx-choice-<?= (int)$row['item_id'] ?>"><?= $t('select') ?></label>
                    <select class="form-control" name="choice[<?= (int)$row['item_id'] ?>]" id="fx-choice-<?= (int)$row['item_id'] ?>">
                        <option value="skip"><?= $t('skip') ?></option>
                        <?php if ($c['nearest_eligible']): ?><option value="nearest"><?= $t('nearest') ?> · <?= esc(\App\Libraries\FxRetailMath::visible($c['nearest'])) ?> YER</option><?php endif ?>
                        <option value="safe"><?= $t('safe') ?> · <?= esc(\App\Libraries\FxRetailMath::visible($c['safe'])) ?> YER</option>
                    </select>
                </div>
            <?php endif ?>
        </div>
<?php
        $line['actions'] = ob_get_clean();
    endif;
    $reviewRows[] = $line;
endforeach;
echo view('partial/pos_data_table', [
    'id' => 'fx-review-table', 'labelledBy' => 'fx-review',
    'headers' => ['item' => $itemLabel, 'status' => $label('table_status'), 'old' => $t('price'), 'cost' => $t('replacement'),
        'nearest' => $t('nearest'), 'safe' => $t('safe'), 'actions' => $actionsLabel],
    'rows' => $reviewRows,
], ['saveData' => false]);
?>
<?php if ($preview['enabled'] && $hasChoices): ?><div class="recv-price-actions"><button class="btn btn-primary" type="submit"><?= $t('approve') ?></button></div><?php endif ?>
<?= form_close() ?>
</section>
<?php endif ?>

<section class="pos-stock-module" aria-labelledby="fx-candidates">
<h2 id="fx-candidates"><?= $t('sources') ?></h2>
<?php if ($sources): ?>
<p><?= esc(lang('ReceivingUi.pick_hint')) ?></p>
<?= form_open('fx-retail/preview', ['class' => 'recv-price-picker', 'id' => 'fx-preview-form']) ?>
<?php
$candidateRows = array_map(static function (array $row) use ($amount, $t): array {
    $itemId = (int) $row['item_id'];
    return [
        'actions' => '<label class="pos-table-choice"><input type="checkbox" name="items[]" value="' . $itemId . '">'
            . '<span class="sr-only">' . $t('select') . ' ' . esc($row['name']) . '</span></label>',
        'item' => '<strong>' . esc($row['name']) . '</strong>'
            . '<small class="pos-table-unit"><bdi>#' . $itemId . '</bdi> ' . esc($row['pack_name'] ?? '') . '</small>',
        'barcode' => empty($row['item_number']) ? '—' : '<bdi>' . esc($row['item_number']) . '</bdi>',
        'currency' => '<bdi>' . esc($row['currency_code']) . '</bdi>',
        'price' => $amount($row['unit_price']),
    ];
}, $sources);
echo view('partial/pos_data_table', [
    'id' => 'fx-candidate-table', 'labelledBy' => 'fx-candidates', 'mode' => 'page', 'essential' => ['item'],
    'headers' => ['actions' => $t('select'), 'item' => $itemLabel, 'barcode' => esc(lang('Items.item_number')),
        'currency' => $label('currency'), 'price' => $t('price')],
    'rows' => $candidateRows,
], ['saveData' => false]);
?>
<div class="recv-price-actions">
    <button class="btn btn-primary" type="submit"><?= $t('preview') ?></button>
    <span class="recv-price-count" hidden><?= esc(lang('ReceivingUi.picked')) ?>: <output>0</output></span>
</div>
<?= form_close() ?>
<script src="<?= esc(base_url('js/pos-receiving-prices.js'), 'attr') ?>" defer></script>
<?php else: ?><p class="recv-empty"><?= esc(lang('ReceivingUi.no_pricing')) ?></p><?php endif ?>
<nav class="pos-stock-actions recv-price-pagination" aria-label="<?= $t('sources') ?>">
    <?php if ($next): ?><?= anchor('fx-retail?after=' . (int)$next . '#fx-candidates', $t('next'), ['class' => 'btn btn-default']) ?><?php endif ?>
    <?php if ($paged): ?><?= anchor('fx-retail#fx-candidates', $t('first'), ['class' => 'btn btn-default']) ?><?php endif ?>
</nav>
</section>

<section class="pos-stock-module">
<h2><?= $t('settings') ?></h2>
<?= form_open('fx-retail/settings', ['class' => 'pos-stock-form', 'id' => 'fx-settings-form']) ?>
<p><label for="fx-step"><?= $t('step') ?></label><select name="step" class="form-control" id="fx-step">
    <?php foreach ([100, 10] as $step): ?><option value="<?= $step ?>" <?= (int)$settings['rounding_step'] === $step ? 'selected' : '' ?>><?= $step ?> YER</option><?php endforeach ?>
</select></p>
<p><label for="fx-enable"><?= $t('enabled') ?></label><select name="enabled" class="form-control" id="fx-enable">
    <option value="1" <?= $settings['enabled'] ? 'selected' : '' ?>><?= $t('on') ?></option>
    <option value="0" <?= !$settings['enabled'] ? 'selected' : '' ?>><?= $t('off') ?></option>
</select></p>
<button class="btn btn-default" type="submit"><?= $t('save') ?></button>
<?= form_close() ?>
</section>

<section class="pos-stock-module" id="fx-cost-source">
<h2><?= $t('source') ?></h2><p><?= $t('guide') ?></p>
<form action="<?= esc(site_url('fx-retail') . '#fx-cost-source', 'attr') ?>" method="get" class="pos-stock-form">
<p><label for="fx-q"><?= $t('search') ?></label>
<input id="fx-q" name="q" class="form-control" value="<?= esc($lookup, 'attr') ?>" maxlength="80" required></p>
<button type="submit" class="btn btn-default"><?= esc(lang('ReceivingUi.search')) ?></button>
</form>
<?php if ($items): ?>
<?= view('partial/pos_data_table', [
    'id' => 'fx-source-results', 'headers' => ['item' => $itemLabel],
    'rows' => array_map(static fn(array $row): array => ['item' => $unit($row)], $items),
], ['saveData' => false]) ?>
<?php endif ?>
<?= form_open('fx-retail/source', ['class' => 'pos-stock-form', 'id' => 'fx-source-form']) ?>
<p><label for="fx-item"><?= $t('item') ?></label><input class="form-control" id="fx-item" name="item_id" inputmode="numeric" required value="<?= count($items) === 1 ? (int)$items[0]['item_id'] : '' ?>"></p>
<p><label for="fx-invoice-line"><?= $t('invoice_line') ?></label>
<select class="form-control" id="fx-invoice-line" name="invoice_line_id">
    <option value=""><?= $t('manual_reference') ?></option>
    <?php foreach ($invoiceChoices as $line): ?>
        <option value="<?= (int)$line['line_id'] ?>">#<?= (int)$line['item_id'] ?> · <?= esc($line['invoice_reference']) ?> · <?= esc($line['original_line_total']) ?> <?= esc($line['currency_code']) ?> / <?= esc($line['base_quantity']) ?></option>
    <?php endforeach ?>
</select><small><?= $t('invoice_line_help') ?></small></p>
<p><label for="fx-cur"><?= $t('currency') ?></label><select class="form-control" id="fx-cur" name="currency">
<?php foreach (['YER', 'SAR', 'USD'] as $currency): ?><option><?= $currency ?></option><?php endforeach ?>
</select></p>
<p><label for="fx-cost"><?= $t('cost') ?></label><input class="form-control" name="cost" id="fx-cost" dir="ltr" inputmode="decimal" maxlength="21"></p>
<p><label for="fx-ref"><?= $t('reference') ?></label><input class="form-control" name="reference" id="fx-ref" maxlength="160"></p>
<p><label for="fx-kind"><?= $t('kind') ?></label><select class="form-control" name="kind" id="fx-kind">
<?php foreach (['manual', 'fixed', 'percentage'] as $kind): ?><option value="<?= $kind ?>"><?= $t($kind) ?></option><?php endforeach ?>
</select></p>
<p><label for="fx-margin"><?= $t('margin') ?></label><input class="form-control" name="margin" id="fx-margin" dir="ltr" inputmode="decimal" maxlength="21"></p>
<button class="btn btn-default" type="submit"><?= $t('save') ?></button>
<?= form_close() ?>
</section>

<section class="pos-stock-module">
<h2><?= $t('history') ?></h2>
<?php if ($recent === []): ?><p class="recv-empty"><?= $label('no_batches') ?></p><?php else: ?>
<?= view('partial/pos_data_table', [
    'id' => 'fx-batch-history',
    'headers' => ['batch' => $t('batch'), 'date' => esc(lang('Common.date'))],
    'rows' => array_map(static fn(array $row): array => [
        'batch' => ['sort' => $row['batch_id'], 'html' => anchor('fx-retail/batch/' . (int)$row['batch_id'], $t('batch') . ' #' . (int)$row['batch_id'])],
        'date' => '<time class="pos-table-date"><bdi>' . esc($row['recorded_at']) . ' UTC</bdi></time>',
    ], $recent),
], ['saveData' => false]) ?>
<?php endif ?>
</section>
</div>
</section>
<?= view('partial/footer') ?>
