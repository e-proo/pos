<?php
use App\Libraries\CustomerStatementPrint;
$printLabel = static fn (string $key) => esc(CustomerStatementPrint::label($key));
?>
<dialog id="statement-pdf-dialog" class="pos-workspace statement-pdf-dialog print_hide"
        aria-labelledby="statement-pdf-title"
        data-url="<?= esc($pdfDataUrl, 'attr') ?>"
        data-error="<?= $printLabel('error') ?>"
        data-preparing="<?= $printLabel('preparing') ?>"
        data-ready="<?= $printLabel('ready') ?>">
    <form id="statement-pdf-form">
        <h2 id="statement-pdf-title"><?= $printLabel('title') ?></h2>
        <p><?= $printLabel('select') ?></p>
        <fieldset class="statement-pdf-choices">
            <?php foreach (!empty($reportScope) ? ['report', ...CustomerStatementPrint::SCOPES] : CustomerStatementPrint::SCOPES as $scope): ?>
                <label><input name="scope" type="radio" value="<?= esc($scope, 'attr') ?>"
                    <?= $scope === (!empty($reportScope) ? 'report' : ($itemized ? 'details' : 'ledger')) ? 'checked' : '' ?>>
                    <span><?= $scope === 'report' ? esc(lang('CustomerAccountWorkspace.report')) : $printLabel($scope) ?></span></label>
            <?php endforeach ?>
        </fieldset>
        <p id="statement-pdf-status" role="status" aria-live="polite"></p>
        <div class="pw-actions statement-pdf-buttons">
            <button type="submit" class="pw-btn" id="statement-pdf-generate"><?= $printLabel('generate') ?></button>
            <button type="button" class="pw-btn pw-secondary" id="statement-pdf-close"><?= $printLabel('cancel') ?></button>
        </div>
        <div class="pw-actions statement-pdf-buttons" id="statement-pdf-result" hidden>
            <a class="pw-btn" id="statement-pdf-open" target="_blank" rel="noopener noreferrer"><?= $printLabel('view') ?></a>
            <a class="pw-btn pw-secondary" id="statement-pdf-download" download="customer-statement.pdf"><?= $printLabel('download') ?></a>
        </div>
    </form>
</dialog>
