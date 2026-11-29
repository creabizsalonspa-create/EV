<?php

namespace Tests\Unit;

use App\Services\Ocpi\StoredSourceTimestamp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoredSourceTimestampTest extends TestCase
{
    public static function cases(): array
    {
        return [
            ['2026-11-29 01:02:03', '2026-11-29T01:02:03.000000Z', true],
            ['2026-11-29 01:02:03.1', '2026-11-29T01:02:03.100000Z', true],
            ['2026-11-29T01:02:03.123456Z', '2026-11-29T01:02:03.123456Z', true],
            ['2026-11-29 01:02:03.123456+00:00', '2026-11-29T01:02:03.123456Z', true],
            ['2026-11-29 01:02:03.123455', '2026-11-29T01:02:03.123456Z', false],
            ['2026-02-30 01:02:03', '2026-03-02T01:02:03Z', false],
            ['2026-11-28 25:02:03', '2026-11-29T01:02:03Z', false],
            ['2026-11-29 01:02:03.1234567', '2026-11-29T01:02:03.123456Z', false],
            ['2026-11-29 05:02:03+04:00', '2026-11-29T01:02:03Z', false],
            ['2026-11-29 01:02:03 UTC', '2026-11-29T01:02:03Z', false],
            ["2026-11-29 01:02:03\n", '2026-11-29T01:02:03Z', false],
            ['tomorrow', '2026-11-29T00:00:00Z', false],
            [null, '2026-11-29T01:02:03Z', false],
            [123, '2026-11-29T01:02:03Z', false],
            ['0000-01-01 00:00:00', '0000-01-01T00:00:00Z', false],
            ['2028-02-29 23:59:59.999999', '2028-02-29T23:59:59.999999Z', true],
            ['2026-11-29 01:02:03', 'invalid', false],
        ];
    }

    public function test_reusable_parser_never_rolls_over_a_stored_receipt_date(): void
    {
        $this->assertNull(StoredSourceTimestamp::parse('2026-02-30 10:00:00'));
        $this->assertNull(StoredSourceTimestamp::parse('tomorrow'));
        $this->assertSame('2026-03-02 10:00:00.123456', StoredSourceTimestamp::parse('2026-03-02 10:00:00.123456')?->format('Y-m-d H:i:s.u'));
    }

    public function test_attempt_clock_must_be_between_claim_and_observation_inclusive(): void
    {
        $latest = new \DateTimeImmutable('2026-03-02T10:00:01.123456Z');
        $floor = '2026-03-02 10:00:00.123456';
        foreach ([$floor, '2026-03-02 10:00:01.123456'] as $valid) {
            $this->assertTrue(StoredSourceTimestamp::ordered($floor, $valid, $latest));
        }
        foreach (['2026-03-02 10:00:00.123455', '2026-03-02 10:00:01.123457',
            '2026-02-30 10:00:00.123456', 'tomorrow', null] as $invalid) {
            $this->assertFalse(StoredSourceTimestamp::ordered($floor, $invalid, $latest));
        }
        $this->assertFalse(StoredSourceTimestamp::ordered('tomorrow', $floor, $latest));
    }

    #[DataProvider('cases')]
    public function test_exact_source_timestamp_is_independent_of_host_timezone(mixed $stored, string $expected, bool $valid): void
    {
        $previous = date_default_timezone_get();
        try {
            foreach (['UTC', 'Asia/Dubai', 'America/New_York'] as $zone) {
                date_default_timezone_set($zone);
                $this->assertSame($valid, StoredSourceTimestamp::matches($stored, $expected));
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }
}
