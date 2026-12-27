<?php

namespace App\Services\Ocpi;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/** Compare stored UTC source instants without accepting PHP's relative date syntax. */
final class StoredSourceTimestamp
{
    public static function matches(mixed $stored, string $expected): bool
    {
        $actual = self::parse($stored);
        $source = self::parse($expected);

        return $actual !== null && $source !== null && $actual == $source;
    }

    public static function within(mixed $stored, mixed $earliest, DateTimeInterface $latest): bool
    {
        $actual = self::parse($stored);
        $start = self::parse($earliest);

        return $actual !== null && $start !== null && $actual >= $start && $actual <= $latest;
    }

    /** Project-owned UTC SQL values and explicit UTC instants only. */
    public static function formatUtc(mixed $stored): ?string
    {
        if (is_string($stored) && str_contains($stored, 'T')
            && ! str_ends_with($stored, 'Z') && ! str_ends_with($stored, '+00:00')) {
            return null;
        }

        return self::parse($stored)?->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function parse(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})[T ]([0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?(?:Z|\+00:00)?$/D', $value, $parts)
            || substr($parts[1], 0, 4) === '0000') {
            return null;
        }
        $canonical = $parts[1].' '.$parts[2].'.'.str_pad($parts[3] ?? '', 6, '0');
        $instant = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $canonical, new DateTimeZone('UTC'));

        return $instant !== false && DateTimeImmutable::getLastErrors() === false ? $instant : null;
    }
}
