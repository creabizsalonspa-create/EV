<?php

namespace Tests\Unit;

use App\Services\Charging\LiveObservationWindow;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class LiveObservationWindowTest extends TestCase
{
    public function test_observation_must_be_inside_the_read_window(): void
    {
        $cutoff = new DateTimeImmutable('2026-12-04T04:00:00Z');
        $asOf = new DateTimeImmutable('2026-12-04T04:05:00Z');

        foreach ([
            ['2026-12-04T03:59:59.999999Z', false],
            ['2026-12-04T04:00:00Z', true],
            ['2026-12-04T04:00:00.000001Z', true],
            ['2026-12-04T08:02:00+04:00', true],
            ['2026-12-03T23:04:00-05:00', true],
            ['2026-12-04T04:04:00Z', true],
            ['2026-12-04T04:04:00.000001Z', true],
            ['2026-12-04T04:05:00Z', true],
            ['2026-12-04T04:05:00.000001Z', false],
        ] as [$raw, $expected]) {
            $this->assertSame($expected, LiveObservationWindow::covers(
                new DateTimeImmutable($raw), $cutoff, $asOf));
        }
        $this->assertFalse(LiveObservationWindow::covers($cutoff, $cutoff, $cutoff->modify('-1 microsecond')));
    }
}
