<?php

namespace App\Services\Charging;

/** Normalize only explicitly supplied, bounded OCPP component identifiers. */
final class FaultComponentIdentity
{
    public static function fromEvent(string $protocol, array $event): ?array
    {
        if (! in_array($protocol, ['1.6', '2.0.1'], true)
            || ! array_key_exists('evseId', $event)) {
            return null;
        }
        $evse = $event['evseId'];
        if ($protocol === '1.6' && $evse === null) {
            $evse = 0;
        }
        $connector = $event['connectorId'] ?? null;

        return self::bounded($evse) && self::bounded($connector) ? [$evse, $connector] : null;
    }

    public static function bounded(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= 2147483647;
    }
}
