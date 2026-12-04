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

    public static function validityCases(): array
    {
        return [
            ['0001-01-01 00:00:00', true],
            ['9999-12-31 23:59:59.999999+00:00', true],
            ['2024-02-29T00:00:00Z', true],
            ['2026-11-29T01:02:03.000001Z', true],
            ['1900-02-29T00:00:00Z', false],
            ['2026-11-29T23:59:60Z', false],
            ['2026-11-29T24:00:00Z', false],
            ['0000-01-01T00:00:00Z', false],
            ['10000-01-01T00:00:00Z', false],
            ['2026-11-29T01:02:03-00:00', false],
            ['2026-11-29T01:02:03+00', false],
            [null, false],
            [false, false],
            [[], false],
            [123, false],
        ];
    }

    #[DataProvider('validityCases')]
    public function test_public_parser_and_validity_predicate_require_a_real_utc_instant(mixed $stored, bool $valid): void
    {
        $previous = date_default_timezone_get();
        try {
            foreach (['UTC', 'Asia/Dubai', 'America/New_York'] as $zone) {
                date_default_timezone_set($zone);
                $this->assertSame($valid, StoredSourceTimestamp::valid($stored));
                $parsed = StoredSourceTimestamp::parse($stored);
                $this->assertSame($valid, $parsed !== null);
                if ($valid) {
                    $this->assertSame('UTC', $parsed->getTimezone()->getName());
                }
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    #[DataProvider('cases')]
    public function test_exact_source_timestamp_is_independent_of_host_timezone(mixed $stored, string $expected, bool $valid): void
    {
        $previous = date_default_timezone_get();
        try {
            foreach (['UTC', 'Asia/Dubai', 'America/New_York'] as $zone) {
                date_default_timezone_set($zone);
                $this->assertSame($valid, StoredSourceTimestamp::matches($stored, $expected));
                $this->assertSame($valid, StoredSourceTimestamp::matches($expected, $stored));
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }
}
