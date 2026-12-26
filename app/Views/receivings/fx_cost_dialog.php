<?php

use App\Libraries\FxRetailMath;

$reviewing = $attentionReview !== null;
$visible   = static fn (string $value): string => esc(FxRetailMath::visible($value));
?>
<dialog class="recv-cost-dialog print_hide" id="fx-cost-source" aria-labelledby="fx-source-title" data-reopen="<?= $openSource ? 'true' : ($error === 'review_unavailable' ? 'blocked' : 'false') ?>"
        <?php if ($reviewing): ?>data-review-focus="fx-attention-review-<?= (int) $linkedItem ?>"
        data-add-url="<?= esc(site_url('fx-retail') . '?tab=attention&attention_after=' . (int) $attentionAfter . '#fx-cost-source', 'attr') ?>"<?php endif ?>>
<div class="recv-cost-dialog-body recv-fx-config pw-fields">
    <header class="recv-fx-intro">
        <form method="dialog" class="recv-cost-close"><button class="btn btn-default pw-btn pw-secondary" type="submit"><?= $t('close') ?></button></form>
        <h2 id="fx-source-title"><?= $t($reviewing ? 'review_source' : 'source') ?></h2>
        <p><?= $t($reviewing ? 'tracking_review_help' : 'guide') ?></p>
        <?php if ($openSource && $error): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>
    </header>
    <?php if ($reviewing): ?>
    <section class="recv-fx-step" aria-labelledby="fx-invoice-summary">
        <h3 id="fx-invoice-summary"><span aria-hidden="true">1</span><?= $t('review_source') ?></h3>
        <div class="recv-fx-review-summary">
            <strong><?= esc($attentionReview['item']['name']) ?></strong>
            <small><?= esc($attentionReview['item']['pack_name'] ?? '') ?></small>
            <dl>
                <div><dt><?= $t('reference') ?></dt><dd><bdi><?= esc($attentionReview['document']['invoice_reference']) ?></bdi></dd></div>
                <div><dt><?= esc(lang('Common.date')) ?></dt><dd><bdi><?= esc($attentionReview['document']['invoice_date']) ?></bdi></dd></div>
                <div><dt><?= $t('cost') ?></dt><dd><bdi><?= $visible($attentionReview['cost']) ?> <?= esc($attentionReview['document']['currency_code']) ?></bdi></dd></div>
                <div><dt><?= $t('price') ?></dt><dd><bdi><?= $visible($attentionReview['item']['unit_price']) ?> YER</bdi></dd></div>
                <div><dt><?= $t('source') ?></dt><dd>
                    <?php if ($attentionReview['source'] === null): ?><?= $t('missing_source') ?>
                    <?php elseif ($attentionReview['source']['margin_kind'] === 'manual'): ?><?= $t('manual') ?>
                    <?php else: ?><bdi><?= $visible($attentionReview['source']['source_cost']) ?> <?= esc($attentionReview['source']['currency_code']) ?></bdi>
                    <?php endif ?>
                </dd></div>
            </dl>
            <p class="recv-fx-review-reason"><strong><?= $t('attention_reason') ?></strong><br><?= $t($attentionReview['reason']) ?></p>
            <?php if (!$attentionReview['usable']): ?><p class="alert alert-warning" role="status"><?= $t('tracking_cost') ?></p><?php endif ?>
        </div>
    </section>
    <?php else: ?>
    <div class="recv-fx-step" aria-labelledby="fx-find-title">
        <h3 id="fx-find-title"><span aria-hidden="true">1</span><?= $t('find_product') ?></h3>
        <form action="<?= esc(site_url('fx-retail'), 'attr') ?>" method="get" class="recv-fx-search">
            <input type="hidden" name="tab" value="<?= esc($tab, 'attr') ?>">
            <div class="recv-fx-field">
                <label for="fx-q"><?= $t('search') ?></label>
                <input id="fx-q" type="search" name="q" class="form-control" value="<?= esc($lookup, 'attr') ?>" maxlength="80" required>
            </div>
            <button type="submit" class="btn btn-default pw-btn pw-secondary"><?= $label('search') ?></button>
        </form>
        <?php if ($items): ?>
            <?php if (count($items) > 1): ?><p class="recv-fx-hint"><?= $t('choose_result') ?></p><?php endif ?>
            <?= view('partial/pos_data_table', [
                'id' => 'fx-source-results', 'labelledBy' => 'fx-find-title',
                'headers' => ['item' => $itemLabel, 'id' => $t('item')],
                'rows' => array_map(static fn(array $row): array => [
                    'item' => esc($row['name']) . (empty($row['item_number']) ? '' : ' · <bdi>' . esc($row['item_number']) . '</bdi>')
                        . (empty($row['pack_name']) ? '' : '<small class="pos-table-unit">' . esc($row['pack_name']) . '</small>'),
                    'id' => '<bdi>' . (int)$row['item_id'] . '</bdi>',
                ], $items),
                'mode' => 'style',
            ], ['saveData' => false]) ?>
        <?php elseif ($lookup !== ''): ?><p class="recv-empty" role="status"><?= $t('no_items_found') ?></p><?php endif ?>
    </div>
    <?php endif ?>

    <?php if (!$reviewing || $attentionReview['usable']): ?>
    <?= form_open('fx-retail/source', ['class' => 'recv-fx-source-form', 'id' => 'fx-source-form']) ?>
        <?= form_hidden(['tab' => $tab, 'source_q' => $lookup, 'source_item' => (string) ($linkedItem ?? ''), 'source_line' => (string) ($linkedInvoiceLine ?? '')]) ?>
        <?php if ($reviewing): ?>
            <?= form_hidden(['attention_review' => '1', 'item_id' => (string) $linkedItem, 'invoice_line_id' => (string) $linkedInvoiceLine,
                'currency'                      => $attentionReview['document']['currency_code'], 'cost' => '', 'reference' => '']) ?>
        <?php else: ?>
        <div class="recv-fx-step" role="group" aria-labelledby="fx-source-step">
            <h3 id="fx-source-step"><span aria-hidden="true">2</span><?= $t('record_cost') ?></h3>
            <div class="recv-fx-identity-fields">
                <div class="recv-fx-field">
                    <label for="fx-item"><?= $t('item') ?></label>
                    <input class="form-control" id="fx-item" name="item_id" dir="ltr" inputmode="numeric" required
                           value="<?= esc($sourceInput['item_id'] ?? (count($items) === 1 ? (string)$items[0]['item_id'] : ''), 'attr') ?>">
                </div>
                <div class="recv-fx-field">
                    <label for="fx-invoice-line"><?= $t('invoice_line') ?></label>
                    <select class="form-control" id="fx-invoice-line" name="invoice_line_id" aria-describedby="fx-invoice-help">
                        <option value=""><?= $t('manual_reference') ?></option>
                        <?php foreach ($invoiceChoices as $line): ?>
                            <option value="<?= (int)$line['line_id'] ?>"<?= (string)($sourceInput['invoice_line_id'] ?? $linkedInvoiceLine) === (string)$line['line_id'] ? ' selected' : '' ?>>#<?= (int)$line['item_id'] ?> · <?= esc($line['invoice_reference']) ?> · <?= esc($line['original_line_total']) ?> <?= esc($line['currency_code']) ?> / <?= esc($line['base_quantity']) ?></option>
                        <?php endforeach ?>
                    </select>
                    <small id="fx-invoice-help"><?= $t('invoice_line_help') ?></small>
                </div>
            </div>
            <div class="recv-fx-manual" role="group" aria-labelledby="fx-manual-title">
                <h4 id="fx-manual-title"><?= $t('manual_cost') ?></h4>
                <p class="recv-fx-hint"><?= $t('manual_cost_help') ?></p>
                <div class="recv-fx-cost-fields">
                    <div class="recv-fx-field">
                        <label for="fx-cur"><?= $t('currency') ?></label>
                        <select class="form-control" id="fx-cur" name="currency">
                            <?php foreach (['YER', 'SAR', 'USD'] as $currency): ?><option<?= ($sourceInput['currency'] ?? 'YER') === $currency ? ' selected' : '' ?>><?= $currency ?></option><?php endforeach ?>
                        </select>
                    </div>
                    <div class="recv-fx-field">
                        <label for="fx-cost"><?= $t('cost') ?></label>
                        <input class="form-control" name="cost" id="fx-cost" value="<?= esc($sourceInput['cost'] ?? '', 'attr') ?>" dir="ltr" inputmode="decimal" maxlength="21">
                    </div>
                    <div class="recv-fx-field">
                        <label for="fx-ref"><?= $t('reference') ?></label>
                        <input class="form-control" name="reference" id="fx-ref" value="<?= esc($sourceInput['reference'] ?? '', 'attr') ?>" maxlength="160">
                    </div>
                </div>
            </div>
        </div>
        <?php endif ?>
        <div class="recv-fx-step" role="group" aria-labelledby="fx-policy-title">
            <h3 id="fx-policy-title"><span aria-hidden="true"><?= $reviewing ? '2' : '3' ?></span><?= $t('kind') ?></h3>
            <div class="recv-fx-policy-fields">
                <div class="recv-fx-field">
                    <label class="sr-only" for="fx-kind"><?= $t('kind') ?></label>
                    <select class="form-control" name="kind" id="fx-kind">
                        <?php foreach ($reviewing ? ['fixed', 'percentage'] : ['manual', 'fixed', 'percentage'] as $kind): ?><option value="<?= $kind ?>"<?= ($sourceInput['kind'] ?? $linkedMarginKind) === $kind ? ' selected' : '' ?>><?= $t($kind) ?></option><?php endforeach ?>
                    </select>
                </div>
                <div class="recv-fx-field">
                    <label for="fx-margin"><?= $t('margin') ?></label>
                    <input class="form-control" name="margin" id="fx-margin" dir="ltr" inputmode="decimal" maxlength="21"<?= $reviewing ? ' required' : '' ?> value="<?= esc($sourceInput['margin'] ?? $linkedMargin, 'attr') ?>">
                </div>
            </div>
        </div>
        <div class="recv-fx-submit">
            <p><?= $t('source_save_help') ?></p>
            <?php if ($linkedInvoiceLine !== null): ?>
                <button class="btn btn-primary pw-btn" type="submit" name="preview_after_source" value="1"><?= esc(lang('PurchaseFx.preview_save_and_review')) ?></button>
            <?php else: ?>
                <button class="btn btn-primary pw-btn" type="submit"><?= $t('save_source') ?></button>
            <?php endif ?>
        </div>
    <?= form_close() ?>
    <?php endif ?>
</div>
</dialog>
<script src="<?= esc(base_url('js/pos-fx-cost-dialog.js'), 'attr') ?>" defer></script>
