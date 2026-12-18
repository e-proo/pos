<?php

namespace App\Models;

use CodeIgniter\Database\RawSql;
use CodeIgniter\Model;
use DomainException;
use RuntimeException;
use Throwable;

class Quick_receipt extends Model
{
    protected $table = 'quick_receipts';
    protected $primaryKey = 'quick_receipt_id';

    public function recent(array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }

        return $this->db->table($this->table)->whereIn('location_id', $locationIds)
            ->orderBy('quick_receipt_id', 'DESC')->limit(100)->get()->getResultArray();
    }

    public function getReceipt(int $id): ?array
    {
        return $this->db->table($this->table)->where('quick_receipt_id', $id)->get()->getRowArray();
    }

    public function invoiceLines(int $id): array
    {
        return $this->db->table('quick_receipt_invoice_lines')
            ->select('quick_receipt_invoice_lines.*, quick_receipt_invoices.invoice_reference, quick_receipt_invoices.effective_at, quick_invoice_line_reversals.reversed_at, quick_invoice_line_reversals.credit_reference, quick_invoice_line_reversals.reason')
            ->join('quick_receipt_invoices', 'quick_receipt_invoices.invoice_id = quick_receipt_invoice_lines.invoice_id')
            ->join('quick_invoice_line_reversals', 'quick_invoice_line_reversals.invoice_line_id = quick_receipt_invoice_lines.invoice_line_id', 'LEFT')
            ->where('quick_receipt_id', $id)->orderBy('quick_receipt_invoice_lines.invoice_line_id')->get()->getResultArray();
    }

    public function createDraft(int $supplierId, int $itemId, int $locationId, string $reference,
        string $units, string $effectiveAt, ?string $provisionalCost, int $employeeId): int
    {
        return $this->transaction(function () use ($supplierId, $itemId, $locationId, $reference, $units, $effectiveAt, $provisionalCost, $employeeId): int {
            $existing = $this->db->table($this->table)->where('supplier_id', $supplierId)
                ->where('receiving_reference', $reference)->get()->getRowArray();

            if ($existing !== null) {
                $this->verifyDraft($existing, $itemId, $locationId, $units, $effectiveAt, $provisionalCost);

                return (int) $existing['quick_receipt_id'];
            }
            if (!$this->activeSupplier($supplierId)) {
                throw new DomainException('invalid');
            }
            $item = model(Item::class)->getInfo($itemId);
            if ((int) ($item->item_id ?? 0) !== $itemId || (int) $item->stock_type !== HAS_STOCK || (int) $item->deleted !== 0) {
                throw new DomainException('invalid');
            }

            $factor = (string) $item->receiving_quantity;
            if (bccomp($factor, '0', 3) < 0) {
                throw new DomainException('invalid');
            }
            if (bccomp($factor, '0', 3) === 0) {
                $factor = '1.000';
            }
            $exact = bcmul($units, $factor, 6);
            // Reject quantities unrepresentable at the stock ledger's precision.
            if (bccomp($exact, bcadd($exact, '0', 3), 6) !== 0
                || bccomp($exact, '0', 3) <= 0 || bccomp($exact, '999999999999.999', 3) > 0) {
                throw new DomainException('invalid_quantity');
            }

            $builder = $this->db->table($this->table);
            $this->assertWrite($builder->set([
                'supplier_id' => $supplierId, 'item_id' => $itemId, 'location_id' => $locationId,
                'receiving_reference' => $reference, 'units_received' => $units, 'pack_factor' => $factor,
                'base_quantity' => bcadd($exact, '0', 3), 'base_unit' => mb_substr(trim((string) $item->pack_name), 0, 32),
                'provisional_unit_cost' => $provisionalCost, 'state' => 'draft', 'effective_at' => $effectiveAt,
                'recorded_at' => date('Y-m-d H:i:s'), 'recorded_by' => $employeeId,
            ])->updateFields(['receiving_reference' => new RawSql('receiving_reference')])->upsert() !== false);

            // An identical supplier reference racing this request may have won; never overwrite it.
            $query = $this->db->table($this->table)->where('supplier_id', $supplierId)
                ->where('receiving_reference', $reference)->getCompiledSelect();
            $row = $this->db->query($query . ' FOR UPDATE')->getRowArray();
            $this->verifyDraft($row, $itemId, $locationId, $units, $effectiveAt, $provisionalCost);

            return (int) $row['quick_receipt_id'];
        });
    }

    private function verifyDraft(array $row, int $itemId, int $locationId, string $units,
        string $effectiveAt, ?string $provisionalCost): void
    {
        if ((int) $row['item_id'] !== $itemId || (int) $row['location_id'] !== $locationId
            || bccomp($row['units_received'], $units, 3) !== 0
            || $row['effective_at'] !== $effectiveAt
            || (string) $row['provisional_unit_cost'] !== (string) $provisionalCost) {
            throw new DomainException('reference_conflict');
        }
    }

    public function authorise(int $id, int $employeeId, bool $historicalAllowed = false, ?string $reason = null): void
    {
        $this->transaction(function () use ($id, $employeeId, $historicalAllowed, $reason): void {
            $row = $this->lockReceipt($id);
            if ($row['state'] === 'received') {
                return;
            }
            if ($row['state'] !== 'draft') {
                throw new DomainException('state_conflict');
            }

            $date = date('Y-m-d H:i:s');
            $effective = substr($row['effective_at'], 0, 10);
            $historical = $effective < substr($date, 0, 10);
            if ($historical && (!$historicalAllowed || $reason === null || !class_exists(Inventory_control::class)
                || !model(Inventory_control::class)->permitsHistoricalIntake($effective))) {
                throw new DomainException('historical_window');
            }
            $itemModel = model(Item::class);
            if ($itemModel->lockInventoryItem((int) $row['item_id'], true) === null) {
                throw new DomainException('invalid');
            }
            $item = $itemModel->getInfo((int) $row['item_id']);
            if ((int) ($item->deleted ?? 1) !== 0 || (int) ($item->stock_type ?? -1) !== HAS_STOCK
                || !$this->activeSupplier((int) $row['supplier_id'])) {
                throw new DomainException('invalid');
            }
            $movement = $this->stockMove($row, $employeeId, (float) $row['base_quantity'], 'QUICK RECV ' . $id, $date, $historical ? $effective : null);
            $this->assertWrite($this->db->table($this->table)->where('quick_receipt_id', $id)->update([
                'state' => 'received', 'authorised_at' => $date, 'authorised_by' => $employeeId, 'historical_reason' => $historical ? $reason : null, 'movement_id' => $movement,
            ]));
        });
    }

    public function allocateInvoice(int $id, string $reference, string $invoiceDate,
        string $quantity, string $cost, int $employeeId): int
    {
        return $this->transaction(function () use ($id, $reference, $invoiceDate, $quantity, $cost, $employeeId): int {
            $row = $this->lockReceipt($id);
            if ($row['state'] !== 'received') {
                throw new DomainException('state_conflict');
            }
            $effectiveAt = $invoiceDate . ' 00:00:00';
            $now = date('Y-m-d H:i:s');
            $header = $this->db->table('quick_receipt_invoices');
            $this->assertWrite($header->set([
                'supplier_id' => $row['supplier_id'], 'invoice_reference' => $reference,
                'effective_at' => $effectiveAt, 'recorded_at' => $now, 'recorded_by' => $employeeId,
            ])->updateFields(['invoice_reference' => new RawSql('invoice_reference')])->upsert() !== false);

            $query = $this->db->table('quick_receipt_invoices')->where('supplier_id', $row['supplier_id'])
                ->where('invoice_reference', $reference)->getCompiledSelect();
            $invoice = $this->db->query($query . ' FOR UPDATE')->getRowArray();
            if ($invoice === null || $invoice['effective_at'] !== $effectiveAt) {
                throw new DomainException('reference_conflict');
            }
            $allocations = $this->lockedAllocations($id);
            $total = '0.000';
            foreach ($allocations as $line) {
                if ((int) $line['invoice_id'] === (int) $invoice['invoice_id']) {
                    if (bccomp($line['base_quantity'], $quantity, 3) !== 0 || bccomp($line['net_unit_price'], $cost, 4) !== 0) {
                        throw new DomainException('reference_conflict');
                    }

                    return (int) $line['invoice_line_id'];
                }
                if (!$this->lineReversal((int) $line['invoice_line_id'])) {
                    $total = bcadd($total, $line['base_quantity'], 3);
                }
            }
            if (bccomp(bcadd($total, $quantity, 3), $row['base_quantity'], 3) > 0) {
                throw new DomainException('allocation_exceeds');
            }
            $this->assertWrite($this->db->table('quick_receipt_invoice_lines')->insert([
                'invoice_id' => $invoice['invoice_id'], 'quick_receipt_id' => $id, 'base_quantity' => $quantity,
                'net_unit_price' => $cost, 'recorded_at' => $now, 'recorded_by' => $employeeId,
            ]));

            return (int) $this->db->insertID();
        });
    }

    public function reverseInvoiceLine(int $id, int $lineId, string $creditReference, string $reason, int $employeeId): void
    {
        $this->transaction(function () use ($id, $lineId, $creditReference, $reason, $employeeId): void {
            $row = $this->lockReceipt($id);
            $query = $this->db->table('quick_receipt_invoice_lines')->where('quick_receipt_id', $id)
                ->where('invoice_line_id', $lineId)->getCompiledSelect();
            if ($this->db->query($query . ' FOR UPDATE')->getRowArray() === null) {
                throw new DomainException('not_found');
            }
            $prior = $this->lineReversal($lineId);
            if ($prior !== null && $prior['reason'] === $reason && $prior['credit_reference'] === $creditReference) {
                return;
            }
            if ($row['state'] !== 'received' || $prior !== null) {
                throw new DomainException('state_conflict');
            }

            $this->requireNoActiveCostSettlement($lineId);
            $this->assertWrite($this->db->table('quick_invoice_line_reversals')->insert([
                'invoice_line_id' => $lineId, 'reversed_at' => date('Y-m-d H:i:s'), 'reversed_by' => $employeeId,
                'reason' => $reason, 'credit_reference' => $creditReference,
            ]));
        });
    }

    private function requireNoActiveCostSettlement(int $lineId): void
    {
        // The receipt and invoice line are locked here and in POS-22, in that order.
        if (!$this->db->tableExists('inventory_cost_entries')) {
            return;
        }
        $query = $this->db->table('inventory_cost_entries')->select('base_quantity')
            ->where('invoice_line_id', $lineId)->getCompiledSelect();
        $quantity = '0.000';
        foreach ($this->db->query($query . ' FOR UPDATE')->getResultArray() as $row) {
            $quantity = bcadd($quantity, $row['base_quantity'], 3);
        }
        if (bccomp($quantity, '0', 3) !== 0) {
            throw new DomainException('active_cost');
        }
    }

    private function lineReversal(int $lineId): ?array
    {
        return $this->db->table('quick_invoice_line_reversals')->where('invoice_line_id', $lineId)->get()->getRowArray();
    }

    private function activeSupplier(int $id): bool
    {
        $supplier = model(Supplier::class)->getInfo($id);

        return (int) ($supplier->person_id ?? 0) === $id && (int) ($supplier->deleted ?? 1) === 0;
    }

    public function reverse(int $id, string $reason, int $employeeId): void
    {
        $this->transaction(function () use ($id, $reason, $employeeId): void {
            $row = $this->lockReceipt($id);
            if ($row['state'] === 'reversed' && $row['reversal_reason'] === $reason) {
                return;
            }
            if ($row['state'] !== 'received') {
                throw new DomainException('state_conflict');
            }
            foreach ($this->lockedAllocations($id) as $line) {
                if (!$this->lineReversal((int) $line['invoice_line_id'])) {
                    throw new DomainException('linked_reversal');
                }
            }

            $date = date('Y-m-d H:i:s');
            $movement = $this->stockMove($row, $employeeId, -(float) $row['base_quantity'], 'QUICK RECV REV ' . $id, $date);
            $this->assertWrite($this->db->table($this->table)->where('quick_receipt_id', $id)->update([
                'state' => 'reversed', 'reversed_at' => $date, 'reversed_by' => $employeeId,
                'reversal_movement_id' => $movement, 'reversal_reason' => $reason,
            ]));
        });
    }

    private function lockReceipt(int $id): array
    {
        $query = $this->db->table($this->table)->where('quick_receipt_id', $id)->getCompiledSelect();
        $row = $this->db->query($query . ' FOR UPDATE')->getRowArray();
        if ($row === null) {
            throw new DomainException('not_found');
        }

        return $row;
    }

    private function lockedAllocations(int $id): array
    {
        $query = $this->db->table('quick_receipt_invoice_lines')->where('quick_receipt_id', $id)->getCompiledSelect();

        return $this->db->query($query . ' FOR UPDATE')->getResultArray();
    }

    private function stockMove(array $row, int $employeeId, float $delta, string $reference, string $date, ?string $effectiveDate = null): int
    {
        $itemId = (int) $row['item_id'];
        $locationId = (int) $row['location_id'];
        if (model(Item::class)->lockInventoryItem($itemId, true) === null) {
            throw new DomainException('invalid');
        }
        $quantities = model(Item_quantity::class);
        if ($delta < 0) {
            $before = $quantities->lockForSale($itemId, $locationId);
            if ($before === null) {
                throw new RuntimeException('Could not lock quick receiving stock.');
            }
            if (bccomp(bcadd($before, number_format($delta, 3, '.', ''), 3), '0', 3) < 0) {
                throw new DomainException('would_create_deficit');
            }
        }
        $this->assertWrite($quantities->changeQuantity($itemId, $locationId, $delta));
        $inventory = model(Inventory::class);
        $data = [
            'trans_items' => $itemId, 'trans_user' => $employeeId, 'trans_date' => $date,
            'trans_comment' => $reference, 'trans_inventory' => $delta, 'trans_location' => $locationId,
        ];
        if ($effectiveDate !== null) {
            $data['trans_effective_date'] = $effectiveDate;
        }
        $move = $inventory->insert($data);
        $this->assertWrite($move !== false && (int) $move > 0);

        return (int) $move;
    }

    private function assertWrite(bool $success): void
    {
        if (!$success) {
            throw new RuntimeException('Quick receiving persistence failed.');
        }
    }

    private function transaction(callable $action): mixed
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Could not start quick receiving transaction.');
        }
        try {
            $value = $action();
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Could not commit quick receiving transaction.');
            }

            return $value;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
}
