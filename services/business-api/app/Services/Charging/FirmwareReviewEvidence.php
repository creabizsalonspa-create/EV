<?php

namespace App\Services\Charging;

/** Preserve JSON types before associative decoding of firmware source evidence. */
final class FirmwareReviewEvidence
{
    public static function valid(object $data): bool
    {
        foreach (['ChargingStations', 'OCPPMessages'] as $field) {
            if (! property_exists($data, $field)) {
                continue;
            }
            $rows = $data->{$field};
            if (! is_array($rows)) {
                return false;
            }
            foreach ($rows as $row) {
                if (! $row instanceof \stdClass
                    || ! is_int($row->id ?? null) || $row->id < 1 || $row->id > 2147483647
                    || (property_exists($row, 'payload') && ! $row->payload instanceof \stdClass)) {
                    return false;
                }
            }
        }

        return true;
    }
}
