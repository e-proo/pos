<?php
$t = static fn (string $key, array $args = []): string => esc(lang('PurchaseFx.' . $key, $args));
$displayRate = static fn (string $value): string => str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
$clock = static fn (string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone($timezone))->format('Y-m-d H:i');
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<section class="pos-stock-page recv-workspace pos-workspace pos-section-page" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" aria-labelledby="purchase-fx-title">
<?= view('receivings/workspace_heading', ['headingId' => 'purchase-fx-title', 'sectionKey' => 'rates', 'heading' => $t('title'),
    'intro' => $t('scope'), 'backPath' => 'receivings']) ?>
    <?php if ($saved): ?>
        <p class="alert alert-success" role="status"><?= $t('saved') ?></p>
        <?php if ($canReviewPricing && in_array($saved, ['SAR', 'USD'], true)): ?>
            <p><?= anchor('fx-retail?currency=' . $saved . '#fx-proposals', esc(lang('FxRetail.review_currency')), ['class' => 'btn btn-primary pw-btn']) ?></p>
        <?php endif ?>
    <?php endif ?>
    <?php if ($error !== null): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>
    <div class="recv-columns recv-rates">
    <section class="pos-stock-module pw-panel" aria-labelledby="fx-current">
        <h2 id="fx-current"><?= $t('current') ?></h2>
        <?php
        $currentRows = [['currency' => 'YER', 'rate' => $t('fixed')]];
        foreach ($current as $currency => $quote) {
            $currentRows[] = [
                'currency' => '<bdi>' . esc($currency) . '</bdi>',
                'rate' => $quote === null ? $t('missing') : [
                    'sort' => $quote['yer_per_unit'],
                    'html' => '<strong><bdi class="pos-table-money">' . esc($displayRate($quote['yer_per_unit'])) . ' YER</bdi></strong>',
                ],
                'date' => $quote === null ? '—' : '<bdi class="pos-table-date">' . esc($clock($quote['effective_at'])) . '</bdi>',
            ];
        }
        ?>
        <?= view('partial/pos_data_table', [
            'id' => 'purchase-fx-current', 'labelledBy' => 'fx-current', 'mode' => 'local',
            'headers' => ['currency' => $t('currency'), 'rate' => $t('rate'), 'date' => esc(lang('ReceivingUi.effective'))],
            'rows' => $currentRows,
        ], ['saveData' => false]) ?>
    </section>
    <section class="pos-stock-module pw-panel" aria-labelledby="fx-record-title">
        <h2 id="fx-record-title"><?= $t('new') ?></h2>
        <?= form_open('purchase-fx/record', ['class' => 'pos-stock-form pw-fields', 'id' => 'purchase-fx-form']) ?>
        <?= form_hidden('request_key', $input['request_key']) ?>
        <p><label for="fx-currency"><?= $t('currency') ?></label>
            <select id="fx-currency" name="currency" class="form-control">
                <?php foreach (['SAR', 'USD'] as $currency): ?>
                    <option value="<?= $currency ?>" <?= $input['currency'] === $currency ? 'selected' : '' ?>><?= $currency ?></option>
                <?php endforeach ?>
            </select></p>
        <p><label for="fx-rate"><?= $t('rate') ?></label>
            <input class="form-control" name="rate" id="fx-rate" dir="ltr" inputmode="decimal" maxlength="21" value="<?= esc($input['rate'], 'attr') ?>" required></p>
        <p><label for="fx-effective"><?= $t('effective', [$timezone]) ?></label>
            <input class="form-control" name="effective_at" id="fx-effective" type="datetime-local" value="<?= esc($input['effective_at'], 'attr') ?>" required></p>
        <p><label for="fx-source"><?= $t('source') ?></label>
            <input class="form-control" name="source_reference" id="fx-source" maxlength="160" value="<?= esc($input['source_reference'], 'attr') ?>" required></p>
        <button class="btn btn-primary pw-btn" type="submit"><?= $t('save') ?></button>
        <?= form_close() ?>
    </section>
    </div>
    <section class="pos-stock-module pw-panel" aria-labelledby="fx-recent-title">
        <h2 id="fx-recent-title"><?= $t('history') ?></h2>
        <?php if ($recent === []): ?><p><?= $t('no_history') ?></p><?php else: ?>
            <?= view('partial/pos_data_table', [
                'id' => 'purchase-fx-history', 'labelledBy' => 'fx-recent-title', 'mode'=>'page', 'exportUrl'=>site_url('purchase-fx').'?format=pdf-data',
                'headers' => ['id' => esc(lang('Common.id')), 'currency' => $t('currency'), 'rate' => $t('rate'),
                    'date' => esc(lang('ReceivingUi.effective')), 'source' => $t('source')],
                'rows' => array_map(static fn (array $row): array => [
                    'id' => (string) (int) $row['rate_id'],
                    'currency' => '<bdi>' . esc($row['currency_code']) . '</bdi>',
                    'rate' => ['sort' => $row['yer_per_unit'], 'html' => '<bdi>' . esc($displayRate($row['yer_per_unit'])) . ' YER</bdi>'],
                    'date' => '<bdi class="pos-table-date">' . esc($clock($row['effective_at'])) . '</bdi>',
                    'source' => esc($row['source_reference']),
                ], $recent),
            ], ['saveData' => false]) ?>
        <?php endif ?>
    </section>
</section>
<?= view('partial/footer') ?>
