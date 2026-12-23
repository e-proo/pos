<?php

declare(strict_types=1);

namespace App\Models;

use App\Libraries\PurchaseFx;
use CodeIgniter\Database\RawSql;
use CodeIgniter\Model;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

/** Append-only, local exchange-rate history. Public actions must enforce the rate-entry permission. */
class PurchaseFxRate extends Model
{
    public const PERMISSION = 'purchase_fx_manage';
    protected $table = 'purchase_fx_rates';
    protected $primaryKey = 'rate_id';

    /**
     * Record an authorized manual quote for one currency. Effective and recorded timestamps are stored in UTC.
     * A retried key with the same normalized request returns the existing version.
     */
    public function recordManual(
        string $currency,
        string $rate,
        DateTimeImmutable $effectiveAt,
        string $sourceReference,
        int $employeeId,
        string $requestKey,
        ?DateTimeImmutable $now = null
    ): int {
        $now ??= new DateTimeImmutable();
        if ($currency === PurchaseFx::BASE_CURRENCY) {
            throw new InvalidArgumentException('purchase_base_rate_is_fixed');
        }
        $rate = PurchaseFx::rate($currency, $rate);
        $sourceReference = trim($sourceReference);
        if ($employeeId < 1
            || preg_match('/\A[0-9a-zA-Z_-]{16,120}\z/', $requestKey) !== 1
            || preg_match('/\A[^\p{C}]{1,160}\z/u', $sourceReference) !== 1
            || $effectiveAt > $now || self::utc($effectiveAt) < '1970-01-01 00:00:00') {
            throw new InvalidArgumentException('invalid_purchase_rate_metadata');
        }

        $entry = [
            'currency_code' => $currency,
            'yer_per_unit' => $rate,
            'effective_at' => self::utc($effectiveAt),
            'source_reference' => $sourceReference,
            'recorded_by' => $employeeId,
        ];
        $key = hash('sha256', $requestKey);
        $signature = hash('sha256', serialize($entry));
        $write = $entry + [
            'request_key' => $key,
            'request_signature' => $signature,
            'recorded_at' => self::utc($now),
        ];
        $builder = $this->db->table($this->table);
        if ($builder->updateFields(['request_key' => new RawSql('request_key')])->upsert($write) === false) {
            throw new RuntimeException('purchase_rate_record_failed');
        }

        $saved = $this->db->table($this->table)->getWhere(['request_key' => $key])->getRowArray();
        if ($saved === null || !hash_equals($saved['request_signature'], $signature)) {
            throw new DomainException('purchase_rate_request_conflict');
        }

        return (int) $saved['rate_id'];
    }

    /**
     * Get the applicable quote for the document's effective time. Copy this snapshot when the
     * document is approved; never call this lookup to recalculate an already approved document.
     * @return array{rate_id:?int,currency_code:string,yer_per_unit:string,effective_at:?string,source_reference:?string}
     */
    public function snapshot(string $currency, DateTimeImmutable $asOf, ?DateTimeImmutable $now = null): array
    {
        PurchaseFx::currency($currency);
        $now ??= new DateTimeImmutable();
        if ($asOf > $now) {
            throw new InvalidArgumentException('purchase_rate_future_lookup');
        }

        if ($currency === PurchaseFx::BASE_CURRENCY) {
            return [
                'rate_id' => null,
                'currency_code' => $currency,
                'yer_per_unit' => PurchaseFx::rate($currency, '1'),
                'effective_at' => null,
                'source_reference' => null,
            ];
        }

        $row = $this->db->table($this->table)
            ->select('rate_id,currency_code,yer_per_unit,effective_at,source_reference')
            ->where('currency_code', $currency)
            ->where('effective_at <=', self::utc($asOf))
            ->where('recorded_at <=', self::utc($now))
            ->orderBy('effective_at', 'DESC')
            ->orderBy('rate_id', 'DESC')
            ->get(1)->getRowArray();
        if ($row === null) {
            throw new DomainException('purchase_rate_missing');
        }
        $row['rate_id'] = (int) $row['rate_id'];
        $row['yer_per_unit'] = PurchaseFx::rate($currency, (string) $row['yer_per_unit']);

        return $row;
    }

    /**
     * @return list<array{rate_id:int,currency_code:string,yer_per_unit:string,effective_at:string,
     *     recorded_at:string,source_reference:string,recorded_by:int}>
     */
    public function listRecent(int $limit = 25): array
    {
        $rows = $this->db->table($this->table)
            ->select('rate_id,currency_code,yer_per_unit,effective_at,recorded_at,source_reference,recorded_by')
            ->orderBy('recorded_at', 'DESC')
            ->orderBy('rate_id', 'DESC')
            ->get(min(5001, max(1, $limit)))->getResultArray();

        foreach ($rows as &$row) {
            $row['rate_id'] = (int) $row['rate_id'];
            $row['recorded_by'] = (int) $row['recorded_by'];
            $row['yer_per_unit'] = PurchaseFx::rate($row['currency_code'], (string) $row['yer_per_unit']);
        }
        unset($row);

        return $rows;
    }

    private static function utc(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
