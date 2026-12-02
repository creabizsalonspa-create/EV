<?php

namespace App\Services\Charging;

use Illuminate\Support\Facades\DB;

/** Short-lived service grants are bound to the current client credential. */
final class RiderServiceCredential
{
    public static function fingerprint(string $client, #[\SensitiveParameter] string $secret): ?string
    {
        if (! preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $client) || strlen($secret) < 32 || strlen($secret) > 256) {
            return null;
        }

        return hash_hmac('sha256', "creabiz-rider-grant-v2\n".$client, $secret);
    }

    /** Retirement follows the secret, not the mutable client label. */
    public static function retirementFingerprint(#[\SensitiveParameter] string $secret): ?string
    {
        return strlen($secret) >= 32 && strlen($secret) <= 256
            ? hash_hmac('sha256', 'creabiz-rider-retirement-v1', $secret) : null;
    }

    public static function requireActive(#[\SensitiveParameter] string $secret): void
    {
        $fingerprint = self::retirementFingerprint($secret);
        abort_unless($fingerprint !== null, 503, 'Rider service credential is unavailable.');
        abort_if(DB::table('rider_service_credential_retirements')->where('fingerprint', $fingerprint)->exists(),
            401, 'Rider service credential is retired.');
    }

    public static function valid(array $claims, string $fingerprint, int $now): bool
    {
        return ($claims['version'] ?? null) === 2
            && ($claims['audience'] ?? null) === 'creabiz-rider-authorize'
            && ($claims['tenant_id'] ?? null) === 1
            && is_string($claims['credential_fingerprint'] ?? null)
            && hash_equals($fingerprint, $claims['credential_fingerprint'])
            && is_int($claims['issued_at'] ?? null) && is_int($claims['expires_at'] ?? null)
            && $claims['issued_at'] <= $now && $claims['issued_at'] >= $now - 120
            && $claims['expires_at'] > $now && $claims['expires_at'] === $claims['issued_at'] + 120
            && is_string($claims['nonce'] ?? null)
            && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $claims['nonce']) === 1;
    }
}
