<?php

namespace Tests\Libraries;

use App\Libraries\CollectionFollowupInput;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class CollectionFollowupInputTest extends CIUnitTestCase
{
    private const DAY = '2026-12-18';
    private const CONTACT = ['action' => 'record', 'revision' => '0', 'channel' => 'phone', 'outcome' => 'promised'];

    public function testParse_AcceptsExactPromiseAndOptionalDates(): void
    {
        $parsed = CollectionFollowupInput::parse(self::CONTACT + ['promise_amount' => '17.5', 'next_on' => self::DAY], self::DAY);
        $this->assertSame('17.50', $parsed['fields']['promise_amount']);
        $this->assertSame(self::DAY, $parsed['fields']['next_on']);
        $this->assertNull($parsed['fields']['promise_on']);
    }

    public function testParse_PreservesOverdueDateOnCorrection(): void
    {
        $parsed = CollectionFollowupInput::parse(
            ['action' => 'revise', 'revision' => '3', 'reason' => 'تصحيح', 'next_on' => '2026-12-17'] + self::CONTACT,
            self::DAY
        );
        $this->assertSame('2026-12-17', $parsed['fields']['next_on']);
        $this->assertSame(3, $parsed['revision']);
    }

    public function testParse_IgnoresSuppliedFinancialFieldsOnClosure(): void
    {
        $parsed = CollectionFollowupInput::parse(
            ['action' => 'close', 'revision' => '3', 'reason' => 'أغلق بعد المتابعة', 'promise_amount' => '900', 'balance' => '0'],
            self::DAY
        );
        $this->assertSame([], $parsed['fields']);
    }

    #[DataProvider('invalidProvider')]
    public function testParse_RejectsInvalidRequest(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        CollectionFollowupInput::parse($override + self::CONTACT, self::DAY);
    }

    public static function invalidProvider(): array
    {
        return [
            [['revision' => ['1']]],
            [['revision' => '-1']],
            [['action' => 'delete']],
            [['action' => 'close', 'reason' => " \n"]],
            [['action' => 'revise', 'reason' => str_repeat('س', 251)]],
            [['channel' => 'unknown']],
            [['outcome' => ['promised']]],
            [['note' => str_repeat('س', 1001)]],
            [['note' => "bad\0note"]],
            [['promise_amount' => '0.00']],
            [['promise_amount' => '12.345']],
            [['promise_amount' => '1e2']],
            [['promise_amount' => '10000000000000.00']],
            [['next_on' => '2026-12-17']],
            [['next_on' => '2026-02-30']],
            [['promise_on' => ['2026-12-18']]],
        ];
    }
}
