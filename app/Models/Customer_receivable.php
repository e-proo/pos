<?php

namespace App\Models;

use App\Libraries\ReceivableDueDate;
use CodeIgniter\Model;
use DomainException;
use RuntimeException;
use Throwable;

class Customer_receivable extends Model
{
    protected $table = 'customer_receivables';
    protected $primaryKey = 'sale_id';
    public const PAGE_SIZE = 25;
    public const BUCKETS = ['future', 'today', 'days_1_30', 'days_31_60', 'days_61_90', 'days_91_plus', 'undated'];

    private function tableName(string $name): string
    {
        return $this->db->protectIdentifiers($this->db->prefixTable($name));
    }

    private function balancesSql(?array $customerIds = null): string
    {
        $r = $this->tableName('customer_receivables');
        $c = $this->tableName('customer_collection_receipts');
        $k = $this->tableName('customer_return_credits');

        $opening = $this->tableName('customer_opening_balances');

        $invoiceFilter = '';
        $openingFilter = '';
        if ($customerIds !== null) {
            $ids = implode(',', array_map('intval', $customerIds));
            $invoiceFilter = "WHERE r.customer_id IN ($ids)";
            $openingFilter = "WHERE o.customer_id IN ($ids)";
        }

        // Aggregate each child table before joining to prevent receipt/credit fan-out.
        return "SELECT r.sale_id, NULL AS opening_id, r.customer_id, r.original_due, r.opened_at, r.due_date, COALESCE(c.total, 0.00) AS collected,
                       COALESCE(k.total, 0.00) AS credited,
                       r.original_due - COALESCE(c.total, 0.00) - COALESCE(k.total, 0.00) AS remaining
                FROM $r r
                LEFT JOIN (SELECT sale_id, SUM(amount) total FROM $c GROUP BY sale_id) c ON c.sale_id = r.sale_id
                LEFT JOIN (SELECT original_sale_id, SUM(amount) total FROM $k GROUP BY original_sale_id) k
                  ON k.original_sale_id = r.sale_id
                $invoiceFilter
                UNION ALL
                SELECT NULL, o.opening_id, o.customer_id, o.original_due, o.opened_at, o.due_date,
                       COALESCE(c.total, 0.00), 0.00, o.original_due - COALESCE(c.total, 0.00)
                FROM $opening o
                LEFT JOIN (SELECT opening_id, SUM(amount) total FROM $c WHERE opening_id IS NOT NULL GROUP BY opening_id) c
                  ON c.opening_id = o.opening_id
                $openingFilter";
    }

    /**
     * Current ledger balances for the visible customer page, using the same entries as the statement.
     *
     * @param list<int|string> $customerIds
     * @return array<int, string>
     */
    public function outstandingForCustomers(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $balances = $this->balancesSql($customerIds);
        $rows = $this->db->query(
            "SELECT customer_id, SUM(remaining) AS outstanding FROM ($balances) balances GROUP BY customer_id"
        )->getResultArray();

        return array_column($rows, 'outstanding', 'customer_id');
    }

    public function hasOutstandingForCustomers(array $customerIds): bool
    {
        if ($customerIds === []) {
            return false;
        }

        $balances = $this->balancesSql($customerIds);
        return $this->db->query("SELECT 1 FROM ($balances) balances WHERE remaining > 0 LIMIT 1")
            ->getRowArray() !== null;
    }

    public function balancesForSales(array $saleIds): array
    {
        if ($saleIds === []) {
            return [];
        }

        $collections = $this->db->table('customer_collection_receipts')
            ->select('sale_id, SUM(amount) AS total')
            ->whereIn('sale_id', $saleIds)->groupBy('sale_id')->getCompiledSelect();
        $credits = $this->db->table('customer_return_credits')
            ->select('original_sale_id, SUM(amount) AS total')
            ->whereIn('original_sale_id', $saleIds)->groupBy('original_sale_id')->getCompiledSelect();

        $rows = $this->db->table('customer_receivables AS r')
            ->select('r.sale_id, r.original_due, COALESCE(c.total, 0) AS collected, '
                . 'r.original_due - COALESCE(c.total, 0) - COALESCE(k.total, 0) AS remaining', false)
            ->join("($collections) c", 'c.sale_id = r.sale_id', 'left', false)
            ->join("($credits) k", 'k.original_sale_id = r.sale_id', 'left', false)
            ->whereIn('r.sale_id', $saleIds)->get()->getResultArray();

        return array_column($rows, null, 'sale_id');
    }

