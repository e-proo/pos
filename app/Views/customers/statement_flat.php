<?php
use App\Libraries\CustomerStatementFlat as Flat;
$l = static fn ($key) => esc(Flat::label($key));
$size = Flat::PAGE_SIZE;
$tabOptions = !empty($splitWorkspace) ? ['tab'=>'purchases'] : [];
$count = count($flat['rows']);
$offset = ($page - 1) * $size;
$pageUrl = static fn ($target) => esc($statementUrl . '?' . http_build_query($periodOptions + $tabOptions + ['items' => 1, 'page' => $target, 'receipt_page' => $receiptPage] + $flatOptions) . '#statement-flat-items', 'attr');
$receiptCount = count($flat['collections']);
$receiptOffset = ($receiptPage - 1) * $size;
$receiptUrl = static fn ($target) => esc($statementUrl . '?' . http_build_query($periodOptions + ['items' => 1, 'page' => $page, 'receipt_page' => $target] + $flatOptions) . '#flat-collections-heading', 'attr');
?>
<?php if (!empty($splitWorkspace)): ?>
    <div class="account-balance-ribbon">
        <div><span><?= esc(lang('CustomerAccountWorkspace.period_balance')) ?><?php if ($currencyCode): ?> <bdi>(<?= esc($currencyCode) ?>)</bdi><?php endif ?></span><strong id="closing-balance"><bdi><?= $flatMoney($flat['summary'][array_key_last($flat['summary'])][1]) ?></bdi></strong></div>
        <a class="pw-btn pw-secondary" href="<?= esc($statementUrl . '?' . http_build_query($periodOptions + ['tab'=>'collections']), 'attr') ?>"><?= esc(lang('CustomerAccountWorkspace.collections')) ?></a>
    </div>
<?php endif ?>
<section id="statement-flat-items" class="pw-panel statement-flat" aria-labelledby="flat-items-heading">
    <h2 id="flat-items-heading"><?= $l('flat') ?></h2>
    <p class="statement-flat-note"><?= $l('note') ?></p>
    <form method="get" action="<?= esc($statementUrl, 'attr') ?>#statement-flat-items" class="statement-flat-tools print_hide">
        <?php foreach ($periodOptions + $tabOptions + ['items' => 1, 'layout' => 'table'] as $name => $value): ?>
            <input type="hidden" name="<?= esc($name, 'attr') ?>" value="<?= esc($value, 'attr') ?>">
        <?php endforeach ?>
        <label class="statement-flat-search"><?= $l('search') ?>
            <input class="form-control" name="q" value="<?= esc($search, 'attr') ?>" maxlength="100" type="search">
        </label>
        <details class="statement-flat-options">
            <summary class="pw-btn pw-secondary"><?= $l('columns') ?> · <?= count($columns) ?></summary>
            <div class="statement-flat-options-body">
                <fieldset>
                    <legend><?= $l('columns') ?></legend>
                    <input type="hidden" name="columns[]" value="product">
                    <label><input type="checkbox" checked disabled> <?= $l('product') ?></label>
                    <?php foreach (array_diff(Flat::FIELDS, ['product']) as $key): ?>
                        <label><input type="checkbox" name="columns[]" value="<?= esc($key, 'attr') ?>"<?= isset($columns[$key]) ? ' checked' : '' ?>> <?= $l($key) ?></label>
                    <?php endforeach ?>
                </fieldset>
                <div class="statement-flat-sort">
                    <label><?= $l('sort') ?><select class="form-control" name="sort">
                        <?php foreach (Flat::FIELDS as $key): ?>
                            <option value="<?= esc($key, 'attr') ?>"<?= $key === $sort ? ' selected' : '' ?>><?= $l($key) ?></option>
                        <?php endforeach ?>
                    </select></label>
                    <label><?= $l('direction') ?><select class="form-control" name="direction">
                        <?php foreach (['asc','desc'] as $key): ?><option value="<?= $key ?>"<?= $key === $direction ? ' selected' : '' ?>><?= $l($key) ?></option><?php endforeach ?>
                    </select></label>
                </div>
            </div>
        </details>
        <button class="pw-btn" type="submit"><?= $l('filter') ?></button>
    </form>
    <p class="statement-flat-note"><?= $l('filter_note') ?></p>
    <div class="table-wrap">
        <table class="table table-striped statement-table statement-flat-table" role="table" aria-label="<?= $l('flat') ?>">
            <thead role="rowgroup"><tr role="row"><?php foreach ($columns as $title): ?><th role="columnheader" scope="col"><?= esc($title) ?></th><?php endforeach ?></tr></thead>
            <tbody role="rowgroup">
            <?php foreach (array_slice($flat['rows'], $offset, $size) as $row): ?>
                <tr role="row">
                    <?php foreach ($columns as $field => $title): ?>
                        <td role="cell" data-field="<?= esc($field, 'attr') ?>" class="<?= $field === 'product' ? 'reference' : (in_array($field, Flat::NUMERIC, true) ? 'numeric' : '') ?>">
                            <span class="movement-label" aria-hidden="true"><?= esc($title) ?></span>
                            <?php if ($field === 'invoice'): ?>
                                <a href="<?= esc(site_url('sales/receipt/' . $row['_sale_id']), 'attr') ?>"><bdi><?= esc($row[$field]) ?></bdi></a>
                            <?php else: ?><bdi><?= $row[$field] === null ? '—' : (in_array($field, Flat::NUMERIC, true) && $field !== 'quantity' ? $flatMoney($row[$field]) : esc($row[$field])) ?></bdi><?php endif ?>
                        </td>
                    <?php endforeach ?>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </div>
    <?php if (!$count): ?><p class="notice"><?= $l('no_rows') ?></p><?php endif ?>
    <nav class="statement-flat-pages print_hide" aria-label="<?= esc(lang('CustomerActivity.page'), 'attr') ?>">
        <span><?= $l('showing') ?> <bdi><?= $count ? $offset + 1 : 0 ?>–<?= min($offset + $size, $count) ?></bdi> <?= $l('of') ?> <?= $count ?></span>
        <div class="pw-actions">
            <?php if ($page > 1): ?><a class="pw-btn pw-secondary" href="<?= $pageUrl($page-1) ?>"><?= esc(lang('CustomerActivity.previous')) ?></a><?php endif ?>
            <?php if ($offset + $size < $count): ?><a class="pw-btn pw-secondary" href="<?= $pageUrl($page+1) ?>"><?= esc(lang('CustomerActivity.next')) ?></a><?php endif ?>
        </div>
    </nav>
