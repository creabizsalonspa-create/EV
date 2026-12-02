<?php

namespace App\Services\Charging;

/** A verified historical source row is never silently replaced or recreated. */
final class RiderSourceIdentity
{
    /** Distinguish JSON objects from lists before associative decoding loses that distinction. */
    public static function validLookupEnvelope(string $body): bool
    {
        try {
            $decoded = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (! $decoded instanceof \stdClass || ! ($decoded->data ?? null) instanceof \stdClass
            || ! is_array($decoded->data->Authorizations ?? null)
            || count($decoded->data->Authorizations) > 1) {
            return false;
        }
        foreach ($decoded->data->Authorizations as $row) {
            if (! $row instanceof \stdClass || ! is_int($row->id ?? null)
                || $row->id < 1 || $row->id > 2147483647
                || ! is_string($row->idToken ?? null) || ! is_string($row->idTokenType ?? null)
                || ! is_array($row->additionalInfo ?? null)
                || count($row->additionalInfo) < 1 || count($row->additionalInfo) > 2) {
                return false;
            }
            foreach ($row->additionalInfo as $marker) {
                if (! $marker instanceof \stdClass) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function matches(?int $recorded, ?array $observed, bool $retiring = false): bool
    {
        if ($recorded !== null && ($recorded <= 0 || $recorded > 2147483647)) {
            return false;
        }
        if ($observed === null) {
            return $retiring || $recorded === null;
        }
        $id = $observed['id'] ?? null;

        return is_int($id) && $id > 0 && $id <= 2147483647 && ($recorded === null || $id === $recorded);
    }
}
