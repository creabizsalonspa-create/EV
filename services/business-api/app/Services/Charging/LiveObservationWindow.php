<?php

namespace App\Services\Charging;

use DateTimeInterface;

/** A source observation must fall inside the fresh, authenticated read window. */
final class LiveObservationWindow
{
    public static function covers(DateTimeInterface $observed, DateTimeInterface $cutoff, DateTimeInterface $asOf): bool
    {
        return $observed >= $cutoff && $observed <= $asOf;
    }
}
