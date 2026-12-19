<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\FxRetail;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use InvalidArgumentException;

final class Fx_retail extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('receivings');
    }

    public function getIndex(): string|ResponseInterface
    {
        return $this->allowed() ? $this->page() : $this->response->setStatusCode(403);
    }

    public function getBatch(int $id): string|ResponseInterface
    {
        if (!$this->allowed()) {
            return $this->response->setStatusCode(403);
        }
        try {
            return $this->page(batch: model(FxRetail::class)->batch($id));
        } catch (DomainException) {
            return $this->response->setStatusCode(404);
        }
    }

    public function postSettings(): string|ResponseInterface
    {
        return $this->write(function (FxRetail $model): ResponseInterface {
            $state = $this->field('enabled');
            if (!in_array($state, ['0', '1'], true)) {
                throw new InvalidArgumentException('invalid');
            }
            $model->configure($this->positive($this->field('step')), $state === '1');
            return $this->success();
        });
    }

    public function postSource(): string|ResponseInterface
    {
        return $this->write(function (FxRetail $model): string|ResponseInterface {
            $invoiceLine = $this->request->getPost('invoice_line_id');
            $lineId = $invoiceLine === null || $invoiceLine === '' ? null : $this->positive($invoiceLine);
            $itemId = $this->positive($this->field('item_id'));
            $kind = $this->field('kind');
            $preview = $this->request->getPost('preview_after_source') === '1';
            if ($preview && ($lineId === null || $kind === 'manual')) {
                throw new InvalidArgumentException('invalid');
            }
            $model->source($itemId, $this->field('currency'), $this->field('cost'),
                $this->field('reference'), $kind, $this->field('margin'), $this->actor(), $lineId);
            return $preview ? $this->review($model, [$itemId]) : $this->success();
        });
    }

    public function postPreview(): string|ResponseInterface
    {
        return $this->write(function (FxRetail $model): string {
            $input = $this->request->getPost('items');
            if (!is_array($input) || count($input) > 50) {
                throw new InvalidArgumentException('invalid');
            }
            $ids = array_map(fn($id): int => $this->positive($id), $input);
            return $this->review($model, $ids);
        });
    }

    private function review(FxRetail $model, array $ids): string
    {
        return $this->page(preview: $this->savePreview($model->preview($ids), $ids));
    }

    private function savePreview(array $preview, array $ids): array
    {
        $key = bin2hex(random_bytes(24));
        $previews = $this->session->get('fx_retail_previews') ?? [];
        $previews[$key] = ['ids' => $ids, 'hash' => $preview['hash'], 'visible' => array_column($preview['lines'], 'item_id'), 'time' => time(), 'actor' => $this->actor()];
        $this->session->set('fx_retail_previews', array_slice($previews, -10, null, true));
        return $preview + ['key' => $key];
    }

    public function postApprove(): string|ResponseInterface
    {
        return $this->write(function (FxRetail $model): ResponseInterface {
            $key = $this->field('request_key');
            $saved = $this->session->get('fx_retail_previews')[$key] ?? null;
            if (!is_array($saved) || $saved['actor'] !== $this->actor() || $saved['time'] < time() - 900) {
                throw new DomainException('stale');
            }
            $choices = $this->request->getPost('choice');
            if (!is_array($choices) || count($choices) > 50
                || array_filter($choices, static fn($v): bool => !is_string($v)) !== []
                || array_diff(array_keys($choices), $saved['visible'] ?? []) !== []) {
                throw new InvalidArgumentException('invalid');
            }
            $custom = $this->request->getPost('custom_price');
            if ($custom !== null && (!is_array($custom) || count($custom) > 50)) {
                throw new InvalidArgumentException('invalid');
            }
            foreach ($choices as $id => &$choice) {
                if ($choice === 'custom' && is_string($custom[$id] ?? null) && strlen($custom[$id]) <= 32) {
                    $choice .= ':' . $custom[$id];
                } elseif (!in_array($choice, ['skip', 'safe', 'nearest'], true)) {
                    throw new InvalidArgumentException('invalid');
                }
            }
            unset($choice);
            ksort($choices, SORT_NUMERIC);
            return $this->success($model->approve($saved['ids'], $choices, $saved['hash'], $key, $this->actor()));
        });
    }

    public function postReverse(int $id): string|ResponseInterface
    {
        return $this->write(fn(FxRetail $model): ResponseInterface =>
            $this->success($model->reverse($id, $this->field('reason'), $this->field('request_key'), $this->actor())));
    }

    private function page(?string $error = null, ?array $preview = null, ?array $batch = null): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $model = model(FxRetail::class);
        $after = max(0, (int)$this->request->getGet('after', FILTER_SANITIZE_NUMBER_INT));
        $lookup = $this->request->getGet('q');
        $lookup = is_string($lookup) ? mb_substr(trim($lookup), 0, 80) : '';
        $items = $lookup === '' ? [] : db_connect()->table('items')
            ->select('item_id,name,item_number,pack_name,qty_per_pack')->where('deleted', 0)->groupStart()->like('name', $lookup)
            ->orLike('item_number', $lookup)->groupEnd()->orderBy('name')->get(20)->getResultArray();
        $item = filter_var($this->request->getGet('item'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $line = filter_var($this->request->getGet('line'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($item && $line) {
            $items = db_connect()->table('items')->select('item_id,name,item_number,pack_name,qty_per_pack')
                ->where('deleted', 0)->where('item_id', $item)->get()->getResultArray();
        }
        $invoiceChoices = $model->invoiceChoices($items, $item && $line ? $line : null);
        $linked = $item && $line && $invoiceChoices !== [];
        $policy = $linked ? db_connect()->table('fx_retail_sources')->select('margin_kind,margin_target')
            ->where('item_id', $item)->get()->getRowArray() : null;
        $sources = $model->sources($after);
        $queueAfter = max(0, (int) $this->request->getGet('queue_after', FILTER_SANITIZE_NUMBER_INT));
        $attentionAfter = max(0, (int) $this->request->getGet('attention_after', FILTER_SANITIZE_NUMBER_INT));
        $currency = $this->request->getGet('currency');
        $currency = in_array($currency, ['SAR', 'USD'], true) ? $currency : null;
        $showQueue = $batch === null && $preview === null && $lookup === '' && !$linked;
        $queueNext = null;
        if ($showQueue) {
            [$automatic, $queueNext] = $model->proposalPage($currency, $queueAfter);
            if ($automatic !== null && $automatic['lines'] !== []) {
                $preview = $this->savePreview($automatic, $automatic['ids']);
            }
        }
        [$attention, $attentionNext] = $showQueue ? $model->attention($attentionAfter) : [[], null];
        return view('receivings/fx_retail', [
            'settings' => $model->settings(), 'paged' => $after > 0, 'sources' => array_slice($sources, 0, 50), 'items' => $items,
            'next' => isset($sources[50]) ? $sources[49]['item_id'] : null, 'lookup' => $lookup,
            'invoiceChoices' => $invoiceChoices, 'linkedInvoiceLine' => $linked ? $line : null,
            'linkedMarginKind' => $linked ? (($policy['margin_kind'] ?? 'manual') === 'manual' ? 'fixed' : $policy['margin_kind']) : 'manual',
            'linkedMargin' => $linked && ($policy['margin_kind'] ?? 'manual') !== 'manual' ? $policy['margin_target'] : '',
            'recent' => $model->recent(), 'preview' => $preview, 'batch' => $batch,
            'showQueue' => $showQueue, 'queueCurrency' => $currency, 'queueNext' => $queueNext,
            'attention' => $attention, 'attentionNext' => $attentionNext,
            'batch_key' => bin2hex(random_bytes(24)), 'saved' => $this->session->getFlashdata('retail_saved'), 'error' => $error,
        ]);
    }

    private function write(callable $operation): string|ResponseInterface
    {
        if (!$this->allowed()) {
            return $this->response->setStatusCode(403);
        }
        try {
            return $operation(model(FxRetail::class));
        } catch (InvalidArgumentException|DomainException $error) {
            $this->response->setStatusCode($error instanceof DomainException ? 409 : 422);
            return $this->page($error->getMessage());
        }
    }

    private function allowed(): bool
    {
        return $this->employee->isAdmin($this->actor());
    }

    private function actor(): int
    {
        return (int)$this->session->get('person_id');
    }

    private function field(string $key): string
    {
        $value = $this->request->getPost($key);
        if (!is_string($value)) {
            throw new InvalidArgumentException('invalid');
        }
        return $value;
    }

    private function positive(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) || (float)$value > 2147483647) {
            throw new InvalidArgumentException('invalid');
        }
        return (int)$value;
    }

    private function success(?int $batch = null): ResponseInterface
    {
        $this->session->setFlashdata('retail_saved', true);
        return redirect()->to(site_url($batch === null ? 'fx-retail' : 'fx-retail/batch/' . $batch))->setStatusCode(303);
    }
}
