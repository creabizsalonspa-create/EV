<?php

namespace App\Services\Charging;

/** A new meter receipt cannot repair or conceal a damaged retained baseline. */
final class SessionMeterBaseline
{
    public static function valid(object $link, object $session): bool
    {
        $start = $link->meter_start_wh ?? null;
        $last = $link->last_meter_wh ?? null;
        $sequence = $link->last_sequence ?? null;
        $energy = $session->energy_wh ?? null;

        return is_int($start) && $start >= 0
            && is_int($last) && $last >= $start
            && is_int($sequence) && $sequence >= 0
            && is_int($energy) && $energy === $last - $start
            && $energy <= 1000000
            && in_array($session->status ?? null, ['charging', 'stopping'], true)
            && $session->stopped_at === null && $session->total_minor === null
            && $link->started_at !== null && $link->last_event_at !== null
            && $link->last_event_at >= $link->started_at;
    }
}
