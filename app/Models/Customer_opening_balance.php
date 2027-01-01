<?php

namespace App\Models;

use App\Libraries\ReceivableDueDate;
use CodeIgniter\Model;
use Config\OSPOS;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class Customer_opening_balance extends Model
{
    protected $table      = 'customer_opening_balances';
    protected $primaryKey = 'opening_id';

    public function preview(array $lines, string $effectiveDate): array
    {
        if (ReceivableDueDate::parse($effectiveDate) === null || $effectiveDate > date('Y-m-d') || !$lines || count($lines) > 500) {
            throw new DomainException('date_or_size');
        }
        $decimals = max(0, min(2, (int) (config(OSPOS::class)->settings['currency_decimals'] ?? 2)));
        $seen     = [];
        $rows     = [];
        $total    = '0.00';

        foreach ($lines as $number => $line) {
            if (count($line) !== 4) {
                throw new DomainException('row', $number);
            }
            [$customerId, $reference, $amount, $due] = array_map('trim', $line);
            // Accept Arabic keyboard digits and unambiguous thousands grouping without rounding.
            $amount = strtr($amount, [
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٫' => '.', '٬' => ',',
            ]);
            if (preg_match('/\A[0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]{1,2})?\z/D', $amount)) {
                $amount = str_replace(',', '', $amount);
            }
            if (!preg_match('/\A[1-9][0-9]{0,9}\z/D', $customerId) || (int) $customerId > 2147483647) {
                throw new DomainException('invalid_customer', $number);
            }
            if ($reference === '' || !mb_check_encoding($reference, 'UTF-8') || mb_strlen($reference) > 80
                                  || preg_match('/[\p{Cc}\p{Cf}]/u', $reference)) {
                throw new DomainException('invalid_reference', $number);
            }
            if (!preg_match('/\A(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?\z/D', $amount) || bccomp($amount, '0', 2) <= 0) {
                throw new DomainException('invalid_amount', $number);
            }
            if (bccomp($amount, bcadd($amount, '0', $decimals), 2) !== 0) {
                throw new DomainException('invalid_amount', $number);
            }

            try {
                $due = ReceivableDueDate::parse($due);
            } catch (InvalidArgumentException) {
                throw new DomainException('invalid_due', $number);
            }
            $customer = $this->db->table('customers c')->select('p.first_name, p.last_name')
                ->join('people p', 'p.person_id = c.person_id')->where('c.person_id', (int) $customerId)
                ->where('c.deleted', 0)->get()->getRowArray();
            $key = $customerId . ':' . mb_strtolower($reference);
            if (!$customer) {
                throw new DomainException('invalid_customer', $number);
            }
            if (isset($seen[$key]) || $this->builder()->where('customer_id', (int) $customerId)
                ->where('source_ref', $reference)->countAllResults() > 0) {
                throw new DomainException('duplicate_reference', $number);
            }
            $seen[$key] = true;
            $amount     = bcadd($amount, '0', 2);
            $total      = bcadd($total, $amount, 2);
            $rows[]     = [
                'name'         => trim($customer['first_name'] . ' ' . $customer['last_name']),
                'customer_id'  => (int) $customerId,
                'source_ref'   => $reference,
                'original_due' => $amount,
                'opened_at'    => $effectiveDate . ' 00:00:00',
                'due_date'     => $due,
            ];
        }

        return ['rows' => $rows, 'total' => $total];
    }

    public function approve(string $key, int $actor, array $rows): void
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Could not start opening batch.');
        }

        try {
            $customers = $this->db->protectIdentifiers($this->db->prefixTable('customers'));
            $ids       = array_unique(array_column($rows, 'customer_id'));
            sort($ids, SORT_NUMERIC);

            foreach ($ids as $id) {
                $customer = $this->db->query("SELECT deleted FROM {$customers} WHERE person_id = ? FOR UPDATE", [$id])->getRowArray();
                if (!$customer || (int) $customer['deleted'] !== 0) {
                    throw new DomainException('customer_or_ref');
                }
            }
            $batch    = $this->db->table('customer_opening_batches');
            $existing = $batch->where('batch_key', $key)->get()->getRowArray();
            if (!$existing) {
                if (!$batch->insert(['batch_key' => $key, 'employee_id' => $actor, 'recorded_at' => date('Y-m-d H:i:s')])) {
                    throw new RuntimeException('Could not save opening batch.');
                }

                foreach ($rows as $row) {
                    unset($row['name']);
                    if ($this->builder()->where('customer_id', $row['customer_id'])->where('source_ref', $row['source_ref'])->countAllResults() > 0) {
                        throw new DomainException('customer_or_ref');
                    }
                    if (!$this->builder()->insert($row + ['batch_key' => $key])) {
                        throw new RuntimeException('Could not save opening balance.');
                    }
                }
            } elseif ((int) $existing['employee_id'] !== $actor) {
                throw new DomainException('customer_or_ref');
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Could not commit opening batch.');
            }
        } catch (Throwable $error) {
            $this->db->transRollback();

            throw $error;
        }
    }
}