    public function agingOverview(string $today, string $search, string $filter, string $sort, int $page, ?int $exportLimit = null, ?int $customerId = null): array
    {
        $balances = $this->balancesSql();
        $p = $this->tableName('people');
        $c = $this->tableName('customers');
        $bucketSql = implode(",\n", array_map(
            static fn (string $bucket): string => "SUM(CASE WHEN bucket = '$bucket' THEN remaining ELSE 0.00 END) AS $bucket",
            self::BUCKETS
        ));
        $filterSql = match (true) {
            $filter === 'overdue' => 'overdue > 0',
            in_array($filter, self::BUCKETS, true) => "$filter > 0",
            default => '1=1'
        };
        $orderSql = match ($sort) {
            'name' => 'first_name, last_name, customer_id',
            'balance' => 'outstanding DESC, overdue DESC, customer_id',
            'earliest' => 'earliest_due IS NULL, earliest_due, customer_id',
            default => 'overdue DESC, outstanding DESC, customer_id'
        };
        $like = '%' . $this->db->escapeLikeString($search) . '%';
        $offset = $exportLimit === null ? (max(1, min(100000, $page)) - 1) * self::PAGE_SIZE : 0;
        $limit = $exportLimit === null ? self::PAGE_SIZE : max(1, min(5000, $exportLimit));
        $rows = $this->db->query(
            "WITH balances AS ($balances),
             classified AS (
                SELECT b.*, CASE
                    WHEN b.due_date IS NULL THEN 'undated'
                    WHEN b.due_date > clock.today THEN 'future'
                    WHEN b.due_date = clock.today THEN 'today'
                    WHEN DATEDIFF(clock.today, b.due_date) <= 30 THEN 'days_1_30'
                    WHEN DATEDIFF(clock.today, b.due_date) <= 60 THEN 'days_31_60'
                    WHEN DATEDIFF(clock.today, b.due_date) <= 90 THEN 'days_61_90'
                    ELSE 'days_91_plus' END AS bucket,
                    CASE WHEN b.due_date < clock.today THEN b.remaining ELSE 0.00 END AS overdue_amount
                FROM balances b CROSS JOIN (SELECT CAST(? AS DATE) AS today) clock
                WHERE b.remaining > 0 AND (? IS NULL OR b.customer_id = ?)
             ), totals AS (
                SELECT customer_id, COUNT(sale_id) AS open_invoices, COUNT(opening_id) AS open_opening_balances,
                       SUM(remaining) AS outstanding,
                       SUM(overdue_amount) AS overdue, MIN(due_date) AS earliest_due, $bucketSql
                FROM classified GROUP BY customer_id
             )
             SELECT t.*, p.first_name, p.last_name, c.company_name, c.account_number, c.deleted,
                    COUNT(*) OVER () AS matching_customers,
                    SUM(t.outstanding) OVER () AS matching_outstanding,
                    SUM(t.overdue) OVER () AS matching_overdue
             FROM totals t JOIN $p p ON p.person_id = t.customer_id JOIN $c c ON c.person_id = t.customer_id
             WHERE ($filterSql) AND
                   (? = '' OR CONCAT_WS(' ', p.first_name, p.last_name) LIKE ? ESCAPE '!'
                    OR c.company_name LIKE ? ESCAPE '!' OR c.account_number LIKE ? ESCAPE '!'
                    OR p.phone_number LIKE ? ESCAPE '!')
             ORDER BY $orderSql LIMIT $limit OFFSET $offset",
            [$today, $customerId, $customerId, $search, $like, $like, $like, $like]
        )->getResultArray();

        return [
            'rows' => $rows,
            'count' => (int) ($rows[0]['matching_customers'] ?? 0),
            'outstanding' => $rows[0]['matching_outstanding'] ?? '0.00',
            'overdue' => $rows[0]['matching_overdue'] ?? '0.00',
        ];
    }

