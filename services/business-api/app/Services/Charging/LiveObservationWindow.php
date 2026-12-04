<?php

namespace App\Services\Charging;

use DateTimeInterface;

/** A source observation must fall inside the fresh, authenticated heartbeat window. */
final class LiveObservationWindow
{
    public static function covers(DateTimeInterface $observed, DateTimeInterface $cutoff, DateTimeInterface $heartbeat): bool
    {
        return $observed >= $cutoff && $observed <= $heartbeat;
    }
}
