<?php

namespace App\Services\Ocpi;

/** Project only finite, in-range canonical site coordinates into OCPI. */
final class CpoCatalogCoordinates
{
    public static function project(mixed $latitude, mixed $longitude): array
    {
        return [
            'latitude' => self::coordinate($latitude, 90),
            'longitude' => self::coordinate($longitude, 180),
        ];
    }

    private static function coordinate(mixed $value, int $bound): string
    {
        // SQL decimal columns may arrive as numeric strings or native numbers.
        // Never coerce missing, malformed or out-of-range data into a map pin.
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || ! is_numeric($value) || ! is_finite((float) $value) || abs((float) $value) > $bound) {
            throw new OcpiException('Canonical CPO coordinates require review.');
        }

        return number_format((float) $value, 6, '.', '');
    }
}
