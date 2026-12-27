<?php

namespace App\Services\Ocpi;

final class EvseCapabilityProjection
{
    private const VALUES = [
        'CHARGING_PROFILE_CAPABLE', 'CHARGING_PREFERENCES_CAPABLE', 'CHIP_CARD_SUPPORT',
        'CONTACTLESS_CARD_SUPPORT', 'CREDIT_CARD_PAYABLE', 'DEBIT_CARD_PAYABLE',
        'PED_TERMINAL', 'REMOTE_START_STOP_CAPABLE', 'RESERVABLE', 'RFID_READER',
        'START_SESSION_CONNECTOR_REQUIRED', 'TOKEN_GROUP_CAPABLE', 'UNLOCK_CAPABLE',
    ];

    /** Partner-reported metadata only; these values never grant an action. */
    public static function project(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > count(self::VALUES)) {
            return [];
        }
        $capabilities = array_values(array_unique(array_filter(
            $value,
            static fn ($capability) => is_string($capability)
                && in_array($capability, self::VALUES, true),
        )));
        sort($capabilities, SORT_STRING);

        return $capabilities;
    }
}
