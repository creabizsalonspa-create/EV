<?php

namespace App\Services\Charging;

/** An empty object or conflicting receipt must never prove an idle charger. */
final class ResetIdleProjection
{
    public static function decode(string $body): ?array
    {
        $envelope = SourceJson::decode($body, 2 * 1024 * 1024, 32);
        if (! $envelope instanceof \stdClass || property_exists($envelope, 'errors')
            || ! ($envelope->data ?? null) instanceof \stdClass) {
            return null;
        }
        foreach (get_object_vars($envelope->data) as $rows) {
            if (! is_array($rows)) {
                return null;
            }
            foreach ($rows as $row) {
                if (! $row instanceof \stdClass) {
                    return null;
                }
            }
        }

        return json_decode($body, true, 32, JSON_THROW_ON_ERROR)['data'];
    }
}
