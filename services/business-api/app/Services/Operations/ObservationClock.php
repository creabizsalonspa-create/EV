<?php

namespace App\Services\Operations;

use Carbon\CarbonImmutable;
use Throwable;

/** Accept absolute database timestamps only; never infer a missing clock or normalize an impossible date. */
final class ObservationClock
{
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})[ T]([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,6})?(?:Z|([+-])([0-9]{2})(?::?([0-9]{2}))?)?\z/', $value, $parts)) {
            return null;
        }

        if (! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59
            || (int) ($parts[8] ?? 0) > 14 || (int) ($parts[9] ?? 0) > 59
            || ((int) ($parts[8] ?? 0) === 14 && (int) ($parts[9] ?? 0) !== 0)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
