<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\PurchaseFx;
use App\Libraries\PurchaseInvoiceInput;
use CodeIgniter\Model;
use DateTimeImmutable;
use DomainException;
use RuntimeException;

class PurchaseCurrencyInvoice extends Model
{
    protected $table = 'purchase_currency_invoices';
    protected $primaryKey = 'invoice_id';

    public function forReceiving(int $receivingId): ?array
    {
        return $this->db->table($this->table)->where('receiving_id', $receivingId)->get()->getRowArray();
    }

    public function lines(int $invoiceId): array
    {
        return $this->db->table('purchase_currency_invoice_lines')->where('invoice_id', $invoiceId)
            ->orderBy('line_id')->get()->getResultArray();
    }

    /** Immutable amounts with display names and allocation provenance.
     * Callers must authorize every returned location before exposing the document. */
    public function printLines(int $invoiceId): array
    {
        return $this->db->table('purchase_currency_invoice_lines AS l')
            ->select('l.*, item.name AS item_name, location.location_name, r.quantity_purchased, r.receiving_quantity, r.unit_label, q.quick_receipt_id, rev.reversed_at AS allocation_reversed_at, rev.credit_reference AS allocation_credit_reference')
            ->join('purchase_currency_invoices AS i', 'i.invoice_id = l.invoice_id')
            ->join('items AS item', 'item.item_id = l.item_id', 'left')
            ->join('stock_locations AS location', 'location.location_id = l.location_id', 'left')
            ->join('receivings_items AS r', 'r.receiving_id = i.receiving_id AND r.line = l.receipt_line AND r.item_id = l.item_id', 'left')
            ->join('quick_receipt_invoice_lines AS q', 'q.invoice_line_id = l.quick_invoice_line_id', 'left')
            ->join('quick_invoice_line_reversals AS rev', 'rev.invoice_line_id = q.invoice_line_id', 'left')
            ->where('l.invoice_id', $invoiceId)->orderBy('l.line_id')->get()->getResultArray();
    }

    /** Last posted ordinary invoice for the same supplier, SKU, currency and purchase pack. */
    public function lastUnitPrices(int $supplierId, array $items, bool $measure = false): array
    {
        if ($supplierId <= 0 || $items === []) {
            return [];
        }
        $latest = $this->db->table('purchase_currency_invoice_lines l')
            ->select('l.item_id, i.currency_code, COALESCE(NULLIF(r.receiving_quantity, 0), 1) AS factor, l.original_unit_price, l.original_measure_price', false)
            ->select('ROW_NUMBER() OVER (PARTITION BY l.item_id, i.currency_code, COALESCE(NULLIF(r.receiving_quantity, 0), 1) ORDER BY i.invoice_date DESC, i.invoice_id DESC, l.line_id DESC) AS price_rank', false)
            ->join('purchase_currency_invoices i', 'i.invoice_id = l.invoice_id')
            ->join('receivings_items r', 'r.receiving_id = i.receiving_id AND r.line = l.receipt_line AND r.item_id = l.item_id')
            ->where('i.supplier_id', $supplierId)->where('i.status', 'posted')->whereIn('i.currency_code', ['SAR', 'USD'])
            ->whereIn('l.item_id', $items);
        $result = [];

        foreach ($this->db->newQuery()->fromSubquery($latest, 'prices')->where('price_rank', 1)->get()->getResultArray() as $row) {
            $factor = rtrim(rtrim((string) $row['factor'], '0'), '.');
            if (!str_contains((string) $row['factor'], '.')) {
                $factor = (string) $row['factor'];
            }
            $amount                                                        = $measure ? ($row['original_measure_price'] ?? bcmul($row['original_unit_price'], $factor, 8)) : $row['original_unit_price'];
            $result[(int) $row['item_id']][$row['currency_code']][$factor] = rtrim(rtrim($amount, '0'), '.');
        }

        return $result;
    }

    public function forQuickLine(int $quickLineId): ?array
    {
        return $this->db->table('purchase_currency_invoice_lines AS l')
            ->select('l.*, i.currency_code, i.yer_per_unit, i.invoice_total, i.status AS invoice_status, i.invoice_date')
            ->join('purchase_currency_invoices AS i', 'i.invoice_id = l.invoice_id')
            ->where('l.quick_invoice_line_id', $quickLineId)->get()->getRowArray();
    }

