<?php
// All IDs, localized labels and the authorized read-only PDF URL are supplied by the caller.
$part = static fn (string $name): string => esc($printId . '-' . $name, 'attr');
$label = static fn (string $name, string $context = 'html'): string => esc($labels[$name] ?? '', $context);
?>
<dialog id="<?= $part('dialog') ?>" class="pos-workspace pos-print-dialog print_hide"
        aria-labelledby="<?= $part('title') ?>"
        data-pos-print-dialog="<?= esc($renderer ?? 'generic', 'attr') ?>"
        data-launch="<?= esc($launchId, 'attr') ?>"
        data-url="<?= esc($pdfDataUrl, 'attr') ?>"
        data-error="<?= $label('error', 'attr') ?>"
        data-preparing="<?= $label('preparing', 'attr') ?>"
        data-ready="<?= $label('ready', 'attr') ?>">
    <form id="<?= $part('form') ?>">
        <h2 id="<?= $part('title') ?>"><?= $label('title') ?></h2>
        <?php if (!empty($choices)): ?>
            <p><?= $label('select') ?></p>
            <fieldset class="pos-print-choices" aria-label="<?= $label('select', 'attr') ?>">
                <?php foreach ($choices as $scope => $choice): ?>
                    <label><input name="scope" type="radio" value="<?= esc($scope, 'attr') ?>"
                        <?= $scope === $selectedScope ? 'checked' : '' ?>>
                        <span><?= esc($choice) ?></span></label>
                <?php endforeach ?>
            </fieldset>
        <?php endif ?>
        <p id="<?= $part('status') ?>" data-print-part="status" role="status" aria-live="polite"></p>
        <div class="pw-actions pos-print-buttons">
            <button type="submit" class="pw-btn" id="<?= $part('generate') ?>" data-print-part="generate"><?= $label('generate') ?></button>
            <?php if (!empty($allowExcel)): ?>
                <button type="button" class="pw-btn pw-secondary" data-print-part="excel">Excel</button>
            <?php endif ?>
            <button type="button" class="pw-btn pw-secondary" id="<?= $part('close') ?>" data-print-part="close"><?= $label('cancel') ?></button>
        </div>
        <div class="pw-actions pos-print-buttons" id="<?= $part('result') ?>" data-print-part="result" hidden>
            <a class="pw-btn" id="<?= $part('open') ?>" data-print-part="open" target="_blank" rel="noopener noreferrer"><?= $label('view') ?></a>
            <a class="pw-btn pw-secondary" id="<?= $part('download') ?>" data-print-part="download" download="<?= esc($filename, 'attr') ?>"><?= $label('download') ?></a>
        </div>
    </form>
</dialog>
