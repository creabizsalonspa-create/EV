<?php

namespace Tests\Unit;

use App\Services\Charging\ObservedStatusTimeline;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ObservedStatusTimelineTest extends TestCase
{
    public function test_exact_instants_preserve_fractional_seconds_and_offsets(): void
    {
        $first = ObservedStatusTimeline::instant(new DateTimeImmutable('2026-11-28T12:00:00.900000Z'));
        $same = ObservedStatusTimeline::instant(new DateTimeImmutable('2026-11-28T16:00:00.900000+04:00'));
        $next = ObservedStatusTimeline::instant(new DateTimeImmutable('2026-11-28T12:00:01.100000Z'));
        $this->assertSame($first, $same);
        $this->assertSame(200000, $next - $first);
    }

    public function test_only_whole_elapsed_seconds_per_status_are_counted(): void
    {
        $this->assertSame([], ObservedStatusTimeline::durations([900000 => 'Available', 1100000 => 'Faulted'], 0, 2000000, 300));
        $this->assertSame(['Available' => 1], ObservedStatusTimeline::durations([100000 => 'Available', 800000 => 'Unknown', 1000000 => 'Available', 1700000 => 'Unknown'], 0, 2000000, 300));
        $this->assertSame(['Charging' => 300], ObservedStatusTimeline::durations([900000 => 'Charging'], 0, 400000000, 300));
        $this->assertSame(['Available' => 200], ObservedStatusTimeline::durations([-100000000 => 'Available'], 0, 86400000000, 300));
        $this->assertSame([], ObservedStatusTimeline::durations([250000 => 'Available'], -86400000000, 0, 300));
        $this->assertSame(['Faulted' => 1], ObservedStatusTimeline::durations([0 => 'Unknown', 1000000 => 'Faulted'], 0, 2000000, 300));
    }
}
