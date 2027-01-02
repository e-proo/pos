<?php

use App\Libraries\BuiltAssetTags;

?><?= view('partial/header', ['pageTitle' => lang('OpeningBalances.title'), 'responsivePage' => true]) ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-opening-balances.css'), 'attr') ?>">
<?php
$id       = (int) ($values['customer_id'] ?? $customer ?? 0);
$selected = $id > 0 && !empty($customerName);
$back     = $selected ? site_url('customers/profile/' . $id) : site_url('customers');
$review   = $preview ?? $approved ?? null;
?>
<main class="pos-workspace opening-workspace pos-section-page" aria-labelledby="opening-heading">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('customers/workspace_nav', ['section' => $selected ? 'profile' : 'directory', 'customerId' => $selected ? $id : 0, 'customerName' => $customerName ?? '',
            'operationLabel'                           => lang('OpeningBalances.title'), 'headingId' => 'opening-heading', 'help' => lang('OpeningBalances.short_help'),
            'actionsHtml'                              => '<a class="pw-btn pw-secondary" href="' . esc($back, 'attr') . '">' . esc(lang($selected ? 'CustomerProfile.title' : 'CustomerExperience.back_to_list')) . '</a>']) ?>
    <?php else: ?>
    <header class="pw-head">
        <div>
            <a class="pw-link" href="<?= esc($back, 'attr') ?>"><?= esc(lang($selected ? 'CustomerProfile.title' : 'CustomerExperience.back_to_list')) ?></a>
            <h1 id="opening-heading"><?= esc(lang('OpeningBalances.title')) ?></h1>
            <p class="opening-description"><?= esc(lang('OpeningBalances.short_help')) ?></p>
        </div>
    </header>
    <?= view('customers/workspace_nav', ['section' => $selected ? 'profile' : 'directory', 'customerId' => $selected ? $id : 0, 'customerName' => $customerName ?? '', 'operationLabel' => lang('OpeningBalances.title')]) ?>
    <?php endif ?>
    <?php if (isset($error)): ?>
        <div class="alert alert-danger" role="alert"><?= esc($error) ?><?= !empty($line) ? ' · ' . esc(lang('OpeningBalances.line')) . ' ' . (int) $line : '' ?></div>
    <?php endif ?>
    <?php if ($review !== null): ?>
        <section class="pw-panel opening-card" aria-labelledby="opening-review-heading">
            <h2 id="opening-review-heading"><?= esc(lang(isset($approved) ? 'OpeningBalances.approved' : 'OpeningBalances.review_title')) ?></h2>
            <div class="opening-total">
                <span><?= esc(lang('OpeningBalances.total_debt')) ?></span>
                <strong><bdi><?= esc(to_currency($review['total'])) ?></bdi></strong>
            </div>
            <div class="opening-review-list">
                <?php foreach ($review['rows'] as $row): ?>
                    <dl class="opening-review-row">
                        <div><dt><?= esc(lang('OpeningBalances.customer_label')) ?></dt><dd><bdi><?= esc($row['name']) ?></bdi></dd></div>
                        <div><dt><?= esc(lang('OpeningBalances.amount')) ?></dt><dd><bdi><?= esc(to_currency($row['original_due'])) ?></bdi></dd></div>
                        <div><dt><?= esc(lang('OpeningBalances.effective')) ?></dt><dd><bdi><?= esc(substr($row['opened_at'], 0, 10)) ?></bdi></dd></div>
                        <div><dt><?= esc(lang('OpeningBalances.due')) ?></dt><dd><bdi><?= esc($row['due_date'] ?? lang('ReceivableAging.undated')) ?></bdi></dd></div>
                        <div><dt><?= esc(lang('OpeningBalances.reference_label')) ?></dt><dd><bdi><?= esc($row['source_ref'] === 'OPENING' ? lang('OpeningBalances.reference_auto') : $row['source_ref']) ?></bdi></dd></div>
                    </dl>
                <?php endforeach ?>
            </div>
            <?php if (isset($approved)): ?>
                <p class="opening-status" role="status"><?= esc(lang('OpeningBalances.saved_help')) ?></p>
                <div class="pw-actions">
                    <a class="pw-btn" href="<?= esc($selected ? site_url('customers/statement/' . $id) : site_url('customers/receivables'), 'attr') ?>"><?= esc(lang('OpeningBalances.view_debt')) ?></a>
                    <a class="pw-btn pw-secondary" href="<?= esc(site_url('opening-balances'), 'attr') ?>"><?= esc(lang('OpeningBalances.add_debt')) ?></a>
                </div>
                <small class="opening-receipt"><bdi><?= esc($key) ?></bdi></small>
            <?php else: ?>
                <?= form_open('opening-balances/approve', ['class' => 'opening-approve']) ?>
                    <input type="hidden" name="key" value="<?= esc($key, 'attr') ?>">
                    <label class="opening-review"><input type="checkbox" name="confirmed" value="yes" required> <?= esc(lang('OpeningBalances.check')) ?></label>
                    <div class="pw-actions">
                        <button type="submit" class="pw-btn"><?= esc(lang('OpeningBalances.save_debt')) ?></button>
                        <a class="pw-btn pw-secondary" href="<?= esc(site_url('opening-balances') . '?' . http_build_query(['edit' => $key]), 'attr') ?>"><?= esc(lang('OpeningBalances.edit')) ?></a>
                        <a class="pw-link" href="<?= esc($back, 'attr') ?>"><?= esc(lang('OpeningBalances.cancel')) ?></a>
                    </div>
                <?= form_close() ?>
            <?php endif ?>
        </section>
    <?php else: ?>
        <section class="pw-panel opening-card" aria-labelledby="opening-entry-heading">
            <h2 id="opening-entry-heading"><?= esc(lang('OpeningBalances.add_debt')) ?></h2>
            <?= form_open('opening-balances/preview', ['class' => 'pw-fields pos-credit-entry opening-form', 'id' => 'opening-manual']) ?>
                <?php if ($selected): ?>
                    <div class="opening-selected">
                        <span><?= esc(lang('OpeningBalances.customer_label')) ?></span>
                        <strong><bdi><?= esc($customerName) ?></bdi></strong>
                        <input type="hidden" id="opening-customer_id" name="customer_id" value="<?= esc((string) $id, 'attr') ?>">
                    </div>
                <?php else: ?>
                    <div class="form-group opening-customer">
                        <label for="opening-customer-search"><?= esc(lang('CustomerExperience.find_customer')) ?></label>
                        <input class="form-control" id="opening-customer-search" type="search" maxlength="100" required autocomplete="off" aria-describedby="opening-search-help">
                        <input type="hidden" id="opening-customer_id" name="customer_id" value="">
                        <p class="help-block" id="opening-search-help"><?= esc(lang('OpeningBalances.choose_customer')) ?></p>
                    </div>
                <?php endif ?>
                <div class="form-group opening-amount">
                    <label for="opening-amount"><?= esc(lang('OpeningBalances.amount')) ?></label>
                    <input class="form-control" id="opening-amount" name="amount" type="text" inputmode="decimal" maxlength="24" dir="auto" placeholder="0" required value="<?= esc($values['amount'] ?? '', 'attr') ?>">
                    <p class="help-block"><?= esc(lang('OpeningBalances.amount_help')) ?></p>
                </div>
                <div class="opening-fields">
                    <div class="form-group">
                        <label for="opening-effective_date"><?= esc(lang('OpeningBalances.effective')) ?></label>
                        <input class="form-control" id="opening-effective_date" name="effective_date" type="date" max="<?= date('Y-m-d') ?>" required value="<?= esc(($values['effective_date'] ?? '') ?: date('Y-m-d'), 'attr') ?>">
                    </div>
                    <details class="pw-disclosure opening-extra" <?= !empty($error) || !empty($values['due_date']) || (!empty($values['source_ref']) && $values['source_ref'] !== 'OPENING') ? 'open' : '' ?>>
                        <summary><?= esc(lang('OpeningBalances.optional_details')) ?></summary>
                        <div class="opening-extra-fields">
                            <div class="form-group">
                                <label for="opening-due_date"><?= esc(lang('OpeningBalances.due')) ?></label>
                                <input class="form-control" id="opening-due_date" name="due_date" type="date" value="<?= esc($values['due_date'] ?? '', 'attr') ?>">
                            </div>
                            <div class="form-group opening-reference">
                                <label for="opening-source_ref"><?= esc(lang('OpeningBalances.optional_reference')) ?></label>
                                <input class="form-control" id="opening-source_ref" name="source_ref" type="text" maxlength="80" aria-describedby="opening-ref-help" value="<?= esc($values['source_ref'] ?? '', 'attr') ?>">
                                <p class="help-block" id="opening-ref-help"><?= esc(lang('OpeningBalances.optional_reference_help')) ?></p>
                            </div>
                        </div>
                    </details>
                </div>
                <div class="pw-actions">
                    <button type="submit" class="pw-btn"><?= esc(lang('OpeningBalances.review_button')) ?></button>
                    <a class="pw-link" href="<?= esc($back, 'attr') ?>"><?= esc(lang('OpeningBalances.cancel')) ?></a>
                </div>
            <?= form_close() ?>
        </section>
        <?php if (!$selected): ?>
            <details class="pw-panel pw-disclosure opening-upload" <?= !empty($bulk) ? 'open' : '' ?>>
                <summary><?= esc(lang('OpeningBalances.csv_label')) ?></summary>
                <p><?= esc(lang('OpeningBalances.csv')) ?></p>
                <?= form_open_multipart('opening-balances/preview', ['class' => 'pw-fields opening-form', 'id' => 'opening-bulk']) ?>
                    <div class="form-group">
                        <label for="opening-bulk-date"><?= esc(lang('OpeningBalances.effective')) ?></label>
                        <input class="form-control" id="opening-bulk-date" name="effective_date" type="date" required max="<?= date('Y-m-d') ?>" value="<?= esc($values['effective_date'] ?? date('Y-m-d'), 'attr') ?>">
                    </div>
                    <div class="form-group">
                        <label for="opening-file"><?= esc(lang('OpeningBalances.csv_label')) ?></label>
                        <input id="opening-file" name="balances" type="file" accept=".csv,text/csv" required aria-describedby="opening-format">
                        <p id="opening-format"><code dir="ltr">customer_id,reference,amount,due_date</code></p>
                    </div>
                    <button type="submit" class="pw-btn"><?= esc(lang('OpeningBalances.preview')) ?></button>
                <?= form_close() ?>
            </details>
        <?php endif ?>
        <?php if (!$selected): ?>
            <script>
            $(function () {
                const search = $('#opening-customer-search');
                const customer = $('#opening-customer_id');
                const field = search[0];
                const selectMessage = <?= json_encode(lang('OpeningBalances.choose_customer'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
                search.on('input', () => { customer.val(''); field.setCustomValidity(selectMessage); });
                search.autocomplete({
                    source: <?= json_encode(site_url('customers/suggest'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                    minLength: 1,
                    focus: () => false,
                    select: (_event, ui) => {
                        search.val(ui.item.label);
                        customer.val(ui.item.value);
                        field.setCustomValidity('');
                        return false;
                    }
                });
                $('#opening-manual').on('submit', event => {
                    if (!customer.val()) {
                        event.preventDefault();
                        field.setCustomValidity(selectMessage);
                        field.reportValidity();
                    }
                });
            });
            </script>
        <?php endif ?>
    <?php endif ?>
</main>
<?= view('partial/footer') ?>
