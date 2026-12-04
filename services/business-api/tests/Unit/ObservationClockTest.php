<?php

namespace Tests\Unit;

use App\Services\Operations\ObservationClock;
use PHPUnit\Framework\TestCase;

final class ObservationClockTest extends TestCase
{
    public function test_absolute_database_timestamps_preserve_the_same_utc_instant(): void
    {
        foreach (['2026-11-29T00:00:00Z', '2026-11-29 00:00:00', '2026-11-29 04:00:00+04', '2026-11-29T04:00:00+04:00', '2026-11-28 19:00:00-0500'] as $value) {
            $this->assertSame('2026-11-29T00:00:00.000000Z', ObservationClock::parse($value)?->toISOString(), $value);
        }
        $this->assertSame('2024-02-29T00:00:00.123456Z', ObservationClock::parse('2024-02-29 00:00:00.123456+00')?->toISOString());
    }

    public function test_invalid_and_relative_observations_never_become_recent_or_resolved_evidence(): void
    {
        foreach ([null, false, 0, [], '', 'now', 'yesterday', '2026-02-30T00:00:00Z', '2026-00-01 00:00:00', '2026-11-29T24:00:00Z', '2026-11-29T00:60:00Z', '2026-11-29T00:00:60Z', '2026-11-29T00:00:00+15:00', '2026-11-29T00:00:00+14:01', '2026-11-29T00:00:00+01:99', '2026-11-29T00:00:00.1234567Z', ' 2026-11-29T00:00:00Z'] as $value) {
            $this->assertNull(ObservationClock::parse($value));
        }
    }
}
