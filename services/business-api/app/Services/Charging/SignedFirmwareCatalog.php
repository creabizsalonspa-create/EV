<?php

namespace App\Services\Charging;

use Illuminate\Support\Facades\Storage;

/** Server-provisioned artifacts and independently configured certificate pins. */
class SignedFirmwareCatalog
{
    public function entries(): array
    {
        $root = realpath(config('csms.firmware_catalog_root'));
        if (! $root || ! is_file($root.'/catalog.json')) {
            return [];
        }
        $path = realpath($root.'/catalog.json');
        abort_unless($path && str_starts_with($path, $root.DIRECTORY_SEPARATOR), 503, 'Invalid configured firmware catalog.');
        // Read a single bounded snapshot; a size check followed by an
        // unbounded read cannot constrain a concurrently replaced catalog.
        $raw = @file_get_contents($path, false, null, 0, 262145);
        abort_unless(is_string($raw) && strlen($raw) <= 262144, 503, 'Firmware catalog is unavailable or too large.');
        $entries = SourceJson::decode($raw, 262144, 32);
        abort_unless(is_array($entries) && count($entries) <= 100, 503, 'Invalid configured firmware catalog.');
        foreach ($entries as $entry) {
            abort_unless($entry instanceof \stdClass && is_string($entry->key ?? null), 503, 'Invalid configured firmware catalog entry.');
            if (property_exists($entry, 'compatibility')) {
                $policy = $entry->compatibility;
                abort_unless($policy instanceof \stdClass
                    && is_array($policy->protocols ?? null)
                    && is_array($policy->from_versions ?? null), 422, 'Invalid configured firmware compatibility policy.');
            }
        }

        return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    }

    private function path(string $relative): string
    {
        abort_unless($relative !== '' && strlen($relative) <= 1024 && ! preg_match('/[\x00-\x1f\x7f]/', $relative), 422, 'Invalid configured artifact path.');
        $root = realpath(config('csms.firmware_catalog_root'));
        $path = $root ? realpath($root.'/'.$relative) : false;
        abort_unless($root && $path && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path), 422, 'Artifact must remain inside the configured private catalog.');

        return $path;
    }

    public function verify(string $key): array
    {
        $found = array_values(array_filter($this->entries(), fn ($v) => is_array($v) && ($v['key'] ?? null) === $key));
        abort_unless(count($found) === 1, 404, 'One configured release is required.');
        $v = $found[0];
        foreach (['version', 'manufacturer', 'model'] as $field) {
            abort_unless(is_string($v[$field] ?? null) && strlen($v[$field]) >= 1 && strlen($v[$field]) <= 80, 422, 'Invalid configured release metadata.');
        }
        abort_unless(is_string($v['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $v['sha256']), 422);
        abort_unless(is_string($v['file'] ?? null) && is_string($v['certificate'] ?? null), 422, 'Invalid configured artifact path.');
        $file = $this->path($v['file']);
        $size = filesize($file);
        abort_unless($size > 0 && $size <= 16 * 1024 * 1024, 413, 'Supported firmware artifacts are bounded to16MiB.');
        $certPath = $this->path($v['certificate']);
        // Read a bounded certificate snapshot even if the file changes after path resolution.
        $cert = @file_get_contents($certPath, false, null, 0, 5501);
        abort_unless(is_string($cert) && strlen($cert) <= 5500, 422, 'Signing certificate exceeds its bound or is unavailable.');
        abort_unless(preg_match('/\A-----BEGIN CERTIFICATE-----\s+[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----\s*\z/D', $cert), 422, 'One public signing certificate is required.');
        $parsed = openssl_x509_parse($cert);
        $fingerprint = openssl_x509_fingerprint($cert, 'sha256');
        $pins = array_filter(array_map('strtolower', config('csms.firmware_signer_pins', [])));
        abort_unless(is_array($parsed) && is_string($fingerprint) && in_array(strtolower($fingerprint), $pins, true) && ($parsed['validFrom_time_t'] ?? PHP_INT_MAX) <= time() && ($parsed['validTo_time_t'] ?? 0) > time(), 422, 'A current independently trusted signing certificate is required.');
        $signature = $v['signature'] ?? null;
        $raw = is_string($signature) ? base64_decode($signature, true) : false;
        abort_unless(is_string($signature) && strlen($signature) <= 800 && $raw !== false && strlen($raw) > 0, 422, 'Valid firmware signature is required.');
        $bytes = FirmwareArtifact::read($file, $size, $v['sha256']);
        abort_unless($bytes !== null && openssl_verify($bytes, $raw, $cert, OPENSSL_ALGO_SHA256) === 1, 422, 'Firmware bytes or signature failed verification.');
        $compatibility = app(FirmwareCompatibility::class)->catalog($v, $cert);
        $path = 'firmware/releases/'.$v['sha256'].'.bin';
        if (Storage::disk('local')->exists($path)) {
            abort_unless(FirmwareArtifact::read(Storage::disk('local')->path($path), $size, $v['sha256']) !== null, 409, 'Stored firmware changed.');
        } else {
            abort_unless(Storage::disk('local')->put($path, $bytes), 503, 'Private firmware storage is unavailable.');
        }

        return $compatibility + ['catalog_key' => $key, 'version' => $v['version'], 'manufacturer' => $v['manufacturer'], 'model' => $v['model'], 'sha256' => $v['sha256'], 'size' => $size, 'signer_fingerprint' => strtolower($fingerprint), 'signing_certificate' => $cert, 'signature' => $signature];
    }
}
