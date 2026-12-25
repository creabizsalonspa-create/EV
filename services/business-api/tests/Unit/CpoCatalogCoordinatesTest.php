<?php

namespace Tests\Unit;

use App\Services\Ocpi\CpoCatalogCoordinates;
use App\Services\Ocpi\OcpiException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CpoCatalogCoordinatesTest extends TestCase
{
    public static function validCoordinates(): array
    {
        return [
            [25.687, 55.778, ['latitude' => '25.687000', 'longitude' => '55.778000']],
            ['-90.0000000', '180.0000000', ['latitude' => '-90.000000', 'longitude' => '180.000000']],
            [90, -180, ['latitude' => '90.000000', 'longitude' => '-180.000000']],
            [0, 0, ['latitude' => '0.000000', 'longitude' => '0.000000']],
            ['25.1234567', '-55.1234567', ['latitude' => '25.123457', 'longitude' => '-55.123457']],
        ];
    }

    #[DataProvider('validCoordinates')]
    public function test_valid_coordinates_preserve_ocpi_precision(mixed $latitude, mixed $longitude, array $expected): void
    {
        $this->assertSame($expected, CpoCatalogCoordinates::project($latitude, $longitude));
    }

    public static function invalidCoordinates(): array
    {
        return [
            [null, 0], [0, null], [false, 0], [0, true], ['bad', 0],
            [0, 'bad'], [[], 0], [0, []], [INF, 0], [0, -INF],
            [NAN, 0], [0, NAN], [90.0000001, 0], [-90.0000001, 0],
            [0, 180.0000001], [0, -180.0000001], ['1e999', 0],
        ];
    }

    #[DataProvider('invalidCoordinates')]
    public function test_invalid_coordinates_cannot_be_rounded_or_coerced_into_map_pins(mixed $latitude, mixed $longitude): void
    {
        $this->expectException(OcpiException::class);
        $this->expectExceptionMessage('Canonical CPO coordinates require review.');
        CpoCatalogCoordinates::project($latitude, $longitude);
    }
}
