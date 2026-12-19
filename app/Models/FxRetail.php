<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\FxRetailMath;
use App\Libraries\PurchaseFx;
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

    public function source(int $id, string $currency, string $cost, string $reference, string $kind, string $margin, int $actor, ?int $lineId = null): void
    {
        if (!in_array($kind, ['manual', 'fixed', 'percentage'], true) || ($kind === 'manual' && $lineId !== null)) {
            throw new InvalidArgumentException('invalid');
        }
        $margin = $kind === 'manual' ? '0.00000000' : FxRetailMath::decimal($margin);

        $this->atomic(function () use ($id, $currency, $cost, $reference, $kind, $margin, $actor, $lineId): void {
            $this->settings(true);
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
                $perSellingUnit = bcdiv(
                    bcmul($document['original_line_total'], $item['qty_per_pack'], 12), $document['base_quantity'], 12
                );
                $cost = bcadd($perSellingUnit, '0.000000005', 8);
            }

            PurchaseFx::currency($currency);
            $reference = trim($reference);
            $cost = $kind === 'manual' ? '0.00000000' : FxRetailMath::decimal($cost);
            if ($kind !== 'manual' && (bccomp($cost, '0', 8) <= 0 || preg_match('/\A[^\p{C}]{1,160}\z/uD', $reference) !== 1)) {
                throw new InvalidArgumentException('invalid');
            }
            $table = $this->db->table('fx_retail_sources');
            $prior = $table->getWhere(['item_id' => $id])->getRowArray();
            $record = [
                'currency_code' => $kind === 'manual' ? 'YER' : $currency,
                'source_cost' => $cost, 'source_reference' => $kind === 'manual' ? '' : $reference,
                'source_invoice_line_id' => $lineId,
                'source_unit_label' => (string)$item['pack_name'], 'source_unit_qty' => (string)$item['qty_per_pack'],
                'margin_kind' => $kind, 'margin_target' => $margin, 'actor_id' => $actor,
                'revision' => (int)($prior['revision'] ?? 0) + 1, 'changed_at' => gmdate('Y-m-d H:i:s'),
            ];
            $this->write($prior === null ? $table->insert($record + ['item_id' => $id]) : $table->where('item_id', $id)->update($record));
        });
    }

    public function sources(int $after = 0): array
    {
        return $this->db->table('fx_retail_sources AS s')->select('s.*,i.name,i.item_number,i.pack_name,i.qty_per_pack,i.unit_price')
            ->join('items AS i', 'i.item_id = s.item_id')->where('s.item_id >', $after)->where('i.deleted', 0)
            ->orderBy('s.item_id')->get(51)->getResultArray();
    }

    public function recent(): array
    {
        return $this->db->table($this->table)
            ->select('batch_id, actor_id, recorded_at, reverses_batch_id,reason')
            ->orderBy('batch_id', 'DESC')->get(20)->getResultArray();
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
                if ($line['status'] !== 'ready' || !in_array($choice, ['safe', 'nearest'], true)
                    || ($choice === 'nearest' && !$line['calculation']['nearest_eligible'])) {
                    throw new DomainException('below_target');
                }
                $new = bcadd($line['calculation'][$choice], '0', 2);
                if (bccomp($new, $line['old_price'], 2) === 0) {
                    continue;
                }
                $this->updatePrice($id, $new);
                $changes[] = $line + ['selection' => $choice, 'new_price' => $new,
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
        $candidates = array_filter($cart, static fn(array $line): bool => empty($line['fx_skip_catalog']));
        if ($candidates === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn(array $line): int => (int)$line['item_id'], $candidates)));
        sort($ids, SORT_NUMERIC);
        $macros = implode(',', array_fill(0, count($ids), '?'));
        $table = $db->prefixTable('items');
        $catalog = array_column($db->query(
            "SELECT item_id,unit_price,fx_retail_revision,fx_retail_managed FROM `$table`
             WHERE item_id IN ($macros) ORDER BY item_id" . ($lock ? ' FOR UPDATE' : ''), $ids
        )->getResultArray(), null, 'item_id');
        $changed = [];
        foreach ($candidates as $index => $line) {
            $item = $catalog[$line['item_id']] ?? null;
            if ($item === null || !(bool)$item['fx_retail_managed']) {
                continue;
            }
            $baseline = $line['fx_catalog_price'] ?? (string)$line['price'];
            $version = $line['fx_catalog_revision'] ?? null;
            if (bccomp((string)$baseline, $item['unit_price'], 2) !== 0
                || ($version !== null && (int)$version !== (int)$item['fx_retail_revision'])) {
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
            $line = ['item_id' => $id, 'name' => $item['name'] ?? '#' . $id, 'sku' => $item['item_number'] ?? null,
                'unit' => $item['pack_name'] ?? null, 'unit_qty' => $item['qty_per_pack'] ?? null, 'old_price' => $item['unit_price'] ?? '0.00',
                'catalog_revision' => (int)($item['fx_retail_revision'] ?? 0), 'source' => $source];
            $rate = $rates[$source['currency_code'] ?? 'YER'] ?? null;
            $line['status'] = match (true) {
                !$this->eligible($item) => 'excluded',
                $source === null => 'missing_source',
                array_key_exists($id, $documents) && $documents[$id] === null => 'invoice_unavailable',
                $source['margin_kind'] === 'manual' || $source['currency_code'] === 'YER' => 'unchanged',
                $source['source_unit_label'] !== (string)$item['pack_name']
                    || bccomp($source['source_unit_qty'], (string)$item['qty_per_pack'], 3) !== 0 => 'source_unit_changed',
                $rate === null => 'missing_rate',
                default => 'ready',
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

        return $invoice !== null && $invoice['status'] === 'posted' ? $line + $invoice : null;
    }

    private function item(int $id, bool $lock): ?array
    {
        $table = $this->db->prefixTable('items');
        return $this->db->query("SELECT item_id,name,item_number,pack_name,qty_per_pack,unit_price,item_type,stock_type,deleted,fx_retail_revision
            FROM `$table` WHERE item_id = ?" . ($lock ? ' FOR UPDATE' : ''), [$id])->getRowArray();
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
