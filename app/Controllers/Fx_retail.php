<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\FinancialPrint;
use App\Libraries\GridDocument;
use App\Models\Stock_location;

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
        if(!$this->allowed())return $this->response->setStatusCode(403);
        if(GridDocument::requested()){
            $model=model(FxRetail::class);$tab=$this->tab();$t=static fn($key)=>lang('FxRetail.'.$key);
            if($tab==='sources'){
                $rows=$model->sources(0,GridDocument::LIMIT+1);
                $payload=array_map(static fn($row)=>[$row['name'].' · #'.$row['item_id'].' '.($row['pack_name']??''),$row['item_number']?:'—',$row['currency_code'],
                    FinancialPrint::money($row['unit_price'],config('OSPOS')->settings).' YER'],$rows);
                return GridDocument::respond($this->response,$t('sources'),[lang('Items.name'),lang('Items.item_number'),$t('currency'),$t('price')],$payload,[3]);
            }
            if($tab==='attention'){
                $rows=$model->attentionExport(array_keys(model(Stock_location::class)->get_allowed_locations('receivings')),GridDocument::LIMIT+1);
                return GridDocument::respond(
                    $this->response,
                    $t('tracking_review'),
                    [lang('Items.name'), $t('reference'), $t('attention_reason')],
                    array_map(static fn ($row) => [$row['name'], $row['invoice_reference'] . ' · ' . $row['currency_code'], $t($row['reason'])], $rows),
                );
            }
            if($tab==='history'){
                return GridDocument::respond($this->response,$t('history'),[$t('batch'),lang('Common.date')],
                    array_map(static fn($row)=>[$t('batch').' #'.$row['batch_id'],$row['recorded_at'].' UTC'],$model->recent(GridDocument::LIMIT+1)));
            }
            return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('invalid')]);
        }
        return $this->page();
    }

    public function getBatch(int $id): string|ResponseInterface
    {
        if (!$this->allowed()) {
            return $this->response->setStatusCode(403);
        }
        try {
            $batch = model(FxRetail::class)->batch($id);
            if ($this->request->getGet('format') === 'pdf-data') {
                try {
                    return $this->response->setHeader('Cache-Control','private, no-store')->setJSON(FinancialPrint::fxBatch(config('OSPOS')->settings,$batch));
                } catch (\OverflowException) {
                    return $this->response->setStatusCode(422)->setJSON(['error'=>FinancialPrint::label('limit')]);
                }
            }
            return $this->page(batch: $batch);
        } catch (DomainException) {
            return $this->response->setStatusCode(404);
        }
    }

    public function postSource(): string|ResponseInterface
    {
        return $this->write(function (FxRetail $model): string|ResponseInterface {
            $invoiceLine   = $this->request->getPost('invoice_line_id');
            $lineId        = $invoiceLine === null || $invoiceLine === '' ? null : $this->positive($invoiceLine);
            $itemId        = $this->positive($this->field('item_id'));
            $kind          = $this->field('kind');
            $preview       = $this->request->getPost('preview_after_source') === '1';
            $pendingReview = $this->request->getPost('attention_review') === '1';
            if ($preview && ($lineId === null || $kind === 'manual')) {
                throw new InvalidArgumentException('invalid');
            }
            $model->source(
                $itemId,
                $this->field('currency'),
                $this->field('cost'),
                $this->field('reference'),
                $kind,
                $this->field('margin'),
                $this->actor(),
                $lineId,
                $pendingReview,
            );

            return $preview ? $this->review($model, [$itemId]) : $this->success(tab: $this->tab());
        }, sourceForm: true);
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
        return $this->page(preview: $this->savePreview($model->preview($ids), $ids), tab: 'proposals');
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

    private function tab(): string
    {
        $tab = $this->request->getPost('tab') ?? $this->request->getGet('tab');
        if (in_array($tab, ['proposals', 'attention', 'sources', 'history'], true)) {
            return $tab;
        }
        if ($this->request->getGet('after') !== null) {
            return 'sources';
        }
        return $this->request->getGet('attention_after') === null ? 'proposals' : 'attention';
    }

    private function page(?string $error = null, ?array $preview = null, ?array $batch = null, ?string $tab = null, bool $sourceForm = false): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $model = model(FxRetail::class);
        $after = max(0, (int)$this->request->getGet('after', FILTER_SANITIZE_NUMBER_INT));
        $tab = $batch !== null ? 'history' : ($tab ?? $this->tab());
        $lookup = $sourceForm ? $this->request->getPost('source_q') : $this->request->getGet('q');
        $lookup = is_string($lookup) ? mb_substr(trim($lookup), 0, 80) : '';
        $items = $lookup === '' ? [] : db_connect()->table('items')
            ->select('item_id,name,item_number,pack_name,qty_per_pack')->where('deleted', 0)->groupStart()->like('name', $lookup)
            ->orLike('item_number', $lookup)->groupEnd()->orderBy('name')->get(20)->getResultArray();
        $item            = filter_var($sourceForm ? $this->request->getPost('source_item') : $this->request->getGet('item'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $line            = filter_var($sourceForm ? $this->request->getPost('source_line') : $this->request->getGet('line'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $attentionReview = null;
        if ($tab === 'attention' && ($item || $line)) {
            $attentionReview = $item && $line ? $model->attentionReview($item, $line) : null;
            if ($attentionReview === null) {
                $error ??= 'review_unavailable';
                $item       = $line = false;
                $sourceForm = false;
                $lookup     = '';
                $items      = [];
            }
        }
        if ($item && $line) {
            $items = db_connect()->table('items')->select('item_id,name,item_number,pack_name,qty_per_pack')
                ->where('deleted', 0)->where('item_id', $item)->get()->getResultArray();
        }
        $invoiceChoices = $items === [] ? [] : $model->invoiceChoices($items, $item && $line ? $line : null);
        $linked         = $attentionReview !== null || ($item && $line && $invoiceChoices !== []);
        $policy = $linked ? db_connect()->table('fx_retail_sources')->select('margin_kind,margin_target')
            ->where('item_id', $item)->get()->getRowArray() : null;
        $sources = $tab === 'sources' ? $model->sources($after) : [];
        $queueAfter = max(0, (int) $this->request->getGet('queue_after', FILTER_SANITIZE_NUMBER_INT));
        $attentionAfter = max(0, (int) $this->request->getGet('attention_after', FILTER_SANITIZE_NUMBER_INT));
        $currency = $this->request->getGet('currency');
        $currency = in_array($currency, ['SAR', 'USD'], true) ? $currency : null;
        $showQueue = $tab === 'proposals' && $preview === null;
        $queueNext = null;
        if ($showQueue) {
            [$automatic, $queueNext] = $model->proposalPage($currency, $queueAfter);
            if ($automatic !== null && $automatic['lines'] !== []) {
                $preview = $this->savePreview($automatic, $automatic['ids']);
            }
        }
        [$attention, $attentionNext] = $tab === 'attention' ? $model->attention($attentionAfter) : [[], null];
        $sourceInput = [];
        if ($sourceForm) {
            foreach (['item_id', 'invoice_line_id', 'currency', 'cost', 'reference', 'kind', 'margin'] as $field) {
                $value = $this->request->getPost($field);
                if (is_string($value)) {
                    $sourceInput[$field] = mb_substr($value, 0, 160);
                }
            }
        }
        return view('receivings/fx_retail', [
            'tab' => $tab, 'openSource' => $sourceForm || $lookup !== '' || ($item && $line),
            'sourceInput' => $sourceInput, 'linkedItem' => $linked ? $item : null,
            'paged' => $after > 0, 'sources' => array_slice($sources, 0, 50), 'items' => $items,
            'next' => isset($sources[50]) ? $sources[49]['item_id'] : null, 'lookup' => $lookup,
            'invoiceChoices' => $invoiceChoices, 'linkedInvoiceLine' => $linked ? $line : null,
            'linkedMarginKind' => $linked ? (($policy['margin_kind'] ?? 'manual') === 'manual' ? 'fixed' : $policy['margin_kind']) : 'manual',
            'linkedMargin' => $linked && ($policy['margin_kind'] ?? 'manual') !== 'manual' ? $policy['margin_target'] : '',
            'recent' => $tab === 'history' && $batch === null ? $model->recent() : [], 'preview' => $preview, 'batch' => $batch,
            'showQueue' => $showQueue, 'queueCurrency' => $currency, 'queueNext' => $queueNext,
            'attention'        => $attention, 'attentionNext' => $attentionNext, 'attentionAfter' => $attentionAfter,
            'attentionReview'  => $attentionReview,
            'batch_key' => bin2hex(random_bytes(24)), 'saved' => $this->session->getFlashdata('retail_saved'), 'error' => $error,
        ]);
    }

    private function write(callable $operation, bool $sourceForm = false): string|ResponseInterface
    {
        if (!$this->allowed()) {
            return $this->response->setStatusCode(403);
        }
        try {
            return $operation(model(FxRetail::class));
        } catch (InvalidArgumentException|DomainException $error) {
            $this->response->setStatusCode($error instanceof DomainException ? 409 : 422);
            return $this->page($error->getMessage(), sourceForm: $sourceForm);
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

    private function success(?int $batch = null, string $tab = 'proposals'): ResponseInterface
    {
        $this->session->setFlashdata('retail_saved', true);
        $path = $batch !== null ? 'fx-retail/batch/' . $batch : 'fx-retail';
        $query = $batch === null && $tab !== 'proposals' ? '?tab=' . $tab : '';
        return redirect()->to(site_url($path) . $query)->setStatusCode(303);
    }
}
