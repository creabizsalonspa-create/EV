<?php

namespace App\Services\Ocpi;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/** Exact database scalar and UTC clock validation for stored quality observations. */
final class CatalogQualitySample
{
    public static function integer(mixed $value, int $min, int $max): bool
    {
        if (! is_int($value) && (! is_string($value) || ! preg_match('/^(0|[1-9][0-9]{0,6})$/D', $value))) {
            return false;
        }

        return (int) $value >= $min && (int) $value <= $max;
    }

    public static function utc(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?$/D', $value)
            || str_starts_with($value, '0000-')) {
            return null;
        }
        $format = '!Y-m-d H:i:s'.(str_contains($value, '.') ? '.u' : '');
        $instant = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));

        return $instant !== false && DateTimeImmutable::getLastErrors() === false
            ? CarbonImmutable::instance($instant) : null;
    }
}