</section>
<?php if (empty($splitWorkspace)): ?>
<section class="pw-panel statement-flat" aria-labelledby="flat-collections-heading">
    <h2 id="flat-collections-heading"><?= $l('collections') ?></h2>
    <?php if (!$flat['collections']): ?><p class="notice"><?= esc(lang('CustomerActivity.empty')) ?></p>
    <?php else: ?>
    <div class="table-wrap"><table class="table table-striped statement-table" role="table" aria-label="<?= $l('collections') ?>">
        <thead role="rowgroup"><tr role="row"><?php foreach ($flat['collectionColumns'] as $title): ?><th role="columnheader" scope="col"><?= esc($title) ?></th><?php endforeach ?></tr></thead>
        <tbody role="rowgroup">
        <?php foreach (array_slice($flat['collections'], $receiptOffset, $size) as $row): ?><tr role="row">
            <?php foreach ($row as $i => $value): ?><td role="cell" class="<?= $i === 3 ? 'numeric' : '' ?>"><span class="movement-label" aria-hidden="true"><?= esc($flat['collectionColumns'][$i]) ?></span><bdi><?= $i === 3 ? $flatMoney($value) : esc($value) ?></bdi></td><?php endforeach ?>
        </tr><?php endforeach ?>
        </tbody>
    </table></div>
    <nav class="statement-flat-pages print_hide" aria-label="<?= esc(lang('CustomerActivity.page'), 'attr') ?>">
        <span><?= $l('showing') ?> <bdi><?= $receiptOffset + 1 ?>–<?= min($receiptOffset + $size, $receiptCount) ?></bdi> <?= $l('of') ?> <?= $receiptCount ?></span>
        <div class="pw-actions">
            <?php if ($receiptPage > 1): ?><a class="pw-btn pw-secondary" href="<?= $receiptUrl($receiptPage-1) ?>"><?= esc(lang('CustomerActivity.previous')) ?></a><?php endif ?>
            <?php if ($receiptOffset + $size < $receiptCount): ?><a class="pw-btn pw-secondary" href="<?= $receiptUrl($receiptPage+1) ?>"><?= esc(lang('CustomerActivity.next')) ?></a><?php endif ?>
        </div>
    </nav>
    <?php endif ?>
</section>
<section class="pw-panel statement-flat" aria-labelledby="flat-summary-heading">
    <h2 id="flat-summary-heading"><?= $l('summary') ?><?php if ($currencyCode !== ''): ?> <bdi>(<?= esc($currencyCode) ?>)</bdi><?php endif ?></h2>
    <p class="statement-flat-note"><?= $l('whole_period') ?></p>
    <dl class="summary statement-totals">
        <?php foreach ($flat['summary'] as $i => [$label, $amount]): ?>
            <div class="<?= $i === count($flat['summary']) - 1 ? 'statement-closing' : '' ?>"><dt><?= esc($label) ?></dt><dd<?= $i === 0 ? ' id="opening-balance"' : ($i === count($flat['summary']) - 1 ? ' id="closing-balance"' : '') ?>><bdi><?= $amount === null ? '—' : $flatMoney($amount) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>
</section>

<?php endif ?>
