<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\FxRetailMath;
use App\Libraries\ItemUnitMath;
use App\Libraries\PurchaseFx;
use App\Libraries\PurchaseInvoiceInput;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Model;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class FxRetail extends Model
{
    protected $table = 'fx_retail_batches';
    protected $primaryKey = 'batch_id';

    // Reserved source marker for an owner-entered replacement cost on the item card.
    private const ITEM_CARD_REFERENCE = 'Item card';

    public function settings(bool $lock = false): array
    {
        $table = $this->db->prefixTable('fx_retail_settings');
        return $this->db->query("SELECT * FROM `$table` WHERE setting_id = 1" . ($lock ? ' FOR UPDATE' : ''))->getRowArray();
    }

    public function configure(int $step, bool $enabled): void
    {
        if (!in_array($step, [10, 100], true)) {
            throw new InvalidArgumentException('invalid');
        }

        $this->atomic(function () use ($step, $enabled): void {
            $prior = $this->settings(true);
            if ($step !== (int)$prior['rounding_step'] || $enabled !== (bool)$prior['enabled']) {
                $this->write($this->db->table('fx_retail_settings')->where('setting_id', 1)->update([
                    'rounding_step' => $step, 'enabled' => (int)$enabled, 'revision' => (int)$prior['revision'] + 1,
                ]));
            }
        });
    }

    public function source(int $id, string $currency, string $cost, string $reference, string $kind, string $margin, int $actor, ?int $lineId = null, bool $pendingReview = false): void
    {
        if (!in_array($kind, ['manual', 'fixed', 'percentage'], true) || ($kind === 'manual' && $lineId !== null)) {
            throw new InvalidArgumentException('invalid');
        }
        $margin = $kind === 'manual' ? '0.00000000' : FxRetailMath::decimal($margin);

        $this->atomic(function () use ($id, $currency, $cost, $reference, $kind, $margin, $actor, $lineId, $pendingReview): void {
            $this->settings(true);
            if ($pendingReview && ($lineId === null || !$this->db->table('fx_retail_attention')
                ->where(['item_id' => $id, 'line_id' => $lineId])->countAllResults())) {
                throw new DomainException('review_unavailable');
            }
            $document = $lineId === null ? null : $this->documentLine($lineId, $id, true);
            if ($lineId !== null && $document === null) {
                throw new DomainException('invoice_unavailable');
            }
            $item = $this->item($id, true);
            if (!$this->eligible($item)) {
                throw new DomainException('excluded');
            }

            if ($document !== null) {
                $currency = $document['currency_code'];
                $reference = '#' . $document['invoice_id'] . ' / ' . $document['invoice_reference'];
                // One selling unit may represent multiple base units from the purchase invoice.
                $cost = self::sellingCost($document['original_line_total'], $document['base_quantity'], $item['qty_per_pack']);
            }

            PurchaseFx::currency($currency);
            $reference = trim($reference);
            $cost = $kind === 'manual' ? '0.00000000' : FxRetailMath::decimal($cost);
            if ($kind !== 'manual' && (bccomp($cost, '0', 8) <= 0 || $reference === self::ITEM_CARD_REFERENCE || preg_match('/\A[^\p{C}]{1,160}\z/uD', $reference) !== 1)) {
                throw new InvalidArgumentException('invalid');
            }
            $table = $this->db->table('fx_retail_sources');
            $prior = $table->getWhere(['item_id' => $id])->getRowArray();
            $record = [
                'currency_code' => $kind === 'manual' ? 'YER' : $currency,
                'source_cost' => $cost, 'source_reference' => $kind === 'manual' ? '' : $reference,
                'source_invoice_line_id' => $lineId,
                'source_unit_label'      => self::sourceUnitLabel($item), 'source_unit_qty' => (string) $item['qty_per_pack'],
                'margin_kind' => $kind, 'margin_target' => $margin, 'actor_id' => $actor,
                'revision' => (int)($prior['revision'] ?? 0) + 1, 'changed_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->write($prior === null ? $table->insert($record + ['item_id' => $id]) : $table->where('item_id', $id)->update($record));
            $this->write($this->db->table('fx_retail_attention')->where('item_id', $id)->delete());
        });
    }

    /**
     * Item-level display references only; no rate lookup, purchase document
     * metadata, catalogue writes, or historical sales changes.
     */
    public function saleDisplayData(array $ids): array
    {
        return $this->originalCostDisplayData($ids, false);
    }

    /**
     * The recorded purchase reference remains useful for inventory estimates
     * even when the next retail price requires review. The same unit/document
     * validation still applies and sales display is deliberately unchanged.
     */
    public function inventoryDisplayData(array $ids): array
    {
        return $this->originalCostDisplayData($ids, true);
    }

    private function originalCostDisplayData(array $ids, bool $allowPending): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $items = array_column($this->db->table('items')
            ->select('item_id,cost_price,pack_name,qty_per_pack,low_sell_item_id,item_type,stock_type')
            ->where('deleted', 0)->whereIn('item_id', $ids)->get()->getResultArray(), null, 'item_id');
        if ($items === [] || !$this->db->tableExists('fx_retail_sources')
                          || !$this->db->tableExists('fx_retail_attention')
                          || !$this->db->tableExists('purchase_currency_invoice_lines')
                          || !$this->db->tableExists('quick_invoice_line_reversals')) {
            return $items;
        }

        if ($this->db->tableExists('pos_item_unit_profiles')) {
            foreach ($this->db->table('pos_item_unit_profiles')->select('item_id,base_code')->whereIn('item_id', array_keys($items))->get()->getResultArray() as $profile) {
                $items[$profile['item_id']]['base_code'] = $profile['base_code'];
            }
        }
        $sources = $this->db->table('fx_retail_sources s')
            ->select('s.*,a.item_id AS pending_item,l.invoice_id,l.item_id AS anchor_item,h.status AS document_status,h.currency_code AS document_currency,qr.invoice_line_id AS reversed_anchor')
            ->join('fx_retail_attention a', 'a.item_id = s.item_id', 'left')
            ->join('purchase_currency_invoice_lines l', 'l.line_id = s.source_invoice_line_id', 'left')
            ->join('purchase_currency_invoices h', 'h.invoice_id = l.invoice_id', 'left')
            ->join('quick_invoice_line_reversals qr', 'qr.invoice_line_id = l.quick_invoice_line_id', 'left')
            ->whereIn('s.item_id', array_keys($items))->get()->getResultArray();

        // Reconcile aggregate invoice sources against active original-currency lines.
        // This rejects an anchor that was voided/reversed or whose other invoice
        // lines changed, without exposing any purchase invoice metadata.
        $invoiceIds = array_values(array_unique(array_filter(array_column($sources, 'invoice_id'))));
        $aggregates = [];
        if ($invoiceIds !== []) {
            $lines = $this->db->table('purchase_currency_invoice_lines l')
                ->select('l.invoice_id,l.item_id')->selectSum('l.base_quantity', 'base_quantity')
                ->selectSum('l.original_line_total', 'original_line_total')
                ->join('quick_invoice_line_reversals qr', 'qr.invoice_line_id = l.quick_invoice_line_id', 'left')
                ->whereIn('l.invoice_id', $invoiceIds)->whereIn('l.item_id', array_keys($items))
                ->where('qr.invoice_line_id', null)->groupBy(['l.invoice_id', 'l.item_id'])->get()->getResultArray();

            foreach ($lines as $line) {
                $aggregates[$line['invoice_id'] . ':' . $line['item_id']] = $line;
            }
        }

        foreach ($sources as $source) {
            $id   = (int) $source['item_id'];
            $item = $items[$id];
            // Legacy linked multi-packs and changed source units cannot be safely
            // inferred as equivalent. Use the existing accounting cost instead.
            if ((!$allowPending && $source['pending_item'] !== null) || $source['margin_kind'] === 'manual'
                                                                     || !in_array($source['currency_code'], ['YER', 'SAR', 'USD'], true)
                                                                     || $source['source_reference'] === '' || bccomp($source['source_cost'], '0', 8) <= 0
                                                                     || (int) $item['item_type'] !== ITEM || (int) $item['stock_type'] !== HAS_STOCK
                                                                     || bccomp($item['qty_per_pack'], '1', 3) !== 0
                                                                     || !in_array((int) $item['low_sell_item_id'], [0, $id], true)
                                                                     || !self::compatibleSourceUnit($source, $item)) {
                continue;
            }
            if ($source['source_invoice_line_id'] !== null) {
                $aggregate = $aggregates[$source['invoice_id'] . ':' . $id] ?? null;
                if ($source['document_status'] !== 'posted' || $source['document_currency'] !== $source['currency_code']
                                                            || (int) $source['anchor_item'] !== $id || $source['reversed_anchor'] !== null
                                                            || $aggregate === null || bccomp($aggregate['base_quantity'], '0', 3) <= 0
                                                            || bccomp(self::sellingCost($aggregate['original_line_total'], $aggregate['base_quantity'], $source['source_unit_qty']), $source['source_cost'], 8) !== 0) {
                    continue;
                }
            }
            $items[$id]['original_currency'] = $source['currency_code'];
            $items[$id]['original_cost']     = $source['source_cost'];
            $items[$id]['original_unit_qty'] = $source['source_unit_qty'];
        }

        return $items;
    }

    /**
     * Use the same source row as the existing repricing queue, never a second item price.
     * Non-card sources (including invoice anchors and manual policies) stay read-only here.
     */
    public function itemCardSource(int $id): ?array
    {
        $source = $this->db->table('fx_retail_sources')->getWhere(['item_id' => $id])->getRowArray();
        if ($source !== null) {
            $source['item_card'] = $source['source_invoice_line_id'] === null
                && $source['source_reference'] === self::ITEM_CARD_REFERENCE
                && $source['margin_kind'] === 'fixed'
                && in_array($source['currency_code'], ['SAR', 'USD'], true);
        }

        return $source;
    }

    /**
     * Called inside Items' existing transaction with pricing settings locked before the item write.
     * The revision check prevents an item form from replacing a source approved since it loaded.
     */
    public function saveItemCardSource(int $id, string $currency, string $cost, int $revision, int $actor): void
    {
        if (!in_array($currency, ['SAR', 'USD'], true)) {
            throw new InvalidArgumentException('invalid');
        }
        $cost = FxRetailMath::decimal($cost);
        if (bccomp($cost, '0', 8) <= 0) {
            throw new InvalidArgumentException('invalid');
        }
        $prior = $this->itemCardSource($id);
        if ($prior !== null && !$prior['item_card']) {
            throw new DomainException('item_source_locked');
        }
        if ($revision !== (int) ($prior['revision'] ?? 0)) {
            throw new DomainException('item_source_stale');
        }
        $item = $this->item($id, true);
        if (!$this->eligible($item) || bccomp((string) $item['qty_per_pack'], '0', 3) <= 0) {
            throw new DomainException('excluded');
        }
        if ($prior !== null && $prior['currency_code'] === $currency && bccomp($prior['source_cost'], $cost, 8) === 0) {
            return; // An ordinary item edit does not re-infer the margin or approve a different selling pack.
        }

        // The card uses a replacement cost for one selling unit; catalog costs are per base unit.
        $catalogCost = (string) $item['cost_price'];
        $retail = (string) $item['unit_price'];
        if (bccomp($catalogCost, '0', 4) < 0 || bccomp($retail, '0', 4) < 0) {
            throw new InvalidArgumentException('invalid');
        }
        $unitCost = bcmul($catalogCost, (string) $item['qty_per_pack'], 8);
        $margin = bcsub($retail, $unitCost, 8);
        $margin = FxRetailMath::decimal(bccomp($margin, '0', 8) < 0 ? '0' : $margin);

        $record = [
            'currency_code' => $currency, 'source_cost' => $cost, 'source_reference' => self::ITEM_CARD_REFERENCE,
            'source_invoice_line_id' => null, 'source_unit_label' => self::sourceUnitLabel($item),
            'source_unit_qty' => (string) $item['qty_per_pack'], 'margin_kind' => 'fixed', 'margin_target' => $margin,
            'actor_id' => $actor, 'revision' => $revision + 1, 'changed_at' => gmdate('Y-m-d H:i:s'),
        ];
        $table = $this->db->table('fx_retail_sources');
        $this->write($prior === null ? $table->insert($record + ['item_id' => $id]) : $table->where('item_id', $id)->update($record));
        $this->write($this->db->table('fx_retail_attention')->where('item_id', $id)->delete());
    }

    /**
     * Runs in the seller's existing invoice transaction after posting, with the pricing settings row locked first.
     * Tracks each item once per invoice; never publishes a price or re-infers an existing margin.
     */
    public function trackPostedInvoice(int $invoiceId, int $actor, array $previousCosts = []): void
    {
        $header = $this->db->table('purchase_currency_invoices')->getWhere(['invoice_id' => $invoiceId, 'status' => 'posted'])->getRowArray();
        if ($header === null) {
            return;
        }
        $groups = [];
        $invoiceLines = $this->db->table('purchase_currency_invoice_lines l')
            ->select('l.*')
            ->join('quick_invoice_line_reversals qr', 'qr.invoice_line_id = l.quick_invoice_line_id', 'left')
            ->where('l.invoice_id', $invoiceId)->where('qr.invoice_line_id', null)
            ->orderBy('l.item_id')->orderBy('l.line_id')->get()->getResultArray();
        foreach ($invoiceLines as $line) {
            $groups[(int) $line['item_id']][] = $line;
        }
        foreach ($groups as $id => $lines) {
            $item = $this->item($id, true);
            if (!$this->eligible($item) || bccomp($item['qty_per_pack'], '0', 3) <= 0) {
                continue;
            }
            $source = $this->db->table('fx_retail_sources')->getWhere(['item_id' => $id])->getRowArray();
            $prior = $this->invoiceAnchor($source['source_invoice_line_id'] ?? null);
            $currency = $header['currency_code'];
            if ($prior !== null && [$header['invoice_date'], $invoiceId] <= [$prior['invoice_date'], (int) $prior['invoice_id']]) {
                continue;
            }
            if ($currency === 'YER' && ($source === null || $source['currency_code'] === 'YER')) {
                continue;
            }

            $lineId = (int) $lines[0]['line_id'];
            $reason = match (true) {
                $source !== null && $source['margin_kind'] === 'manual' => 'tracking_manual',
                $source !== null && ($prior === null || (int) $header['supplier_id'] !== (int) $prior['supplier_id']
                    || $currency !== $source['currency_code']) => 'tracking_source',
                $source !== null && !self::compatibleSourceUnit($source, $item)                 => 'source_unit_changed',
                default                                                                         => null,
            };

            $kind = $source['margin_kind'] ?? 'fixed';
            $margin = $source['margin_target'] ?? null;
            if ($reason === null && $margin === null) {
                // Ordinary receipts preserve the prior base-unit catalogue cost, even if weighted cost was updated.
                // Quick receiving does not update that catalogue cost when an invoice is linked.
                $previousCost = $previousCosts[$id] ?? $item['cost_price'];
                $priorSellingCost = bcmul($previousCost, $item['qty_per_pack'], 8);
                $margin = bcsub($item['unit_price'], $priorSellingCost, 8);
                if (bccomp($priorSellingCost, '0', 8) <= 0 || bccomp($item['unit_price'], '0', 2) <= 0 || bccomp($margin, '0', 8) < 0) {
                    $reason = 'tracking_margin';
                }
            }
            $quantity = '0.000';
            $total = '0.0000';
            foreach ($lines as $line) {
                $quantity = bcadd($quantity, $line['base_quantity'], 3);
                $total = bcadd($total, $line['original_line_total'], 4);
            }
            $cost = bccomp($quantity, '0', 3) > 0 ? self::sellingCost($total, $quantity, $item['qty_per_pack']) : '0';
            if ($reason === null) {
                try {
                    $cost = FxRetailMath::decimal($cost);
                    $margin = FxRetailMath::decimal($margin);
                    if (bccomp($cost, '0', 8) <= 0) {
                        $reason = 'tracking_cost';
                    }
                } catch (InvalidArgumentException) {
                    $reason = 'tracking_cost';
                }
            }
            if ($reason !== null) {
                $existing = $this->db->table('fx_retail_attention')->getWhere(['item_id' => $id])->getRowArray();
                $pending = $this->invoiceAnchor($existing['line_id'] ?? null);
                if ($pending === null || [$header['invoice_date'], $invoiceId] >= [$pending['invoice_date'], (int) $pending['invoice_id']]) {
                    $this->write($this->db->table('fx_retail_attention')->upsert(['item_id' => $id, 'line_id' => $lineId, 'reason' => $reason]) !== false);
                }
                continue;
            }

            $this->write($this->db->table('fx_retail_sources')->upsert([
                'item_id' => $id, 'currency_code' => $currency, 'source_invoice_line_id' => $lineId,
                'source_cost' => $cost, 'source_reference' => '#' . $invoiceId . ' / ' . $header['invoice_reference'],
                'source_unit_label' => self::sourceUnitLabel($item), 'source_unit_qty' => $item['qty_per_pack'],
                'margin_kind' => $kind, 'margin_target' => $margin, 'actor_id' => $actor,
                'revision' => (int) ($source['revision'] ?? 0) + 1, 'changed_at' => gmdate('Y-m-d H:i:s'),
            ]) !== false);
        }
    }

    private function invoiceAnchor(mixed $lineId): ?array
    {
        return $lineId === null ? null : $this->db->table('purchase_currency_invoice_lines l')
            ->select('h.invoice_id,h.supplier_id,h.invoice_date')
            ->join('purchase_currency_invoices h', 'h.invoice_id = l.invoice_id')
            ->where('l.line_id', $lineId)->get()->getRowArray();
    }

    private static function sellingCost(string $total, string $quantity, string $pack): string
    {
        return bcadd(bcdiv(bcmul($total, $pack, 12), $quantity, 12), '0.000000005', 8);
    }

    public function attention(int $after): array
    {
        $rows = $this->db->table('fx_retail_attention a')
            ->select('a.*,i.name,l.location_id,h.invoice_reference,h.currency_code')
            ->join('items i', 'i.item_id = a.item_id')
            ->join('purchase_currency_invoice_lines l', 'l.line_id = a.line_id')
            ->join('purchase_currency_invoices h', 'h.invoice_id = l.invoice_id')
            ->where('i.deleted', 0)->where('h.status', 'posted')->where('a.item_id >', $after)
            ->orderBy('a.item_id')->get(51)->getResultArray();
        return [array_values(array_filter(array_slice($rows, 0, 50), static fn (array $row): bool =>
            model(Stock_location::class)->is_allowed_location((int) $row['location_id'], 'receivings'))),
            isset($rows[50]) ? (int) $rows[49]['item_id'] : null];
    }

    /**
     * Read the exact still-pending review, using the same invoice-line restrictions
     * and aggregate cost as saving a source. This does not select or publish a price.
     */
    public function attentionReview(int $itemId, int $lineId): ?array
    {
        $attention = $this->db->table('fx_retail_attention')
            ->getWhere(['item_id' => $itemId, 'line_id' => $lineId])->getRowArray();
        if ($attention === null) {
            return null;
        }
        $item = $this->item($itemId, false);
        if (!$this->eligible($item) || bccomp($item['qty_per_pack'], '0', 3) <= 0) {
            return null;
        }
        $document = $this->documentLine($lineId, $itemId, false);
        if ($document === null) {
            return null;
        }
        $cost = self::sellingCost($document['original_line_total'], $document['base_quantity'], $item['qty_per_pack']);

        try {
            $usable = bccomp(FxRetailMath::decimal($cost), '0', 8) > 0;
        } catch (InvalidArgumentException) {
            $usable = false;
        }

        return [
            'item'     => $item,
            'document' => $document,
            'cost'     => $cost,
            'usable'   => $usable,
            'reason'   => $attention['reason'],
            'source'   => $this->db->table('fx_retail_sources')->getWhere(['item_id' => $itemId])->getRowArray(),
        ];
    }

    public function attentionExport(array $locations,int $limit): array
    {
        if($locations===[])return [];
        return $this->db->table('fx_retail_attention a')->select('a.*,i.name,l.location_id,h.invoice_reference,h.currency_code')
            ->join('items i','i.item_id=a.item_id')->join('purchase_currency_invoice_lines l','l.line_id=a.line_id')
            ->join('purchase_currency_invoices h','h.invoice_id=l.invoice_id')
            ->where('i.deleted',0)->where('h.status','posted')->whereIn('l.location_id',$locations)
            ->orderBy('a.item_id')->get(min(5001,max(1,$limit)))->getResultArray();
    }

    public function proposalPage(?string $currency, int $after): array
    {
        $rows = $this->db->table('fx_retail_sources s')->select('s.item_id')
            ->join('items i', 'i.item_id = s.item_id')->where('i.deleted', 0)->where('s.item_id >', $after)
            ->whereIn('s.currency_code', $currency === null ? ['SAR', 'USD'] : [$currency])
            ->whereIn('s.margin_kind', ['fixed', 'percentage'])->orderBy('s.item_id')->get(51)->getResultArray();
        $ids = array_map('intval', array_column($rows, 'item_id'));
        $next = isset($ids[50]) ? $ids[49] : null;
        if ($ids === []) {
            return [null, $next];
        }

        $preview = $this->preview(array_slice($ids, 0, 50));
        $preview['ids'] = array_slice($ids, 0, 50);
        $preview['lines'] = array_values(array_filter($preview['lines'], static fn (array $row): bool =>
            $row['status'] !== 'ready' || bccomp($row['calculation']['safe'], $row['old_price'], 2) !== 0));
        return [$preview, $next];
    }

    public function sources(int $after = 0,int $limit=51): array
    {
        return $this->db->table('fx_retail_sources AS s')->select('s.*,i.name,i.item_number,i.pack_name,i.qty_per_pack,i.unit_price')
            ->join('items AS i', 'i.item_id = s.item_id')->where('s.item_id >', $after)->where('i.deleted', 0)
            ->orderBy('s.item_id')->get(min(5001,max(1,$limit)))->getResultArray();
    }

    public function recent(int $limit=20): array
    {
        return $this->db->table($this->table)
            ->select('batch_id, actor_id, recorded_at, reverses_batch_id,reason')
            ->orderBy('batch_id', 'DESC')->get(min(5001,max(1,$limit)))->getResultArray();
    }

    public function batch(int $id): array
    {
        $row = $this->db->table($this->table)->getWhere(['batch_id' => $id])->getRowArray();
        if ($row === null) {
            throw new DomainException('missing_batch');
        }
        $row['lines'] = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
        $row['reversed'] = $this->db->table($this->table)->where('reverses_batch_id', $id)->countAllResults() > 0;
        unset($row['payload'], $row['request_key'], $row['signature']);

        return $row;
    }

    /** @param list<int> $ids */
    public function preview(array $ids): array
    {
        return $this->build($this->ids($ids), $this->settings(), false);
    }

    /**
     * Rebuild and compare the authorized preview inside the same transaction that updates prices.
     * Hash is server generated; the controller must bind it to the signed-in owner's session.
     */
    public function approve(array $ids, array $choices, string $previewHash, string $key, int $actor): int
    {
        $ids = $this->ids($ids);
        $signature = $this->fingerprint([$actor, $ids, $choices, $previewHash]);
        return $this->atomic(function () use ($ids, $choices, $previewHash, $signature, $key, $actor): int {
            $settings = $this->settings(true);
            if (($retry = $this->retry($key, $signature)) !== null) {
                return $retry;
            }
            if (!(bool)$settings['enabled']) {
                throw new DomainException('disabled');
            }
            $preview = $this->build($ids, $settings, true);
            if (!hash_equals($previewHash, $preview['hash'])) {
                throw new DomainException('stale');
            }
            if (array_diff(array_keys($choices), $ids) !== []) {
                throw new InvalidArgumentException('invalid');
            }

            $changes = [];
            foreach ($preview['lines'] as $line) {
                $id = $line['item_id'];
                $choice = $choices[$id] ?? 'skip';
                if ($choice === 'skip') {
                    continue;
                }
                $custom = str_starts_with($choice, 'custom:');
                if ($line['status'] !== 'ready' || (!$custom && !in_array($choice, ['safe', 'nearest'], true))
                    || ($choice === 'nearest' && !$line['calculation']['nearest_eligible'])) {
                    throw new DomainException('below_target');
                }
                $new = $custom ? PurchaseInvoiceInput::amount(substr($choice, 7), 2, 13) : bcadd($line['calculation'][$choice], '0', 2);
                if (bccomp($new, '0', 2) <= 0) {
                    throw new InvalidArgumentException('invalid');
                }
                if (bccomp($new, $line['old_price'], 2) === 0) {
                    continue;
                }
                $this->updatePrice($id, $new);
                $changes[] = $line + ['selection' => $custom ? 'custom' : $choice, 'new_price' => $new,
                    'published_revision' => (int)$line['catalog_revision'] + 1, 'rounding_step' => $preview['step'],
                    'settings_revision' => (int)$settings['revision']];
            }
            if ($changes === []) {
                throw new DomainException('no_changes');
            }

            return $this->record($key, $signature, $actor, $changes);
        });
    }

    public function reverse(int $batchId, string $reason, string $key, int $actor): int
    {
        $reason = trim($reason);
        if (preg_match('/\A[^\p{C}]{2,160}\z/uD', $reason) !== 1) {
            throw new InvalidArgumentException('invalid');
        }
        $signature = $this->fingerprint([$actor, $batchId, $reason]);
        return $this->atomic(function () use ($batchId, $reason, $key, $actor, $signature): int {
            $this->settings(true);
            if (($retry = $this->retry($key, $signature)) !== null) {
                return $retry;
            }
            $batch = $this->batch($batchId);
            if ($batch['reversed'] || $batch['reverses_batch_id'] !== null) {
                throw new DomainException('stale');
            }
            $changes = [];
            foreach ($batch['lines'] as $line) {
                $item = $this->item((int)$line['item_id'], true);
                if (!$this->eligible($item) || (int)$item['fx_retail_revision'] !== (int)$line['published_revision']
                    || bccomp($item['unit_price'], $line['new_price'], 2) !== 0) {
                    throw new DomainException('stale');
                }
                $this->updatePrice((int)$line['item_id'], $line['old_price']);
                $changes[] = array_replace($line, [
                    'old_price' => $line['new_price'], 'new_price' => $line['old_price'],
                    'published_revision' => (int)$line['published_revision'] + 1, 'selection' => 'reverse',
                ]);
            }

            return $this->record($key, $signature, $actor, $changes, $batchId, $reason);
        });
    }

    // Apply the same catalog version fence in the sales transaction and in the cashier's review screen.
    public static function changedCatalogLines(BaseConnection $db, array $cart, bool $lock = false): array
    {
        $candidates = array_filter($cart, static fn (array $line): bool => empty($line['fx_skip_catalog']));
        if ($candidates === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn (array $line): int => (int) $line['item_id'], $candidates)));
        sort($ids, SORT_NUMERIC);
        $macros  = implode(',', array_fill(0, count($ids), '?'));
        $table   = $db->prefixTable('items');
        $catalog = array_column($db->query(
            "SELECT item_id,unit_price,fx_retail_revision,fx_retail_managed FROM `{$table}`
             WHERE item_id IN ({$macros}) ORDER BY item_id" . ($lock ? ' FOR UPDATE' : ''),
            $ids,
        )->getResultArray(), null, 'item_id');
        $changed = [];

        foreach ($candidates as $index => $line) {
            $item = $catalog[$line['item_id']] ?? null;
            if ($item === null || (!(bool) $item['fx_retail_managed'] && !isset($line['unit_snapshot']))) {
                continue;
            }
            $baseline = $line['fx_catalog_price'] ?? (string) $line['price'];
            $version  = $line['fx_catalog_revision'] ?? null;
            if (bccomp((string) $baseline, $item['unit_price'], 2) !== 0
                || ($version !== null && (int) $version !== (int) $item['fx_retail_revision'])) {
                if (isset($line['unit_snapshot'])) {
                    $item['base_catalog_price'] = $item['unit_price'];
                    $item['unit_price']         = ItemUnitMath::sellingPrice((string) $item['unit_price'], $line['unit_snapshot']);
                }
                $changed[$index] = $item;
            }
        }

        return $changed;
    }

    private function build(array $ids, array $settings, bool $lock): array
    {
        $step = (int)$settings['rounding_step'];
        $rates = [];
        // Pin today's latest effective row, including concurrent inserts (InnoDB next-key locking).
        $now = gmdate('Y-m-d H:i:s');
        $rateTable = $this->db->prefixTable('purchase_fx_rates');
        foreach (['SAR', 'USD'] as $currency) {
            $rates[$currency] = $this->db->query(
                "SELECT rate_id,currency_code,yer_per_unit,effective_at,source_reference
                 FROM `$rateTable` WHERE currency_code = ? AND effective_at <= ? AND recorded_at <= ?
                 ORDER BY effective_at DESC,rate_id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''), [$currency, $now, $now]
            )->getRowArray();
        }
        $sources = [];
        $documents = [];
        foreach ($ids as $id) {
            $sources[$id] = $this->db->table('fx_retail_sources')->getWhere(['item_id' => $id])->getRowArray();
            $docRef = $sources[$id]['source_invoice_line_id'] ?? null;
            if ($docRef !== null) {
                $documents[$id] = $this->documentLine((int)$docRef, $id, $lock);
            }
        }
        $lines = [];
        foreach ($ids as $id) {
            $item = $this->item($id, $lock);
            $source = $sources[$id];
            $line   = ['item_id'   => $id, 'name' => $item['name'] ?? '#' . $id, 'sku' => $item['item_number'] ?? null,
                'unit'             => $item['pack_name'] ?? null, 'unit_qty' => $item['qty_per_pack'] ?? null, 'old_price' => $item['unit_price'] ?? '0.00',
                'catalog_revision' => (int) ($item['fx_retail_revision'] ?? 0), 'source' => $source];
            $rate           = $rates[$source['currency_code'] ?? 'YER'] ?? null;
            $line['status'] = match (true) {
                !$this->eligible($item) => 'excluded',
                $source === null => 'missing_source',
                array_key_exists($id, $documents) && $documents[$id] === null => 'invoice_unavailable',
                $source['margin_kind'] === 'manual' || $source['currency_code'] === 'YER' => 'unchanged',
                !self::compatibleSourceUnit($source, $item)                               => 'source_unit_changed',
                $rate === null                                                            => 'missing_rate',
                default                                                                   => 'ready',
            };
            if ($line['status'] === 'ready') {
                $line['rate'] = $rate;
                if (isset($documents[$id])) {
                    $line['document'] = $documents[$id];
                }
                try {
                    $line['calculation'] = FxRetailMath::calculate($source['currency_code'], $source['source_cost'], $rate['yer_per_unit'],
                        $source['margin_kind'], $source['margin_target'], $step);
                } catch (InvalidArgumentException) {
                    $line['status'] = 'invalid';
                }
            }
            $lines[] = $line;
        }
        return ['step' => $step, 'lines' => $lines, 'enabled' => (bool)$settings['enabled'],
            'hash' => $this->fingerprint([$settings, $lines])];
    }

    public function invoiceChoices(array $items, ?int $lineId = null): array
    {
        if ($items === [] || !$this->db->tableExists('purchase_currency_invoice_lines')) {
            return [];
        }

        $builder = $this->db->table('purchase_currency_invoice_lines AS l')
            ->select('l.line_id,l.item_id,l.location_id,l.original_line_total,l.base_quantity,h.invoice_reference,h.currency_code')
            ->join('purchase_currency_invoices AS h', 'h.invoice_id = l.invoice_id')
            ->where('h.status', 'posted')->whereIn('l.item_id', array_column($items, 'item_id'))
            ->where('l.base_quantity >', 0);
        if ($lineId !== null) {
            $builder->where('l.line_id', $lineId);
        }
        $rows = $builder->limit(30)->orderBy('l.line_id', 'DESC')->get()->getResultArray();

        return array_filter($rows, static fn(array $row): bool =>
            model(Stock_location::class)->is_allowed_location((int)$row['location_id'], 'receivings'));
    }

    private function documentLine(int $lineId, int $itemId, bool $lock): ?array
    {
        if (!$this->db->tableExists('purchase_currency_invoice_lines')) {
            return null;
        }
        $line = $this->db->table('purchase_currency_invoice_lines')
            ->select('line_id,invoice_id,item_id,location_id,base_quantity,original_line_total')
            ->getWhere(['line_id' => $lineId, 'item_id' => $itemId])->getRowArray();
        if ($line === null || bccomp($line['base_quantity'], '0', 3) <= 0
            || !model(Stock_location::class)->is_allowed_location((int)$line['location_id'], 'receivings')) {
            return null;
        }
        $table = $this->db->prefixTable('purchase_currency_invoices');
        $invoice = $this->db->query("SELECT supplier_id,invoice_reference,invoice_date,currency_code,status FROM `$table` WHERE invoice_id = ?"
            . ($lock ? ' FOR UPDATE' : ''), [(int)$line['invoice_id']])->getRowArray();

        if ($invoice === null || $invoice['status'] !== 'posted') {
            return null;
        }
        $lines = $this->db->table('purchase_currency_invoice_lines l')
            ->select('l.line_id,l.location_id,l.base_quantity,l.original_line_total')
            ->join('quick_invoice_line_reversals qr', 'qr.invoice_line_id = l.quick_invoice_line_id', 'left')
            ->where('l.invoice_id', $line['invoice_id'])->where('l.item_id', $itemId)->where('qr.invoice_line_id', null)
            ->orderBy('l.line_id')->get()->getResultArray();
        $quantity = '0.000';
        $total = '0.0000';
        $active = false;
        foreach ($lines as $part) {
            if (!model(Stock_location::class)->is_allowed_location((int) $part['location_id'], 'receivings')) {
                return null;
            }
            $active = $active || (int) $part['line_id'] === $lineId;
            $quantity = bcadd($quantity, $part['base_quantity'], 3);
            $total = bcadd($total, $part['original_line_total'], 4);
        }
        return $active && bccomp($quantity, '0', 3) > 0
            ? array_replace($line + $invoice, ['base_quantity' => $quantity, 'original_line_total' => $total]) : null;
    }

    private static function sourceUnitLabel(array $item): string
    {
        return bccomp((string) $item['qty_per_pack'], '1', 3) === 0 && isset($item['base_code'])
            ? (string) $item['base_code'] : (string) $item['pack_name'];
    }

    private static function canonicalUnit(string $label): ?string
    {
        return match (mb_strtolower(trim($label))) {
            'piece', 'each', 'unit', 'pcs', 'pc', 'كل', 'حبة', 'حبه', 'قطعة', 'قطعه', 'وحدة', 'وحده' => 'piece',
            'kg', 'kilogram', 'kilograms', 'كيلو', 'كيلوغرام', 'كيلوجرام', 'كجم', 'كغ'               => 'kg',
            'litre', 'liter', 'litres', 'liters', 'لتر'                                              => 'litre',
            'metre', 'meter', 'metres', 'meters', 'متر'                                              => 'metre',
            default                                                                                  => null,
        };
    }

    private static function compatibleSourceUnit(array $source, array $item): bool
    {
        if (bccomp((string) $source['source_unit_qty'], (string) $item['qty_per_pack'], 3) !== 0) {
            return false;
        }

        $prior   = (string) $source['source_unit_label'];
        $current = self::sourceUnitLabel($item);
        if ($prior === $current) {
            return true;
        }
        // Only known aliases are equivalent. A new package does not change the
        // underlying selling measure; a real piece-to-kg change remains fenced.
        $canonical = self::canonicalUnit($prior);

        return bccomp((string) $item['qty_per_pack'], '1', 3) === 0
            && $canonical !== null && $canonical === self::canonicalUnit($current);
    }

    private function item(int $id, bool $lock): ?array
    {
        $table = $this->db->prefixTable('items');
        $item  = $this->db->query("SELECT item_id,name,item_number,pack_name,qty_per_pack,unit_price,cost_price,item_type,stock_type,deleted,fx_retail_revision
            FROM `{$table}` WHERE item_id = ?" . ($lock ? ' FOR UPDATE' : ''), [$id])->getRowArray();
        if ($item !== null && $this->db->tableExists('pos_item_unit_profiles')) {
            $profile = $this->db->table('pos_item_unit_profiles')->select('base_code')->where('item_id', $id)->get()->getRowArray();
            if ($profile !== null) {
                $item['base_code'] = $profile['base_code'];
            }
        }

        return $item;
    }

    private function eligible(?array $item): bool
    {
        if ($item === null || (bool)$item['deleted'] || (int)$item['item_type'] !== ITEM || (int)$item['stock_type'] !== HAS_STOCK) {
            return false;
        }
        return !$this->db->table('item_kit_items')->where('item_id', $item['item_id'])->countAllResults();
    }

    private function ids(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === [] || count($ids) > 50 || array_filter($ids, static fn($id): bool => !is_int($id) || $id < 1) !== []) {
            throw new InvalidArgumentException('invalid');
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function updatePrice(int $id, string $price): void
    {
        $profile = model(ItemUnitProfile::class)->forItem($id, true);
        if ($profile !== null) {
            try {
                ItemUnitProfile::validatePrices($profile, $price);
            } catch (DomainException) {
                throw new InvalidArgumentException('invalid');
            }
        }
        $this->write($this->db->table('items')->where('item_id', $id)->update(['unit_price' => $price, 'fx_retail_managed' => 1]));
    }

    private function retry(string $key, string $signature): ?int
    {
        if (!preg_match('/\A[0-9a-f]{48}\z/D', $key)) {
            throw new InvalidArgumentException('invalid');
        }
        $row = $this->db->table($this->table)->getWhere(['request_key' => hash('sha256', $key)])->getRowArray();
        if ($row === null) {
            return null;
        }
        if (!hash_equals($row['signature'], $signature)) {
            throw new DomainException('stale');
        }
        return (int)$row['batch_id'];
    }

    private function record(string $key, string $signature, int $actor, array $lines, ?int $reverses = null, ?string $reason = null): int
    {
        $this->write($this->db->table($this->table)->insert([
            'request_key' => hash('sha256', $key), 'signature' => $signature, 'actor_id' => $actor,
            'recorded_at' => gmdate('Y-m-d H:i:s'), 'payload' => json_encode($lines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'reverses_batch_id' => $reverses, 'reason' => $reason,
        ]));
        return (int)$this->db->insertID();
    }

    private function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function atomic(callable $operation): mixed
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('pricing_transaction_failed');
        }
        try {
            $result = $operation();
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('pricing_transaction_failed');
            }
            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    private function write(bool $success): void
    {
        if (!$success) {
            throw new RuntimeException('pricing_write_failed');
        }
    }
}
