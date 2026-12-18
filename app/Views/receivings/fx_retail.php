<?php
$t = static fn(string $name): string => esc(lang('FxRetail.' . $name));
$money = static fn(string $value): string => '<bdi>' . esc(\App\Libraries\FxRetailMath::visible($value)) . ' YER</bdi>';
$unit = static fn(array $row): string => esc($row['name']) . ' · <bdi>#' . (int)$row['item_id'] . ' ' . esc($row['sku'] ?? $row['item_number'] ?? '') . '</bdi> ' . esc($row['unit'] ?? $row['pack_name'] ?? '');
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace" aria-labelledby="fx-retail-title">
<?= view('receivings/workspace_heading', ['headingId' => 'fx-retail-title', 'heading' => $t('title'),
    'intro' => $t('scope'), 'backPath' => 'receivings']) ?>
<?php if ($saved): ?><p class="alert alert-success print_hide" role="status"><?= $t('saved') ?></p><?php endif ?>
<?php if ($error): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>
<?php if ($batch): ?>
<section class="pos-stock-module" id="fx-printed-batch">
<h2><?= $t('batch') ?> #<?= (int)$batch['batch_id'] ?></h2>
<p><bdi><?= esc($batch['recorded_at']) ?> UTC</bdi></p>
<?php if ($batch['reason']): ?><p><?= $t('reason') ?>: <?= esc($batch['reason']) ?></p><?php endif ?>
<ul id="fx-batch-lines">
<?php foreach ($batch['lines'] as $line): ?>
    <li><?= $unit($line) ?> · <?= $t('price') ?> <?= $money($line['old_price']) ?> · <?= $t('new') ?> <?= $money($line['new_price']) ?></li>
<?php endforeach ?>
</ul>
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
<?= form_open('fx-retail/approve', ['class' => 'pos-stock-form', 'id' => 'fx-approve-form']) ?>
<?= form_hidden('request_key', $preview['key']) ?>
<?php foreach ($preview['lines'] as $row): ?>
<fieldset class="pos-stock-module">
    <legend><?= $unit($row) ?></legend>
    <p><?= $t('price') ?>: <?= $money($row['old_price']) ?> · <?= $t($row['status']) ?></p>
    <?php if ($row['status'] === 'ready'): $c = $row['calculation']; ?>
        <ul>
            <li><?= $t('reference') ?>: <?= esc($row['source']['source_reference']) ?> · <bdi><?= esc($row['source']['source_cost']) ?> <?= esc($row['source']['currency_code']) ?></bdi></li>
            <li><bdi>1 <?= esc($row['rate']['currency_code']) ?> = <?= esc($row['rate']['yer_per_unit']) ?> YER</bdi> · <?= esc($row['rate']['source_reference']) ?> · <bdi><?= esc($row['rate']['effective_at']) ?> UTC</bdi></li>
            <li><?= $t('replacement') ?>: <?= $money($c['replacement']) ?></li>
            <li><?= $t('before') ?>: <?= $money($c['raw']) ?></li>
            <li><?= $t('nearest') ?>: <?= $money($c['nearest']) ?> · <?= $t('gain') ?>: <?= $money($c['nearest_margin']) ?></li>
            <li><?= $t('safe') ?>: <?= $money($c['safe']) ?> · <?= $t('gain') ?>: <?= $money($c['safe_margin']) ?></li>
        </ul>
        <?php if (!$c['nearest_eligible']): ?><p class="alert alert-warning"><?= $t('below_target') ?></p><?php endif ?>
        <label for="fx-choice-<?= (int)$row['item_id'] ?>"><?= $t('select') ?></label>
        <select class="form-control" name="choice[<?= (int)$row['item_id'] ?>]" id="fx-choice-<?= (int)$row['item_id'] ?>">
            <option value="skip"><?= $t('skip') ?></option>
            <?php if ($c['nearest_eligible']): ?><option value="nearest"><?= $t('nearest') ?></option><?php endif ?>
            <option value="safe"><?= $t('safe') ?></option>
        </select>
    <?php endif ?>
</fieldset>
<?php endforeach ?>
<?php if ($preview['enabled']): ?><button class="btn btn-primary" type="submit"><?= $t('approve') ?></button><?php endif ?>
<?= form_close() ?>
</section>
<?php endif ?>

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

<section class="pos-stock-module">
<h2><?= $t('source') ?></h2><p><?= $t('guide') ?></p>
<form action="<?= esc(site_url('fx-retail'), 'attr') ?>" method="get" class="pos-stock-form">
<p><label for="fx-q"><?= $t('search') ?></label>
<input id="fx-q" name="q" class="form-control" value="<?= esc($lookup, 'attr') ?>" maxlength="80" required></p>
<button type="submit" class="btn btn-default"><?= esc(lang('ReceivingUi.search')) ?></button>
</form>
<?php if ($items): ?><ul class="recv-list"><?php foreach ($items as $i): ?><li><?= $unit($i) ?></li><?php endforeach ?></ul><?php endif ?>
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
<h2><?= $t('sources') ?></h2>
<?php if ($sources): ?>
<p><?= esc(lang('ReceivingUi.choices')) ?></p>
<?= form_open('fx-retail/preview', ['class' => 'pos-stock-form', 'id' => 'fx-preview-form']) ?>
<?php foreach ($sources as $row): ?>
<label class="recv-check"><input type="checkbox" name="items[]" value="<?= (int)$row['item_id'] ?>"> <?= $unit($row) ?> · <bdi><?= esc($row['currency_code']) ?></bdi> · <?= $money($row['unit_price']) ?></label>
<?php endforeach ?>
<button class="btn btn-primary" type="submit"><?= $t('preview') ?></button>
<?= form_close() ?>
<?php else: ?><p class="recv-empty"><?= esc(lang('ReceivingUi.no_pricing')) ?></p><?php endif ?>
<?php if ($next): ?><p><?= anchor('fx-retail?after=' . (int)$next, $t('next')) ?></p><?php endif ?>
<?= anchor('fx-retail', $t('first')) ?>
</section>
<section class="pos-stock-module">
<h2><?= $t('history') ?></h2>
<?php if ($recent === []): ?><p class="recv-empty"><?= esc(lang('ReceivingUi.no_batches')) ?></p><?php endif ?>
<ul class="recv-list"><?php foreach ($recent as $row): ?>
<li><?= anchor('fx-retail/batch/' . (int)$row['batch_id'], $t('batch') . ' #' . (int)$row['batch_id']) ?> · <bdi><?= esc($row['recorded_at']) ?> UTC</bdi></li>
<?php endforeach ?></ul>
</section>
</div>
</section>
<?= view('partial/footer') ?>
