<?php

namespace Tests\Unit;

use App\Services\Ocpi\CatalogQualitySample;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogQualitySampleTest extends TestCase
{
    public static function counts(): array
    {
        return [
            [0, true], ['0', true], [1000000, true], ['1000000', true],
            [1.5, false], ['1.5', false], ['1e2', false], [true, false],
            [null, false], ['01', false], ['-0', false], [-1, false],
            [1000001, false], ['99999999999999999999', false],
            [' 1', false], ['1 ', false], [[], false],
        ];
    }

    #[DataProvider('counts')]
    public function test_observation_counts_require_exact_integers(mixed $value, bool $valid): void
    {
        $this->assertSame($valid, CatalogQualitySample::integer($value, 0, 1000000));
    }

    public function test_observation_clocks_reject_normalization_and_preserve_microseconds(): void
    {
        foreach (['2026-02-30 12:00:00', '2026-11-29 25:00:00', 'tomorrow',
            '2026-11-29 12:00:00+04:00', '2026-11-29 12:00:00.1234567',
            '0000-01-01 00:00:00', null, 123] as $invalid) {
            $this->assertNull(CatalogQualitySample::utc($invalid));
        }
        $this->assertSame('2026-11-29T12:00:00.100000Z', CatalogQualitySample::utc('2026-11-29 12:00:00.1')?->toISOString());
        $this->assertSame('2026-11-29T12:00:00.000000Z', CatalogQualitySample::utc('2026-11-29 12:00:00')?->toISOString());
    }
}
