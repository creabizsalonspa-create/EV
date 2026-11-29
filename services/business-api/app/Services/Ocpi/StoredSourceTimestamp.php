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

    /** A persisted attempt must follow its durable claim and precede observation. */
    public static function ordered(mixed $earliest, mixed $attempted, DateTimeInterface $latest): bool
    {
        $floor = self::parse($earliest);
        $attempt = self::parse($attempted);

        return $floor !== null && $attempt !== null && $attempt >= $floor && $attempt <= $latest;
    }

    public static function parse(mixed $value): ?DateTimeImmutable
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
