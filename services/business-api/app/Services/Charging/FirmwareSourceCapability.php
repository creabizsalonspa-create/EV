<?php

namespace App\Services\Charging;

/** Verify the exact typed capability receipt before authorizing a firmware operation. */
final class FirmwareSourceCapability
{
    public static function valid(string $body, string $protocol, string $nonce, #[\SensitiveParameter] string $secret): bool
    {
        $receipt = SourceJson::decode($body, 32768, 16);
        if (! $receipt instanceof \stdClass || property_exists($receipt, 'errors')
            || ($receipt->ready ?? null) !== true || ($receipt->tenant_id ?? null) !== 1
            || ! is_array($receipt->signed_firmware_protocols ?? null)
            || ! is_string($receipt->firmware_proof ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/D', $receipt->firmware_proof)
            || strlen($secret) < 32) {
            return false;
        }
        $protocols = $receipt->signed_firmware_protocols;
        if (count($protocols) < 1 || count($protocols) > 2) {
            return false;
        }
        foreach ($protocols as $supported) {
            if (! in_array($supported, ['1.6', '2.0.1'], true)) {
                return false;
            }
        }

        return count(array_unique($protocols)) === count($protocols)
            && in_array($protocol, $protocols, true)
            && hash_equals(hash_hmac('sha256', "creabiz-firmware-capability-v2\n".$nonce."\ntrue\n1\n".implode(',', $protocols), $secret), $receipt->firmware_proof);
    }
}
