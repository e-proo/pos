<?php
use App\Libraries\CustomerStatementExport;

$columns = CustomerStatementExport::columns();
?>
<section class="statement-items">
    <h2><?= esc(lang('AccountPayment.purchases')) ?></h2>
    <p><?= esc(lang('AccountPayment.note')) ?></p>
    <?php foreach ($purchases as $document): ?>
        <?php $info = CustomerStatementExport::document($document); ?>
        <article class="pw-panel statement-document" data-document="<?= (int) $document['id'] ?>">
            <header>
                <h3><?= esc($info['title']) ?> <bdi><?= esc($info['reference']) ?></bdi></h3>
                <bdi><?= esc($document['occurred_at']) ?></bdi>
                <?php if ($info['original'] !== ''): ?><bdi><?= esc($info['original']) ?></bdi><?php endif ?>
            </header>
            <div class="table-wrap"><table class="table table-striped statement-table" role="table" aria-label="<?= esc($info['title'] . ' ' . $info['reference'], 'attr') ?>">
                <thead role="rowgroup"><tr role="row">
                    <?php foreach ($columns as $title): ?><th role="columnheader" scope="col"><?= esc($title) ?></th><?php endforeach ?>
                </tr></thead>
                <tbody role="rowgroup">
                <?php foreach ($document['lines'] as $line): ?>
                    <tr role="row">
                        <?php foreach ($columns as $field => $title): ?>
                            <td role="cell" class="<?= $field === 'product' ? 'reference' : 'value' ?>">
                                <span class="movement-label" aria-hidden="true"><?= esc($title) ?></span>
                                <bdi><?= esc($line[$field]) ?></bdi>
                            </td>
                        <?php endforeach ?>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table></div>
            <dl class="summary">
                <?php foreach ($info['summary'] as $key => $amount): ?>
                    <div><dt><?= esc(lang('AccountPayment.' . $key)) ?></dt>
                        <dd><bdi><?= $amount === null ? '—' : $money($amount) ?></bdi></dd>
                    </div>
                <?php endforeach ?>
            </dl>
        </article>
    <?php endforeach ?>
</section>
