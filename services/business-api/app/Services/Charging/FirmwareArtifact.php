<?php

namespace App\Services\Charging;

/** Return one bounded byte snapshot, never a path to be reopened after verification. */
final class FirmwareArtifact
{
    public const LIMIT = 16 * 1024 * 1024;

    public static function read(string $path, int $size, string $digest): ?string
    {
        if ($size < 1 || $size > self::LIMIT || ! preg_match('/^[a-f0-9]{64}$/D', $digest) || ! is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, $size + 1);
        if (! is_string($bytes) || strlen($bytes) !== $size || ! hash_equals($digest, hash('sha256', $bytes))) {
            return null;
        }

        return $bytes;
    }
}
