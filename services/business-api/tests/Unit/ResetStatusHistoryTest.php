<?php

namespace Tests\Unit;

use App\Services\Charging\ResetStatusHistory;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ResetStatusHistoryTest extends TestCase
{
    public function test_older_conflict_is_not_hidden_by_newest_observation_or_interleaving(): void
    {
        $history = new ResetStatusHistory;
        $new = new DateTimeImmutable('2026-01-01T12:00:01Z');
        $old = new DateTimeImmutable('2026-01-01T12:00:00Z');
        $this->assertTrue($history->observe(7, $new, 'Available', 'NoError'));
        $this->assertTrue($history->observe(7, $old, 'Faulted', 'GroundFailure'));
        $this->assertTrue($history->observe(8, $old, 'Available', 'NoError'));
        $this->assertFalse($history->observe(7, $old, 'Available', 'NoError'));
        $this->assertFalse($history->observe(7, $old, 'Faulted', 'OtherError'));
        $this->assertTrue($history->observe(7, $old, 'Faulted', 'GroundFailure'));
    }

    public function test_equal_absolute_instants_and_chronological_transitions(): void
    {
        $history = new ResetStatusHistory;
        $new = new DateTimeImmutable('2026-01-01T12:00:01.000001Z');
        $same = new DateTimeImmutable('2026-01-01T16:00:01.000001+04:00');
        $old = new DateTimeImmutable('2026-01-01T12:00:01Z');
        $this->assertTrue($history->observe(1, $new, 'Available', null));
        $this->assertTrue($history->observe(1, $same, 'Available', null));
        $this->assertFalse($history->observe(1, $same, 'Available', 'NoError'));
        $this->assertTrue($history->observe(1, $old, 'Faulted', null));
        $this->assertFalse($history->observe(1, $new, 'Available', null));
        $this->assertTrue($history->observe(2, $new, 'Available', null));
    }
}
