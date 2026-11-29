<?php

namespace App\Services\Discovery;

use Throwable;

/** Bind a short-lived licensed sample to its original query and credential. */
final class LicensedCacheEnvelope
{
    public const TTL_SECONDS = 300;

    public static function seal(array $sample, string $identity, string $credential, int $issuedAt): array
    {
        return [
            'issued_at' => $issuedAt,
            'sample' => $sample,
            'mac' => self::mac($sample, $identity, $credential, $issuedAt),
        ];
    }

    public static function open(mixed $envelope, string $identity, string $credential, int $now): array
    {
        if (! is_array($envelope) || count($envelope) !== 3
            || ! is_array($envelope['sample'] ?? null)
            || ! is_int($envelope['issued_at'] ?? null)
            || $envelope['issued_at'] < 0 || $envelope['issued_at'] > $now
            || $now - $envelope['issued_at'] >= self::TTL_SECONDS
            || ! is_string($envelope['mac'] ?? null)) {
            throw new LookupFailure('invalid_response', 503);
        }
        try {
            $expected = self::mac($envelope['sample'], $identity, $credential, $envelope['issued_at']);
            if (hash_equals($expected, $envelope['mac'])) {
                return $envelope['sample'];
            }
        } catch (Throwable) {
            // Do not disclose malformed cached content or credential material.
        }

        throw new LookupFailure('invalid_response', 503);
    }

    private static function mac(array $sample, string $identity, string $credential, int $issuedAt): string
    {
        return hash_hmac('sha256', json_encode([
            'ocm-discovery-cache-v1', $identity, $issuedAt, $sample,
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $credential);
    }
}
