<?php

namespace App\Models;

use CodeIgniter\Model;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class Inventory_costing extends Model
{
    protected $table = 'inventory_deficit_sales';
    protected $primaryKey = 'deficit_id';

    /** Caller holds the item/location lock and an open sale transaction. No new transaction. */
    public function recordDeficit(int $saleId, int $line, int $itemId, int $locationId, string $soldQuantity, string $savedUnitCost, string $stockBefore): bool
    {
        if (bccomp($soldQuantity, '0', 3) <= 0) {
            return true;
        }

        $deficit = bcsub($soldQuantity, bccomp($stockBefore, '0', 3) > 0 ? $stockBefore : '0', 3);
        if (bccomp($deficit, '0', 3) <= 0) {
            return true;
        }

        return $this->db->table($this->table)->insert([
            'sale_id' => $saleId,
            'item_id' => $itemId,
            'line' => $line,
            'location_id' => $locationId,
            'base_quantity' => $deficit,
            'saved_unit_cost' => bccomp($savedUnitCost, '0', 4) > 0 ? $savedUnitCost : null,
            'recorded_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function hasDeficitSale(int $saleId): bool
    {
        return $this->db->table($this->table)->where('sale_id', $saleId)->countAllResults() > 0;
    }

    /** Explicit match only. No sale, receipt, stock, ledger or cash mutation. */
    public function postAdjustment(int $deficitId, int $invoiceLineId, string $quantity, int $employeeId, string $reason, string $key): int
    {
        if (!preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,3})?\z/D', $quantity)
            || bccomp($quantity, '0', 3) <= 0) {
            throw new InvalidArgumentException('quantity');
        }
        $quantity = bcadd($quantity, '0', 3);
        $reason = $this->validRequest($employeeId, $reason, $key);
        $sig = hash('sha256', serialize(['post', $deficitId, $invoiceLineId, $quantity, $employeeId, $reason]));

        return $this->inTransaction(function () use ($deficitId, $invoiceLineId, $quantity, $employeeId, $reason, $key, $sig): int {
            // Lock the source receipt before the sale. POS-21 holds this same header lock
            // whenever links are written or an unlinked receipt is reversed.
            [$source, $receipt] = $this->lockInvoiceLine($invoiceLineId);
            $deficit = $this->lockDeficit($deficitId);
            if ((int) $receipt['item_id'] !== (int) $deficit['item_id']
                || (int) $receipt['location_id'] !== (int) $deficit['location_id']) {
                throw new DomainException('match');
            }
            if ($prior = $this->replay($key, $sig)) {
                return $prior;
            }
            if ($receipt['reversed_at'] !== null
                || $this->locked('quick_invoice_line_reversals', ['invoice_line_id' => $invoiceLineId]) !== null) {
                throw new DomainException('missing');
            }
            if ($deficit['saved_unit_cost'] === null || $this->hasLinkedReturn($deficit, true)) {
                throw new DomainException('review_needed');
            }
            if (bccomp(bcadd($quantity, $this->settled('deficit_id', $deficitId, true), 3), $deficit['base_quantity'], 3) > 0
                || bccomp(bcadd($quantity, $this->settled('invoice_line_id', $invoiceLineId, true), 3), $source['base_quantity'], 3) > 0) {
                throw new DomainException('quantity_limit');
            }
            $delta = bcmul($quantity, bcsub($source['net_unit_price'], $deficit['saved_unit_cost'], 4), 7);

            return $this->append([
                'deficit_id' => $deficitId,
                'invoice_line_id' => $invoiceLineId,
                'reversal_of' => null,
                'base_quantity' => $quantity,
                'saved_unit_cost' => $deficit['saved_unit_cost'],
                'invoice_net_unit_cost' => $source['net_unit_price'],
                'cost_delta' => $delta,
            ], $employeeId, $reason, $key, $sig);
        });
    }

    public function reverseAdjustment(int $entryId, int $employeeId, string $reason, string $key): int
    {
        $reason = $this->validRequest($employeeId, $reason, $key);
        $sig = hash('sha256', serialize(['reverse', $entryId, $employeeId, $reason]));

        return $this->inTransaction(function () use ($entryId, $employeeId, $reason, $key, $sig): int {
            $entry = $this->db->table('inventory_cost_entries')->getWhere(['entry_id' => $entryId])->getRowArray();
            if ($entry === null || $entry['reversal_of'] !== null) {
                throw new DomainException('missing');
            }
            $this->lockInvoiceLine((int) $entry['invoice_line_id']);
            $this->lockDeficit((int) $entry['deficit_id']);
            if ($prior = $this->replay($key, $sig)) {
                return $prior;
            }
            if ($this->locked('inventory_cost_entries', ['reversal_of' => $entryId]) !== null) {
                throw new DomainException('already_reversed');
            }

            return $this->append([
                'deficit_id' => $entry['deficit_id'],
                'invoice_line_id' => $entry['invoice_line_id'],
                'reversal_of' => $entryId,
                'base_quantity' => bcsub('0', $entry['base_quantity'], 3),
                'saved_unit_cost' => $entry['saved_unit_cost'],
                'invoice_net_unit_cost' => $entry['invoice_net_unit_cost'],
                'cost_delta' => bcsub('0', $entry['cost_delta'], 7),
            ], $employeeId, $reason, $key, $sig);
        });
    }

    /** @return array<int, string> */
    public function locations(): array
    {
        $location = model(Stock_location::class);

        return array_intersect_key(
            $location->get_allowed_locations('items'),
            $location->get_allowed_locations('sales'),
            $location->get_allowed_locations('receivings')
        );
    }

    public function periodReport(int $locationId, string $from, string $through, int $offset): array
    {
        $deficits = $this->db->table($this->table . ' AS d')->select('d.*, i.name AS item_name')
            ->join('items AS i', 'i.item_id = d.item_id')
            ->where('d.location_id', $locationId)->orderBy('d.deficit_id', 'DESC')->limit(51, $offset)->get()->getResultArray();
        foreach ($deficits as &$deficit) {
            $deficit['open_quantity'] = bcsub($deficit['base_quantity'], $this->settled('deficit_id', (int) $deficit['deficit_id']), 3);
            $deficit['linked_return'] = $this->hasLinkedReturn($deficit);
        }
        unset($deficit);

        $query = fn () => $this->db->table('inventory_cost_entries AS c')->join($this->table . ' AS d', 'c.deficit_id = d.deficit_id')
            ->where('d.location_id', $locationId)->where('c.posting_date >=', $from)->where('c.posting_date <=', $through);
        $total = $query()->selectSum('c.cost_delta')->get()->getRowArray()['cost_delta'] ?? '0.0000000';
        $entries = $query()->select('c.*, d.sale_id, d.line')->orderBy('c.entry_id', 'DESC')->limit(51, $offset)->get()->getResultArray();
        $sources = $this->db->table('quick_receipt_invoice_lines AS l')
            ->select('l.*, r.item_id, i.name AS item_name, v.invoice_reference, v.supplier_id')
            ->join('quick_receipts AS r', 'r.quick_receipt_id = l.quick_receipt_id')
            ->join('quick_receipt_invoices AS v', 'v.invoice_id = l.invoice_id')
            ->join('items AS i', 'i.item_id = r.item_id')
            ->join('quick_invoice_line_reversals AS h', 'h.invoice_line_id = l.invoice_line_id', 'left')
            ->where('r.location_id', $locationId)->where('r.reversed_at', null)->where('h.invoice_line_id', null)
            ->orderBy('l.invoice_line_id', 'DESC')->limit(51, $offset)->get()->getResultArray();
        foreach ($sources as &$source) {
            $source['open_quantity'] = bcsub($source['base_quantity'], $this->settled('invoice_line_id', (int) $source['invoice_line_id']), 3);
        }
        unset($source);

        return compact('deficits', 'entries', 'sources', 'total');
    }

    private function lockInvoiceLine(int $invoiceLineId): array
    {
        $line = $this->db->table('quick_receipt_invoice_lines')->getWhere(['invoice_line_id' => $invoiceLineId])->getRowArray();
        if ($line === null) {
            throw new DomainException('missing');
        }
        $receipt = $this->locked('quick_receipts', ['quick_receipt_id' => $line['quick_receipt_id']]);
        if ($receipt === null || $receipt['authorised_at'] === null
            || !isset($this->locations()[(int) $receipt['location_id']])) {
            throw new DomainException('missing');
        }
        $line = $this->locked('quick_receipt_invoice_lines', ['invoice_line_id' => $invoiceLineId]);
        if ($line === null) {
            throw new DomainException('missing');
        }

        return [$line, $receipt];
    }

    private function lockDeficit(int $deficitId): array
    {
        $d = $this->db->table($this->table)->getWhere(['deficit_id' => $deficitId])->getRowArray();
        if ($d === null || !isset($this->locations()[(int) $d['location_id']])) {
            throw new DomainException('missing');
        }
        // Serialization against linked returns, whose transaction locks this sale header.
        $sale = $this->locked('sales', ['sale_id' => $d['sale_id']]);
        if ($sale === null || (int) $sale['sale_status'] !== COMPLETED) {
            throw new DomainException('missing');
        }
        $d = $this->locked($this->table, ['deficit_id' => $deficitId]);
        if ($d === null) {
            throw new DomainException('missing');
        }

        return $d;
    }

    private function hasLinkedReturn(array $deficit, bool $lock = false): bool
    {
        $builder = $this->db->table('pos_linked_return_lines AS l')
            ->select('l.original_line')->join('pos_linked_returns AS r', 'r.return_sale_id = l.return_sale_id')
            ->where('r.original_sale_id', $deficit['sale_id'])->where('l.original_line', $deficit['line'])->limit(1);
        if (!$lock) return $builder->get()->getRowArray() !== null;
        $result = $this->db->query($builder->getCompiledSelect() . ' FOR UPDATE');
        if ($result === false) throw new RuntimeException('lock');
        return $result->getRowArray() !== null;
    }

    private function locked(string $table, array $where): ?array
    {
        $query = $this->db->table($table)->where($where)->limit(1)->getCompiledSelect();
        $result = $this->db->query($query . ' FOR UPDATE');
        if ($result === false) {
            throw new RuntimeException('lock');
        }

        return $result->getRowArray();
    }

    private function settled(string $column, int $id, bool $lock = false): string
    {
        $q = $this->db->table('inventory_cost_entries')->select('base_quantity')->where($column, $id);
        if (!$lock) {
            return $this->db->table('inventory_cost_entries')->selectSum('base_quantity')->where($column, $id)->get()->getRow()->base_quantity ?? '0.000';
        }
        $total = '0.000';
        $result = $this->db->query($q->getCompiledSelect() . ' FOR UPDATE');
        if ($result === false) {
            throw new RuntimeException('sum');
        }
        foreach ($result->getResultArray() as $entry) {
            $total = bcadd($total, $entry['base_quantity'], 3);
        }
        return $total;
    }

    private function validRequest(int $employeeId, string $reason, string $key): string
    {
        $reason = trim($reason);
        if (!model(Employee::class)->isAdmin($employeeId)) {
            throw new DomainException('forbidden');
        }
        if ($reason === '' || !mb_check_encoding($reason, 'UTF-8') || preg_match('/[[:cntrl:]]/', $reason)
            || mb_strlen($reason) > 250 || !preg_match('/\A[0-9a-f]{32}\z/D', $key)) {
            throw new InvalidArgumentException('request');
        }

        return $reason;
    }

    private function replay(string $key, string $signature): ?int
    {
        $row = $this->locked('inventory_cost_entries', ['request_key' => $key]);
        if ($row === null) {
            return null;
        }
        if (!hash_equals($row['request_signature'], $signature)) {
            throw new DomainException('key_reused');
        }

        return (int) $row['entry_id'];
    }

    private function append(array $entry, int $employeeId, string $reason, string $key, string $signature): int
    {
        // Serialize the posting-date observation against POS-23's exclusive
        // period-closing lock, including a transaction that straddles midnight.
        $window = null;
        if ($this->db->tableExists('inventory_history_window')) {
            $builder = $this->db->table('inventory_history_window')->where('id', 1);
            $window = $this->db->query($builder->getCompiledSelect() . ' LOCK IN SHARE MODE')->getRowArray();
            if ($window === null) {
                throw new RuntimeException('period');
            }
        }
        $now = date('Y-m-d H:i:s');
        $postingDate = substr($now, 0, 10);
        if ($window !== null && $window['closed_through'] !== null && $postingDate <= $window['closed_through']) {
            throw new DomainException('closed_period');
        }
        if (!$this->db->table('inventory_cost_entries')->insert($entry + [
            'posting_date' => $postingDate,
            'recorded_at' => $now,
            'employee_id' => $employeeId,
            'reason' => $reason,
            'request_key' => $key,
            'request_signature' => $signature,
        ])) {
            throw new RuntimeException('append');
        }

        return (int) $this->db->insertID();
    }

    private function inTransaction(callable $body): int
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('begin');
        }
        try {
            $id = $body();
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('commit');
            }
            return $id;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
}
