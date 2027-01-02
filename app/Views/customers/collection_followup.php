<?= view('partial/header') ?>
<?php $workspaceNav = env('POS_MODERN_UI', 'on') !== 'off'; ?>
<?php if ($workspaceNav): ?><?= view('partial/pos_workspace_styles') ?><?php endif ?>
<?php
$label = static fn (string $key): string => esc(lang('CollectionFollowup.' . $key));
$formPath = 'customers/collectionFollowup/' . $customerId;
$url = site_url($formPath);
$open = $current !== null && (int) $current['closed'] === 0;
$today = date('Y-m-d');
$formAction = ($submitted['action'] ?? '') === 'revise' && $open ? 'revise' : 'record';
$formRevision = $submitted['revision'] ?? ($current['revision'] ?? 0);
if (!is_string($formRevision) && !is_int($formRevision)) {
    $formRevision = $current['revision'] ?? 0;
}
$submittedValue = static function (string $key, string $fallback = '') use ($submitted): string {
    return is_string($submitted[$key] ?? null) ? $submitted[$key] : $fallback;
};
?>
<style>
    .collection-note { white-space: pre-wrap; overflow-wrap: anywhere; }
    .collection-panel { margin-top: 1em; }
    @media print { body { display: none !important; } }
</style>
<div class="collection-internal pos-credit customer-credit-workspace pos-section-page">
    <?php if (!$workspaceNav): ?>    <header class="pos-credit-hero"><div>
        <h2><?= $label('title') ?>: <bdi><?= esc($customerName) ?></bdi></h2>
        <p class="pos-credit-kicker"><?= $label('internal') ?></p>
    </div></header><?php endif ?>
    <?php if ($workspaceNav): ?><?= view('customers/workspace_nav', ['section' => 'followup', 'customerId' => $customerId, 'customerName' => $customerName, 'help' => lang('CollectionFollowup.internal')]) ?><?php endif ?>
    <p class="pos-credit-actions">
        <a class="btn btn-default" href="<?= esc(site_url('customers/collectionQueue'), 'attr') ?>"><?= $label('queue') ?></a>
        <?php if (!$workspaceNav): ?>
            <a class="btn btn-default" href="<?= esc(site_url('customers/statement/' . $customerId), 'attr') ?>"><?= esc(lang('Receivables.statement')) ?></a>
        <?php endif ?>
    </p>
    <?php if ($error !== ''): ?>
        <p class="alert alert-danger" role="alert"><?= $label($error) ?></p>
    <?php endif ?>

    <?php if ($current !== null): ?>
        <div class="well collection-panel">
            <strong><?= $label($open ? 'open' : 'closed') ?></strong>
            <dl class="pos-credit-detail">
                <dt><?= $label('last_contact') ?></dt><dd><bdi><?= esc($current['contact_at']) ?></bdi></dd>
                <dt><?= $label('outcome') ?></dt><dd><?= $label('outcome_' . $current['outcome']) ?></dd>
                <dt><?= $label('next_on') ?></dt>
                <dd>
                    <bdi><?= esc($open ? ($current['next_on'] ?? '—') : '—') ?></bdi>
                    <?php if ($open && $current['next_on'] !== null && $current['next_on'] <= $today): ?>
                        <span class="label label-warning"><?= $label($current['next_on'] < $today ? 'overdue' : 'today') ?></span>
                    <?php endif ?>
                </dd>
            </dl>
        </div>
    <?php endif ?>

    <?php if ($canWrite): ?>
        <?php foreach ($open ? ['record', 'revise', 'close'] : ['record'] as $action): ?>
            <?php $isSubmitted = ($submitted['action'] ?? null) === $action; ?>
            <details class="panel panel-default collection-panel" <?= $action === $formAction || $isSubmitted ? 'open' : '' ?>>
                <summary class="panel-heading"><?= $label($action) ?></summary>
                <div class="panel-body">
                    <?= form_open($formPath, ['class' => 'collection-event-form', 'id' => 'collection-' . $action]) ?>
                    <?= form_hidden('action', $action) ?>
                    <?= form_hidden('revision', (string) ($isSubmitted ? $formRevision : ($current['revision'] ?? 0))) ?>
                    <?php if ($action !== 'close'): ?>
                        <?php
                        $initial = $action === 'revise' ? $current : [];
                        $field = static fn (string $key): string => $isSubmitted
                            ? $submittedValue($key, (string) ($initial[$key] ?? ''))
                            : (string) ($initial[$key] ?? '');
                        ?>
                        <div class="row">
                            <?php foreach (['channel' => $channels, 'outcome' => $outcomes] as $name => $options): ?>
                                <div class="form-group col-sm-6">
                                    <label for="<?= esc($action . '-' . $name, 'attr') ?>"><?= $label($name) ?></label>
                                    <select required class="form-control" name="<?= esc($name, 'attr') ?>" id="<?= esc($action . '-' . $name, 'attr') ?>">
                                        <?php foreach ($options as $option): ?>
                                            <option value="<?= esc($option, 'attr') ?>" <?= $field($name) === $option ? 'selected' : '' ?>>
                                                <?= $label($name . '_' . $option) ?>
                                            </option>
                                        <?php endforeach ?>
                                    </select>
                                </div>
                            <?php endforeach ?>
                        </div>
                        <div class="form-group">
                            <label for="<?= esc($action, 'attr') ?>-note"><?= $label('note') ?></label>
                            <textarea maxlength="1000" rows="3" class="form-control" id="<?= esc($action, 'attr') ?>-note" name="note"><?= esc($field('note')) ?></textarea>
                        </div>
                        <div class="row">
                            <?php foreach (['next_on', 'promise_on', 'promise_amount'] as $name): ?>
                                <div class="form-group col-sm-4">
                                    <label for="<?= esc($action . '-' . $name, 'attr') ?>"><?= $label($name) ?></label>
                                    <input class="form-control" id="<?= esc($action . '-' . $name, 'attr') ?>" name="<?= esc($name, 'attr') ?>"
                                           type="<?= $name === 'promise_amount' ? 'text' : 'date' ?>" value="<?= esc($field($name), 'attr') ?>"
                                           <?= $name === 'promise_amount' ? 'inputmode="decimal" maxlength="16" placeholder="250.00"' :
                                               ($action === 'record' ? 'min="' . esc($today, 'attr') . '"' : '') ?>>
                                    <?php if ($workspaceNav && $name === 'next_on'): ?>
                                        <div class="credit-quick">
                                            <?php foreach ([1 => 'tomorrow', 7 => 'next_week'] as $days => $shortcut): ?>
                                                <button type="button" class="btn btn-default" data-next-date="<?= date('Y-m-d', strtotime("+$days days")) ?>"><?= esc(lang('CustomerExperience.' . $shortcut)) ?></button>
                                            <?php endforeach ?>
                                        </div>
                                    <?php endif ?>
                                </div>
                            <?php endforeach ?>
                        </div>
                    <?php endif ?>
                    <?php if ($action !== 'record'): ?>
                        <div class="form-group">
                            <label for="<?= esc($action, 'attr') ?>-reason"><?= $label('reason') ?></label>
                            <input required maxlength="250" class="form-control" name="reason" id="<?= esc($action, 'attr') ?>-reason"
                                   value="<?= esc($isSubmitted ? $submittedValue('reason') : '', 'attr') ?>">
                        </div>
                    <?php endif ?>
                    <button type="submit" class="btn <?= $action === 'close' ? 'btn-default' : 'btn-primary' ?>"><?= $label($action) ?></button>
                    <?= form_close() ?>
                </div>
            </details>
        <?php endforeach ?>
    <?php endif ?>

    <h3><?= $label('history') ?></h3>
    <?php if ($events === []): ?><p><?= $label('empty_history') ?></p><?php endif ?>
    <?php foreach ($events as $event): ?>
        <?php $snapshot = json_decode($event['snapshot'], true, flags: JSON_THROW_ON_ERROR); ?>
        <article class="panel panel-default" data-revision="<?= (int) $event['revision'] ?>">
            <div class="panel-heading">
                <strong><?= $label($event['event_type']) ?></strong>
                · <bdi><?= esc($event['changed_at']) ?></bdi> · <bdi><?= esc($event['actor_name']) ?></bdi>
            </div>
            <div class="panel-body">
                <?php if ($event['reason'] !== ''): ?>
                    <p><?= $label('reason') ?>: <bdi class="collection-note"><?= esc($event['reason']) ?></bdi></p>
                <?php endif ?>
                <?php if ($event['event_type'] !== 'close'): ?>
                    <p><?= $label('channel_' . $snapshot['channel']) ?> · <?= $label('outcome_' . $snapshot['outcome']) ?></p>
                    <?php if ($snapshot['note'] !== ''): ?>
                        <p class="collection-note"><?= esc($snapshot['note']) ?></p>
                    <?php endif ?>
                    <p>
                        <?= $label('next_on') ?>: <bdi><?= esc($snapshot['next_on'] ?? '—') ?></bdi> ·
                        <?= $label('promise_on') ?>: <bdi><?= esc($snapshot['promise_on'] ?? '—') ?></bdi> ·
                        <?= $label('promise_amount') ?>:
                        <bdi><?= $snapshot['promise_amount'] === null ? '—' : esc($snapshot['promise_amount']) ?></bdi>
                    </p>
                <?php endif ?>
            </div>
        </article>
    <?php endforeach ?>
    <nav aria-label="<?= esc(lang('CollectionFollowup.history'), 'attr') ?>">
        <?php if ($page > 1): ?>
            <a class="btn btn-default" href="<?= esc($url . '?page=' . ($events === [] ? 1 : $page - 1), 'attr') ?>"><?= esc(lang('ReceivableAging.previous')) ?></a>
        <?php endif ?>
        <?php if ($hasNext): ?>
            <a class="btn btn-default" href="<?= esc($url . '?page=' . ($page + 1), 'attr') ?>"><?= esc(lang('ReceivableAging.next')) ?></a>
        <?php endif ?>
    </nav>
</div>
<?php if ($workspaceNav && $canWrite): ?>
    <script>
        document.querySelectorAll('[data-next-date]').forEach(button => {
            button.addEventListener('click', () => {
                const next = button.form.elements.next_on;
                next.value = button.dataset.nextDate;
                next.focus();
            });
        });
    </script>
<?php endif ?>
<?= view('partial/footer') ?>
