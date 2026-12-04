<?php

namespace Tests\Unit;

use App\Services\Charging\FirmwareArtifact;
use PHPUnit\Framework\TestCase;

final class FirmwareArtifactTest extends TestCase
{
    public function test_exact_bounded_snapshot_is_the_only_eligible_artifact(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'firmware-snapshot-');
        try {
            $bytes = "synthetic\0signed\xff";
            $digest = hash('sha256', $bytes);
            file_put_contents($path, $bytes);
            $snapshot = FirmwareArtifact::read($path, strlen($bytes), $digest);
            $this->assertSame($bytes, $snapshot);
            foreach ([0, -1, strlen($bytes) - 1, strlen($bytes) + 1, FirmwareArtifact::LIMIT + 1] as $size) {
                $this->assertNull(FirmwareArtifact::read($path, $size, $digest));
            }
            $this->assertNull(FirmwareArtifact::read($path, strlen($bytes), str_repeat('a', 64)));
            $this->assertNull(FirmwareArtifact::read($path, strlen($bytes), strtoupper($digest)));
            file_put_contents($path, $bytes.'extra');
            $this->assertNull(FirmwareArtifact::read($path, strlen($bytes), $digest));
            file_put_contents($path, str_repeat('x', strlen($bytes)));
            $this->assertNull(FirmwareArtifact::read($path, strlen($bytes), $digest));
            $this->assertSame($bytes, $snapshot);
            unlink($path);
            $this->assertNull(FirmwareArtifact::read($path, strlen($bytes), $digest));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
