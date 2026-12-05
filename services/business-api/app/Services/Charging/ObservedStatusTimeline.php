<?php

namespace App\Services\Charging;

use DateTimeInterface;

/** Account only fully elapsed seconds, without rounding observations backwards. */
final class ObservedStatusTimeline
{
    private const MICROS = 1000000;

    public static function instant(DateTimeInterface $at): int
    {
        return $at->getTimestamp() * self::MICROS + (int) $at->format('u');
    }

    public static function durations(array $timeline, int $start, int $end, int $holdSeconds): array
    {
        ksort($timeline, SORT_NUMERIC);
        $times = array_keys($timeline);
        $elapsed = [];
        foreach ($times as $index => $at) {
            $until = min($times[$index + 1] ?? $end, $at + $holdSeconds * self::MICROS, $end);
            $micros = max(0, $until - max($at, $start));
            $status = $timeline[$at];
            if ($status !== 'Unknown' && $micros > 0) {
                $elapsed[$status] = ($elapsed[$status] ?? 0) + $micros;
            }
        }
        $seconds = [];
        foreach ($elapsed as $status => $micros) {
            $whole = intdiv($micros, self::MICROS);
            if ($whole > 0) {
                $seconds[$status] = $whole;
            }
        }

        return $seconds;
    }
}
