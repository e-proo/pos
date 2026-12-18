<?php

namespace Tests\Libraries;

use App\Libraries\ReceivableDueDate;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReceivableDueDateTest extends CIUnitTestCase
{
    public function testParse_AcceptsBlankLeapDayAndSameDay(): void
    {
        $this->assertNull(ReceivableDueDate::parse(null, '2026-12-18'));
        $this->assertNull(ReceivableDueDate::parse(''));
        $this->assertSame('2028-02-29', ReceivableDueDate::parse('2028-02-29', '2028-02-29'));
        $this->assertSame('2028-03-01', ReceivableDueDate::parse('2028-03-01', '2028-02-29'));
    }

    #[DataProvider('invalidDateProvider')]
    public function testParse_RejectsInvalidOrEarlierDate(mixed $value, ?string $earliest): void
    {
        $this->expectException(InvalidArgumentException::class);
        ReceivableDueDate::parse($value, $earliest);
    }

    public static function invalidDateProvider(): array
    {
        return [
            ['2026-02-29', null],
            ['2026-12-32', null],
            ['0000-00-00', null],
            ['2026-1-01', null],
            ["2026-12-18\n", null],
            ['2026-12-17', '2026-12-18'],
            [[], null],
            [false, null],
        ];
    }
}
