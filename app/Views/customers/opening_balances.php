<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<section class="pos-credit customer-credit-workspace">
    <h2><?= esc(lang('OpeningBalances.title')) ?></h2>
    <p><?= esc(lang('OpeningBalances.help')) ?></p>
    <?php if (!empty($customerName) && !empty($values['customer_id'] ?? $customer ?? '')): ?>
        <?= view('customers/flow_back', ['customerId' => (int) ($values['customer_id'] ?? $customer)]) ?>
    <?php else: ?>
        <p><a class="btn btn-default" href="<?= esc(site_url('customers/receivables'), 'attr') ?>"><?= esc(lang('ReceivableAging.title')) ?></a></p>
    <?php endif ?>
    <?php if (isset($error)): ?>
        <p class="alert alert-danger" role="alert"><?= esc($error) ?> <?= !empty($line) ? esc(lang('OpeningBalances.line')) . ' ' . (int)$line : '' ?></p>
    <?php endif ?>
    <?php if (isset($approved)): ?>
        <p class="alert alert-success" role="status"><?= esc(lang('OpeningBalances.approved')) ?>
            <bdi><?= esc($key) ?></bdi> · <bdi><?= esc(to_currency($approved['total'])) ?></bdi></p>
        <a href="<?= esc(site_url('opening-balances'), 'attr') ?>"><?= esc(lang('OpeningBalances.title')) ?></a>
    <?php elseif (isset($preview)): ?>
        <div class="table-responsive">
            <table data-pos-grid="local" class="table table-striped">
                <thead><tr>
                    <?php foreach (['customer', 'reference', 'amount', 'effective', 'due'] as $label): ?>
                        <th scope="col"><?= esc(lang('OpeningBalances.' . $label)) ?></th>
                    <?php endforeach ?>
                </tr></thead>
                <tbody>
                <?php foreach ($preview['rows'] as $row): ?>
                    <tr>
                        <td><?= (int)$row['customer_id'] ?> · <?= esc($row['name']) ?></td>
                        <td><bdi><?= esc($row['source_ref']) ?></bdi></td>
                        <td><bdi><?= esc(to_currency($row['original_due'])) ?></bdi></td>
                        <td><bdi><?= esc(substr($row['opened_at'], 0, 10)) ?></bdi></td>
                        <td><bdi><?= esc($row['due_date'] ?? lang('ReceivableAging.undated')) ?></bdi></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
        <p><strong><?= esc(lang('OpeningBalances.total')) ?>:</strong> <bdi><?= esc(to_currency($preview['total'])) ?></bdi></p>
        <?= form_open('opening-balances/approve') ?>
        <input type="hidden" name="key" value="<?= esc($key, 'attr') ?>">
        <p><label class="opening-review"><input type="checkbox" name="confirmed" value="yes" required> <?= esc(lang('OpeningBalances.check')) ?></label></p>
        <button type="submit" class="btn btn-primary"><?= esc(lang('OpeningBalances.approve')) ?></button>
        <a class="btn btn-default" href="<?= esc(site_url('opening-balances'), 'attr') ?>"><?= esc(lang('Common.cancel')) ?></a>
        <?= form_close() ?>
    <?php else: ?>
        <?= form_open_multipart('opening-balances/preview', ['class' => 'pos-credit-entry']) ?>
        <?php foreach ([
            'effective_date' => ['effective', 'date', $values['effective_date'] ?? date('Y-m-d'), 'required'],
            'customer_id' => ['customer', 'text', $values['customer_id'] ?? $customer ?? '', 'inputmode="numeric" maxlength="10"'],
            'source_ref' => ['reference', 'text', $values['source_ref'] ?? '', 'maxlength="80" aria-describedby="opening-ref-help"'],
            'amount' => ['amount', 'text', $values['amount'] ?? '', 'inputmode="decimal" maxlength="16"'],
            'due_date' => ['due', 'date', $values['due_date'] ?? '', ''],
        ] as $name => [$label, $type, $value, $attrs]): ?>
            <?php if ($name === 'customer_id'): ?>
                <div class="form-group">
                    <label for="opening-customer-search"><?= esc(lang('CustomerExperience.find_customer')) ?></label>
                    <input class="form-control" id="opening-customer-search" type="search" maxlength="100"
                           value="<?= esc($customerName ?? '', 'attr') ?>" autocomplete="off">
                </div>
            <?php endif ?>
            <div class="form-group">
                <label for="opening-<?= esc($name, 'attr') ?>"><?= esc(lang('OpeningBalances.' . $label)) ?></label>
                <input class="form-control" id="opening-<?= esc($name, 'attr') ?>" name="<?= esc($name, 'attr') ?>"
                       type="<?= esc($type, 'attr') ?>" value="<?= esc($value, 'attr') ?>" <?= $attrs ?>>
                <?php if ($name === 'source_ref'): ?>
                    <p id="opening-ref-help" class="help-block"><?= esc(lang('OpeningBalances.reference_help')) ?></p>
                <?php endif ?>
            </div>
        <?php endforeach ?>
        <details class="opening-upload">
            <summary><?= esc(lang('OpeningBalances.csv_label')) ?></summary>
            <p><?= esc(lang('OpeningBalances.csv')) ?></p>
            <input id="opening-file" name="balances" aria-label="<?= esc(lang('OpeningBalances.csv_label'), 'attr') ?>" type="file" accept=".csv,text/csv" aria-describedby="opening-format">
            <p id="opening-format"><code dir="ltr">customer_id,reference,amount,due_date</code></p>
        </details>
        <button type="submit" class="btn btn-primary"><?= esc(lang('OpeningBalances.preview')) ?></button>
        <?= form_close() ?>
        <script>
        $(function () {
            const search = $('#opening-customer-search');
            const customer = $('#opening-customer_id');
            search.on('input', () => customer.val(''));
            customer.on('input', () => search.val(''));
            const upload = document.getElementById('opening-file');
            const manual = search.closest('form').find('input.form-control:not(#opening-effective_date)');
            upload.addEventListener('change', () => {
                manual.prop('disabled', upload.files.length > 0);
            });
            upload.closest('details').addEventListener('toggle', event => {
                if (!event.target.open) {
                    upload.value = '';
                    manual.prop('disabled', false);
                }
            });
            search.autocomplete({
                source: <?= json_encode(site_url('customers/suggest'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                minLength: 2,
                focus: () => false,
                select: (_event, ui) => {
                    search.val(ui.item.label);
                    customer.val(ui.item.value);
                    return false;
                }
            });
        });
        </script>
    <?php endif ?>
</section>
<?= view('partial/footer') ?>
