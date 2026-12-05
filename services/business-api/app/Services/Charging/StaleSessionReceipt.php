<?php

namespace App\Services\Charging;

use DateTimeInterface;

/** Only consistent historical meter samples may be acknowledged as stale. */
final class StaleSessionReceipt
{
    public static function valid(object $link, string $type, int $sequence, int $meter, DateTimeInterface $at): bool
    {
        $start = $link->meter_start_wh ?? null;
        $last = $link->last_meter_wh ?? null;
        $lastSequence = $link->last_sequence ?? null;
        $started = $link->started_at ?? null;
        $latest = $link->last_event_at ?? null;

        return $type === 'meter' && $sequence > 0
            && is_int($lastSequence) && $sequence < $lastSequence
            && is_string($link->transaction_id ?? null) && $link->transaction_id !== ''
            && is_int($start) && $start >= 0 && is_int($last) && $last >= $start
            && $last - $start <= 1000000
            && $meter >= $start && $meter <= $last
            && $started instanceof DateTimeInterface && $latest instanceof DateTimeInterface
            && $at >= $started && $at <= $latest;
    }
}
