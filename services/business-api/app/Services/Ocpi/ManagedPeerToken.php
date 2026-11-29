<?php

namespace App\Services\Ocpi;

/** OCPI managed peer token material, never an application response field. */
final class ManagedPeerToken
{
    public static function valid(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[\x21-\x7e]{1,64}$/D', $token) === 1;
    }

    public static function authorization(mixed $token): string
    {
        if (! self::valid($token)) {
            throw new OcpiException('Managed partner credentials require reconciliation.');
        }

        return base64_encode($token);
    }
}
