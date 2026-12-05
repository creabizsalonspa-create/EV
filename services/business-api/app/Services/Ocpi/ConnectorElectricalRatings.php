<?php

namespace App\Services\Ocpi;

final class ConnectorElectricalRatings
{
    /** Preserve only bounded OCPI nameplate fields. No power is inferred. */
    public static function project(array $connector): array
    {
        $ratings = [];
        $format = $connector['format'] ?? null;
        if (in_array($format, ['SOCKET', 'CABLE'], true)) {
            $ratings['format'] = $format;
        }
        $powerType = $connector['power_type'] ?? null;
        if (in_array($powerType, ['AC_1_PHASE', 'AC_2_PHASE', 'AC_2_PHASE_SPLIT', 'AC_3_PHASE', 'DC'], true)) {
            $ratings['power_type'] = $powerType;
        }
        foreach (['max_voltage', 'max_amperage', 'max_electric_power'] as $field) {
            $value = $connector[$field] ?? null;
            if (is_int($value) && $value > 0 && $value <= 2147483647) {
                $ratings[$field] = $value;
            }
        }

        return $ratings;
    }
}