    /**
     * The caller already owns the receiving transaction; no independent commit or stock action here.
     */
    public function recordOrdinary(int $receivingId, int $supplierId, int $employeeId, array $document, array $previousCosts = []): int
    {
        if ($this->lockReference($supplierId, $document['reference']) !== null
            || $this->db->table('quick_receipt_invoices')->where('supplier_id', $supplierId)
                ->where('invoice_reference', $document['reference'])->countAllResults() > 0
            || $this->db->table('receivings')->where('supplier_id', $supplierId)
                ->where('reference', $document['reference'])->where('receiving_id !=', $receivingId)
                ->where('reverses_receiving_id', null)->countAllResults() > 0) {
            throw new DomainException('reference_conflict');
        }

        $invoiceId = $this->insertHeader($supplierId, $employeeId, $document, $receivingId, null, 'posted');
        foreach ($document['lines'] as $receiptLine => $line) {
            $this->write($this->db->table('purchase_currency_invoice_lines')->insert([
                'invoice_id' => $invoiceId,
                'receipt_line' => $receiptLine,
            ] + $line));
        }

        model(FxRetail::class)->trackPostedInvoice($invoiceId, $employeeId, $previousCosts);

        return $invoiceId;
    }

    /** Lock and validate an existing document, or pin its first quote. Inventory is already posted separately. */
    public function prepareQuick(
        int $quickInvoiceId,
        int $supplierId,
        int $employeeId,
        string $reference,
        DateTimeImmutable $date,
        string $currency,
        string $total
    ): array {
        $header = $this->lockReference($supplierId, $reference);
        if ($header !== null) {
            if ((int) $header['quick_invoice_id'] !== $quickInvoiceId || $header['invoice_date'] !== $date->format('Y-m-d')
                || $header['currency_code'] !== $currency || bccomp($header['invoice_total'], $total, 4) !== 0 || $header['status'] === 'void') {
                throw new DomainException('reference_conflict');
            }

            return $header;
        }

        if ($this->db->table('quick_receipt_invoice_lines')->where('invoice_id', $quickInvoiceId)->countAllResults() > 0
            || $this->db->table('receivings')->where('supplier_id', $supplierId)->where('reference', $reference)
                ->where('reverses_receiving_id', null)->countAllResults() > 0) {
            throw new DomainException('reference_conflict');
        }
        $now = new DateTimeImmutable();
        $quote = model(PurchaseFxRate::class)->snapshot($currency, PurchaseInvoiceInput::quoteTime($date, $now), $now);

        return $this->locked($this->insertHeader($supplierId, $employeeId, [
            'reference' => $reference,
            'date' => $date->format('Y-m-d'),
            'total' => $total,
            'quote' => $quote,
        ], null, $quickInvoiceId, 'draft'));
    }

    public function assertQuickReplay(int $quickLineId, array $candidate): void
    {
        $current = $this->forQuickLine($quickLineId);
        foreach ($candidate as $field => $value) {
            if ($current === null || (string) $current[$field] !== (string) $value) {
                throw new DomainException('reference_conflict');
            }
        }
    }

    /** Caller holds the invoice lock and the legacy quick receipt transaction. */
    public function appendQuick(array $header, int $quickLineId, array $line, int $actor): void
    {
        $invoiceId = (int) $header['invoice_id'];
        if ($header['status'] !== 'draft') {
            throw new DomainException('reference_conflict');
        }
        $running = '0.0000';
        foreach ($this->activeQuickLines($invoiceId, true) as $allocation) {
            $running = bcadd($running, $allocation['original_line_total'], 4);
        }
        $next = bcadd($running, $line['original_line_total'], 4);
        $comparison = bccomp($next, $header['invoice_total'], 4);
        if ($comparison > 0) {
            throw new DomainException('invoice_amount_exceeds');
        }

        $this->write($this->db->table('purchase_currency_invoice_lines')->insert([
            'invoice_id' => $invoiceId,
            'quick_invoice_line_id' => $quickLineId,
        ] + $line));
        if ($comparison === 0) {
            $this->write($this->db->table($this->table)->where('invoice_id', $invoiceId)->where('status', 'draft')
                ->update(['status' => 'posted', 'posted_at' => date('Y-m-d H:i:s')]));
            model(FxRetail::class)->trackPostedInvoice($invoiceId, $actor);
        }
    }

