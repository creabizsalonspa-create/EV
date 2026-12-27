<?php

namespace Tests\Unit;

use App\Services\Charging\PilotObservationWindow;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PilotObservationWindowTest extends TestCase
{
    public function test_only_the_same_absolute_message_watermark_is_stable(): void
    {
        $before = new DateTimeImmutable('2026-11-28T12:00:00.000001Z');
        $same = new DateTimeImmutable('2026-11-28T16:00:00.000001+04:00');
        $later = new DateTimeImmutable('2026-11-28T12:00:00.000002Z');
        $older = new DateTimeImmutable('2026-11-28T12:00:00Z');
        $this->assertTrue(PilotObservationWindow::stable($before, $same));
        $this->assertFalse(PilotObservationWindow::stable($before, $later));
        $this->assertFalse(PilotObservationWindow::stable($before, $older));
        $this->assertFalse(PilotObservationWindow::stable(null, $same));
    }
}
