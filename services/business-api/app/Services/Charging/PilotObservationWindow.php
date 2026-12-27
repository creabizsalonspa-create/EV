<?php

namespace App\Services\Charging;

use DateTimeInterface;

/** A changing station message watermark cannot certify an earlier idle snapshot. */
final class PilotObservationWindow
{
    public static function stable(?DateTimeInterface $before, DateTimeInterface $after): bool
    {
        return $before !== null && $before == $after;
    }
}
