<?php
$review = $return_review ?? null;
?>
<section class="panel panel-default" aria-labelledby="linked-return-title">
    <div class="panel-body">
        <h3 id="linked-return-title" class="h4"><?= esc(lang('LinkedReturn.heading')) ?></h3>
        <?php if ($review === null): ?>
            <p class="text-danger" role="alert"><?= esc(lang('LinkedReturn.unsupported')) ?></p>
        <?php else: ?>
            <?= form_hidden('return_review', $review['review']) ?>
            <?= form_hidden('return_request_key', $return_request_key ?? '') ?>
            <p class="text-muted"><?= esc(lang('LinkedReturn.original')) ?> <bdi>POS <?= (int)$review['original_sale_id'] ?></bdi></p>
            <dl class="pos-linked-return-sums" data-return-credit="<?= esc($review['debt_amount'], 'attr') ?>" data-return-refund="<?= esc($review['refund_amount'], 'attr') ?>" data-return-remaining="<?= esc($review['remaining_after'], 'attr') ?>">
                <dt><?= esc(lang('CustomerActivity.return_total')) ?></dt><dd><bdi><?= esc(to_currency($review['amount'])) ?></bdi></dd>
                <dt><?= esc(lang('LinkedReturn.credit')) ?></dt><dd><bdi><?= esc(to_currency($review['debt_amount'])) ?></bdi></dd>
                <dt><?= esc(lang('LinkedReturn.remaining')) ?></dt><dd><bdi><?= esc(to_currency($review['remaining_after'])) ?></bdi></dd>
                <dt><strong><?= esc(lang('LinkedReturn.refund')) ?></strong></dt><dd><strong><bdi><?= esc(to_currency($review['refund_amount'])) ?></bdi></strong></dd>
            </dl>
            <?php if (bccomp($review['refund_amount'], '0', 2) > 0): ?>
                <div class="form-group">
                    <label for="return-channel"><?= esc(lang('LinkedReturn.channel')) ?></label>
                    <select name="return_channel" id="return-channel" class="form-control" required>
                        <option value=""><?= esc(lang('LinkedReturn.choose')) ?></option>
                        <option value="cash"><?= esc(lang('Sales.cash')) ?></option>
                        <?php if ($checkout_bank_enabled): ?><option value="bank"><?= esc(lang('SalesCheckout.bank_transfer')) ?></option><?php endif; ?>
                    </select>
                </div>
                <?php if ($checkout_bank_enabled): ?>
                    <div class="form-group" id="return-reference-field">
                        <label for="return-reference"><?= esc(lang('LinkedReturn.reference')) ?> (<?= esc(lang('SalesCheckout.bank_transfer')) ?>)</label>
                        <input id="return-reference" name="return_reference" class="form-control" maxlength="40" autocomplete="off">
                    </div>
                <?php endif; ?>
                <label class="checkbox-inline pos-linked-return-confirm">
                    <input type="checkbox" name="return_confirmed" value="1" required> <?= esc(lang('LinkedReturn.confirm')) ?>
                </label>
            <?php else: ?>
                <p class="text-success"><?= esc(lang('LinkedReturn.debt_only')) ?></p>
            <?php endif; ?>
            <button type="button" class="btn btn-success btn-block" id="finish_sale_button"><?= esc(lang('LinkedReturn.finalize')) ?></button>
        <?php endif; ?>
    </div>
</section>
