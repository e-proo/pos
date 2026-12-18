<?php
$t = static fn (string $key, array $args = []): string => esc(lang('PurchaseFx.' . $key, $args));
$clock = static fn (string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone($timezone))->format('Y-m-d H:i');
?>
<?= view('partial/header') ?>
<section class="pos-stock-page pos-stock-quick" aria-labelledby="purchase-fx-title">
    <header>
        <h1 id="purchase-fx-title"><?= $t('title') ?></h1>
        <p><?= $t('scope') ?></p>
        <p><?= anchor('receivings', $t('back'), ['class' => 'btn btn-default']) ?></p>
    </header>
    <?php if ($saved): ?><p class="alert alert-success" role="status"><?= $t('saved') ?></p><?php endif ?>
    <?php if ($error !== null): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>
    <section class="pos-stock-module" aria-labelledby="fx-current">
        <h2 id="fx-current"><?= $t('current') ?></h2>
        <dl>
            <dt><bdi>YER</bdi></dt><dd><?= $t('fixed') ?></dd>
            <?php foreach ($current as $currency => $quote): ?>
                <dt><bdi><?= esc($currency) ?></bdi></dt>
                <dd><?= $quote === null ? $t('missing') : '<bdi>' . esc($quote['yer_per_unit']) . ' YER</bdi> · <bdi>' . esc($clock($quote['effective_at'])) . '</bdi>' ?></dd>
            <?php endforeach ?>
        </dl>
    </section>
    <section class="pos-stock-module" aria-labelledby="fx-record-title">
        <h2 id="fx-record-title"><?= $t('new') ?></h2>
        <?= form_open('purchase-fx/record', ['class' => 'pos-stock-form', 'id' => 'purchase-fx-form']) ?>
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
        <button class="btn btn-primary" type="submit"><?= $t('save') ?></button>
        <?= form_close() ?>
    </section>
    <section class="pos-stock-module" aria-labelledby="fx-recent-title">
        <h2 id="fx-recent-title"><?= $t('history') ?></h2>
        <?php if ($recent === []): ?><p><?= $t('no_history') ?></p><?php else: ?>
            <ul id="purchase-fx-history">
                <?php foreach ($recent as $row): ?>
                    <li>#<?= (int) $row['rate_id'] ?> · <bdi><?= esc($row['currency_code']) ?> / <?= esc($row['yer_per_unit']) ?> YER</bdi> · <bdi><?= esc($clock($row['effective_at'])) ?></bdi> · <?= esc($row['source_reference']) ?></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </section>
</section>
<?= view('partial/footer') ?>