    public function activeQuickLines(int $invoiceId, bool $lock = false): array
    {
        $query = $this->db->table('purchase_currency_invoice_lines AS l')
            ->select('q.invoice_line_id, q.quick_receipt_id, l.original_line_total')
            ->join('quick_receipt_invoice_lines AS q', 'q.invoice_line_id = l.quick_invoice_line_id')
            ->join('quick_invoice_line_reversals AS r', 'r.invoice_line_id = q.invoice_line_id', 'left')
            ->where('l.invoice_id', $invoiceId)->where('r.invoice_line_id', null)
            ->orderBy('q.quick_receipt_id')->orderBy('q.invoice_line_id')->getCompiledSelect();

        return $this->db->query($query . ($lock ? ' FOR UPDATE' : ''))->getResultArray();
    }

    public function lockReference(int $supplierId, string $reference): ?array
    {
        $query = $this->db->table($this->table)->where('supplier_id', $supplierId)
            ->where('invoice_reference', $reference)->getCompiledSelect();

        return $this->db->query($query . ' FOR UPDATE')->getRowArray();
    }

    public function lockForOrdinaryReversal(int $receivingId): ?array
    {
        $query = $this->db->table($this->table)->where('receiving_id', $receivingId)->getCompiledSelect();

        return $this->db->query($query . ' FOR UPDATE')->getRowArray();
    }

    public function lockInvoice(int $invoiceId): array
    {
        return $this->locked($invoiceId);
    }

    public function voidLocked(array $header, int $employeeId, string $reason, ?string $creditReference = null): void
    {
        if ($header['status'] === 'void') {
            throw new DomainException('reference_conflict');
        }
        $invoiceId = (int) $header['invoice_id'];
        $this->requireNoActivePayment($invoiceId);
        $this->write($this->db->table($this->table)->where('invoice_id', $invoiceId)->update([
            'status' => 'void',
            'voided_at' => date('Y-m-d H:i:s'),
            'voided_by' => $employeeId,
            'void_reason' => $reason,
            'void_credit_reference' => $creditReference,
        ]));
    }

    public function requireNoActivePayment(int $invoiceId): void
    {
        if (!$this->db->tableExists('purchase_supplier_payments')) {
            return;
        }
        if (!class_exists(SupplierPayable::class) || model(SupplierPayable::class)->hasUnreversedPayment($invoiceId)) {
            throw new DomainException('active_payment');
        }
    }

    private function locked(int $invoiceId): array
    {
        $query = $this->db->table($this->table)->where('invoice_id', $invoiceId)->getCompiledSelect();
        $header = $this->db->query($query . ' FOR UPDATE')->getRowArray();
        if ($header === null) {
            throw new DomainException('reference_conflict');
        }

        return $header;
    }

    private function insertHeader(int $supplierId, int $employeeId, array $document, ?int $receivingId, ?int $quickInvoiceId, string $status): int
    {
        $quote = $document['quote'];
        $currency = $quote['currency_code'];
        $total = PurchaseInvoiceInput::amount($document['total']);
        if (bccomp($total, '0', 4) <= 0) {
            throw new DomainException('invalid');
        }
        $now = date('Y-m-d H:i:s');
        $this->write($this->db->table($this->table)->insert([
            'supplier_id' => $supplierId,
            'invoice_reference' => $document['reference'],
            'invoice_date' => $document['date'],
            'request_hash' => $document['request_hash'] ?? null,
            'currency_code' => $currency,
            'rate_id' => $quote['rate_id'],
            'yer_per_unit' => $quote['yer_per_unit'],
            'invoice_total' => $total,
            'historical_yer_total' => PurchaseFx::toYer($total, $currency, $quote['yer_per_unit']),
            'receiving_id' => $receivingId,
            'quick_invoice_id' => $quickInvoiceId,
            'status' => $status,
            'recorded_at' => $now,
            'recorded_by' => $employeeId,
            'posted_at' => $status === 'posted' ? $now : null,
        ]));

        return (int) $this->db->insertID();
    }

    private function write(bool $success): void
    {
        if (!$success) {
            throw new RuntimeException('Purchase invoice could not be saved.');
        }
    }
}