    public function collectionQueue(string $today, string $filter, int $page, string $search = '', string $outcome = '', ?int $exportLimit = null): array
    {
        $balances = $this->balancesSql();
        $followups = $this->tableName('customer_collection_followups');
        $people = $this->tableName('people');
        $customers = $this->tableName('customers');
        $limit = $exportLimit === null ? Customer_collection_followup::PAGE_SIZE + 1 : min(5001,max(1,$exportLimit));
        $offset = $exportLimit === null ? (max(1, min(100000, $page)) - 1) * Customer_collection_followup::PAGE_SIZE : 0;
        $condition = match ($filter) {
            'overdue' => 'f.next_on < clock.today',
            'upcoming' => 'f.next_on > clock.today',
            'today' => 'f.next_on = clock.today',
            'unscheduled' => 'f.next_on IS NULL',
            'open' => '1 = 1',
            default => 'f.next_on <= clock.today',
        };

        $like = '%' . $this->db->escapeLikeString($search) . '%';
        return $this->db->query(
            "WITH debt AS (
                SELECT customer_id, SUM(remaining) AS outstanding
                FROM ({$balances}) ledger
                WHERE remaining > 0 GROUP BY customer_id
             )
             SELECT f.customer_id, f.contact_at, f.outcome, f.next_on, p.first_name, p.last_name,
                    d.outstanding, c.deleted
             FROM {$followups} f JOIN debt d ON d.customer_id = f.customer_id
             JOIN {$customers} c ON c.person_id = f.customer_id
             JOIN {$people} p ON p.person_id = f.customer_id
             CROSS JOIN (SELECT CAST(? AS DATE) AS today) clock
             WHERE f.closed = 0 AND {$condition} AND (? = '' OR f.outcome = ?)
               AND (? = '' OR CONCAT_WS(' ', p.first_name, p.last_name) LIKE ? ESCAPE '!'
                    OR p.phone_number LIKE ? ESCAPE '!'
                    OR c.account_number LIKE ? ESCAPE '!' OR c.company_name LIKE ? ESCAPE '!')
             ORDER BY f.next_on IS NULL, f.next_on, f.customer_id LIMIT {$limit} OFFSET {$offset}",
            [$today, $outcome, $outcome, $search, $like, $like, $like, $like]
        )->getResultArray();
    }

    public function dueDateDetails(int $saleId): ?array
    {
        return $this->db->table($this->table)->where('sale_id', $saleId)->get()->getRowArray();
    }

    public function reviseDueDate(int $saleId, int $actor, ?string $expected, ?string $next, string $reason): void
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Could not start due-date update.');
        }

        try {
            $table = $this->tableName($this->table);
            $row = $this->db->query(
                "SELECT due_date, opened_at FROM $table WHERE sale_id = ? FOR UPDATE",
                [$saleId]
            )->getRowArray();
            if ($row === null || $row['due_date'] !== $expected) {
                throw new DomainException('The receivable was changed concurrently.');
            }
            ReceivableDueDate::parse($next, substr($row['opened_at'], 0, 10));
            if ($expected !== $next
                && (!$this->db->table($this->table)->where('sale_id', $saleId)->update(['due_date' => $next])
                    || model(Customer_receivable_due_change::class)->insert([
                        'sale_id' => $saleId,
                        'employee_id' => $actor,
                        'previous_due_date' => $expected,
                        'new_due_date' => $next,
                        'reason' => $reason,
                        'changed_at' => date('Y-m-d H:i:s'),
                    ]) === false)) {
                throw new RuntimeException('Could not save due-date change.');
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Could not commit due-date change.');
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    public function containsAny(array $saleIds): bool
    {
        if ($saleIds === []) {
            return false;
        }

        return $this->db->table('customer_receivables')->whereIn('sale_id', $saleIds)->countAllResults() > 0;
    }

    public function periodStatement(int $customerId, string $from, string $to, int $movementLimit = 5000): ?array
    {
        $r = $this->tableName('customer_receivables');
        $c = $this->tableName('customer_collection_receipts');
        $k = $this->tableName('customer_return_credits');
        $s = $this->tableName('sales');
        $openingTable = $this->tableName('customer_opening_balances');
        $start = $from . ' 00:00:00';
        $end = $to . ' 23:59:59';

        // One database snapshot for the opening balance and the displayed movements.
        $rows = $this->db->query(
            "WITH invoices AS (
                SELECT r.sale_id, r.original_due, r.opened_at, s.invoice_number
                FROM $r r JOIN $s s ON s.sale_id = r.sale_id
                WHERE r.customer_id = ? AND r.opened_at <= ?
             ), old_balances AS (
                SELECT opening_id, source_ref, opened_at, original_due FROM $openingTable
                WHERE customer_id = ? AND opened_at <= ?
             ), entries AS (
                SELECT 1 AS kind, sale_id AS entry_id, sale_id, invoice_number,
                       opened_at AS occurred_at, original_due AS amount, NULL AS opening_id, NULL AS correction_scope
                FROM invoices
                UNION ALL
                SELECT 2, c.receipt_id, IF(c.account_amount IS NULL, i.sale_id, NULL), i.invoice_number,
                       c.received_at, -COALESCE(c.account_amount, c.amount), NULL, c.correction_scope
                FROM invoices i JOIN $c c ON c.sale_id = i.sale_id WHERE c.parent_receipt_id IS NULL AND c.received_at <= ?
                UNION ALL
                SELECT 3, k.return_sale_id, i.sale_id, i.invoice_number, s.sale_time, -k.amount, NULL, NULL
                FROM invoices i JOIN $k k ON k.original_sale_id = i.sale_id
                JOIN $s s ON s.sale_id = k.return_sale_id WHERE s.sale_time <= ?
                UNION ALL
                SELECT 4, opening_id, NULL, source_ref, opened_at, original_due, opening_id, NULL FROM old_balances
                UNION ALL
                SELECT 2, c.receipt_id, NULL, o.source_ref, c.received_at, -COALESCE(c.account_amount, c.amount),
                       IF(c.account_amount IS NULL, o.opening_id, NULL), c.correction_scope
                FROM old_balances o JOIN $c c ON c.opening_id = o.opening_id WHERE c.parent_receipt_id IS NULL AND c.received_at <= ?
             )
             SELECT 0 AS kind, NULL AS entry_id, NULL AS sale_id, NULL AS invoice_number,
                    NULL AS occurred_at, COALESCE(SUM(amount), 0.00) AS amount, NULL AS opening_id, NULL AS correction_scope
             FROM entries WHERE occurred_at < ?
             UNION ALL
             SELECT kind, entry_id, sale_id, invoice_number, occurred_at, amount, opening_id, correction_scope
             FROM entries WHERE occurred_at >= ?
             ORDER BY occurred_at, CASE WHEN kind = 4 THEN 1 ELSE kind END, kind, entry_id
             LIMIT ?",
            [$customerId, $end, $customerId, $end, $end, $end, $end, $start, $start, $movementLimit + 2]
        )->getResultArray();
        if (count($rows) > $movementLimit + 1) {
            return null; // Never expose partial financial totals.
        }
        $opening = array_shift($rows)['amount'];
        $closing = $opening;
        $totals = ['invoice' => '0.00', 'collection' => '0.00', 'return' => '0.00', 'opening_entry' => '0.00'];
        foreach ($rows as &$row) {
            $row['kind'] = match ((int) $row['kind']) {
                1 => 'invoice',
                2 => 'collection',
                3 => 'return',
                4 => 'opening_entry',
            };
            $closing = bcadd($closing, $row['amount'], 2);
            $row['balance'] = $closing;
            $kind = $row['kind'];
            $totals[$kind] = in_array($kind, ['invoice', 'opening_entry'], true)
                ? bcadd($totals[$kind], $row['amount'], 2)
                : bcsub($totals[$kind], $row['amount'], 2);
        }
        unset($row);

        return ['opening' => $opening, 'closing' => $closing, 'totals' => $totals, 'entries' => $rows];
    }

    public function statement(int $customerId): array
    {
        $balances = $this->balancesSql([$customerId]);
        $s = $this->tableName('sales');
        $opening = $this->tableName('customer_opening_balances');
        $rows = $this->db->query(
            "SELECT b.sale_id, b.opening_id, COALESCE(s.invoice_number, o.source_ref) AS invoice_number, b.original_due, b.opened_at, b.due_date,
                    b.collected, b.credited, b.remaining
             FROM ($balances) b LEFT JOIN $s s ON s.sale_id = b.sale_id
             LEFT JOIN $opening o ON o.opening_id = b.opening_id
             WHERE b.customer_id = ? ORDER BY b.opened_at, b.sale_id, b.opening_id",
            [$customerId]
        )->getResultArray();
        $total = '0.00';
        foreach ($rows as $row) {
            $total = bcadd($total, $row['remaining'], 2);
        }

        return ['outstanding' => $total, 'invoices' => $rows];
    }
}
