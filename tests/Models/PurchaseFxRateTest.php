<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\PurchaseFxRate;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Tests\Support\DatabaseBootstrapTrait;

final class PurchaseFxRateTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seedOnce = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
    }

    public function testRecordManual_KeepsPinnedVersionsAndReplaysIdenticalRequest(): void
    {
        $rates = new PurchaseFxRate($this->db);
        $first = new DateTimeImmutable('2026-10-01T14:00:00+03:00');
        $second = new DateTimeImmutable('2026-10-02T14:00:00+03:00');
        $now = new DateTimeImmutable('2026-10-02T16:00:00+03:00');
        $firstId = $rates->recordManual('SAR', '413', $first, 'سعر المورد الأول', 1, 'quote-sar-20261001', $first);
        $pinned = $rates->snapshot('SAR', $first, $first);
        $secondId = $rates->recordManual('SAR', '450', $second, 'سعر المورد الثاني', 1, 'quote-sar-20261002', $now);

        $this->assertSame($firstId, $rates->recordManual('SAR', '413.0', $first, 'سعر المورد الأول', 1, 'quote-sar-20261001', $now));
        $this->assertNotSame($firstId, $secondId);
        $this->assertSame([$secondId, $firstId], array_column($rates->listRecent(2), 'rate_id'));
        $this->assertArrayNotHasKey('request_signature', $rates->listRecent(1)[0]);
        $this->assertSame('2026-10-01 11:00:00', $pinned['effective_at']);
        $this->assertSame('413.00000000', $pinned['yer_per_unit']);
        $this->assertSame($pinned, $rates->snapshot('SAR', $first, $now));
        $this->assertSame('450.00000000', $rates->snapshot('SAR', $second, $now)['yer_per_unit']);
        $this->assertSame(2, $this->db->table('purchase_fx_rates')->where('currency_code', 'SAR')->countAllResults());

        try {
            $rates->recordManual('SAR', '999', $first, 'سعر المورد الأول', 1, 'quote-sar-20261001', $now);
            $this->fail('A different rate must not replace a recorded version for the same key.');
        } catch (DomainException $e) {
            $this->assertSame('purchase_rate_request_conflict', $e->getMessage());
        }
        $this->assertSame($pinned, $rates->snapshot('SAR', $first, $now));
    }

    public function testSnapshot_ReturnsFixedYemeniRateAndRejectsMissingQuote(): void
    {
        $rates = new PurchaseFxRate($this->db);
        $asOf = new DateTimeImmutable('2025-01-01T00:00:00Z');
        $this->assertSame([
            'rate_id' => null,
            'currency_code' => 'YER',
            'yer_per_unit' => '1.00000000',
            'effective_at' => null,
            'source_reference' => null,
        ], $rates->snapshot('YER', $asOf, $asOf));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('purchase_rate_missing');
        $rates->snapshot('USD', $asOf, $asOf);
    }

    public function testRecordManual_RejectsFutureQuote(): void
    {
        $rates = new PurchaseFxRate($this->db);
        $now = new DateTimeImmutable('2026-10-03T00:00:00Z');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_purchase_rate_metadata');
        $rates->recordManual('USD', '750', $now->modify('+1 second'), 'Manual reference', 1, 'quote-usd-20261003', $now);
    }
}
