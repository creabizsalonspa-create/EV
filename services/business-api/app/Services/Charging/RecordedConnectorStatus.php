<?php

namespace App\Services\Charging;

/** Historical observations must not claim states from another wire protocol. */
final class RecordedConnectorStatus
{
    public static function report(string $protocol, mixed $status, mixed $error): ?string
    {
        $states = match ($protocol) {
            '1.6' => ['Available', 'Preparing', 'Charging', 'SuspendedEV', 'SuspendedEVSE', 'Finishing', 'Reserved', 'Unavailable', 'Faulted'],
            '2.0.1' => ['Available', 'Occupied', 'Reserved', 'Unavailable', 'Faulted'],
            default => [],
        };
        if (! in_array($status, $states, true) ||
            ($error !== null && (! is_string($error) || $error === '' || strlen($error) > 80))) {
            return null;
        }
        if ($protocol === '1.6' && $error === null) {
            return null;
        }

        return $error !== null && $error !== 'NoError' ? 'Faulted' : $status;
    }
}
