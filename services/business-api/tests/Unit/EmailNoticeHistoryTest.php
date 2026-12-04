<?php

namespace Tests\Unit;

use App\Services\Notifications\EmailNoticeHistory;
use PHPUnit\Framework\TestCase;

class EmailNoticeHistoryTest extends TestCase
{
    public function test_projection_preserves_known_states_and_redacts_corrupt_evidence(): void
    {
        $observedAt = new \DateTimeImmutable('2026-11-28T04:30:00Z');
        $row = ['id' => '12345678-1234-4234-8234-123456789abc', 'state' => 'queued',
            'failure_code' => null, 'evidence' => 'SIMULATED_EMAIL_HANDOFF',
            'created_at' => '2026-11-28 04:00:00', 'claimed_at' => null, 'completed_at' => null];
        foreach ([
            [],
            ['state' => 'handed_off', 'claimed_at' => '2026-11-28 04:00:01', 'completed_at' => '2026-11-28 05:30:00+01:00'],
            ['state' => 'claimed', 'claimed_at' => '2026-11-28 04:00:01+00'],
            ['state' => 'handed_off', 'claimed_at' => '2026-11-28 05:00:01+01:00', 'completed_at' => '2026-11-28 04:00:02Z'],
            ['state' => 'cancelled', 'failure_code' => 'user_opted_out', 'completed_at' => '2026-11-28 04:00:02'],
            ['state' => 'outcome_unknown', 'failure_code' => 'interrupted_handoff_unknown', 'completed_at' => '2026-11-28 04:20:02'],
            ['state' => 'outcome_unknown', 'failure_code' => 'interrupted_handoff_unknown', 'claimed_at' => '2026-11-28 05:00:02+01:00', 'completed_at' => '2026-11-28 04:15:02Z'],
            ['state' => 'outcome_unknown', 'failure_code' => 'transport_outcome_unknown', 'claimed_at' => '2026-11-28 04:00:01', 'completed_at' => '2026-11-28 04:00:02'],
            ['state' => 'cancelled', 'failure_code' => 'consent_or_visibility_changed', 'claimed_at' => '2026-11-28 04:00:01', 'completed_at' => '2026-11-28 04:00:02'],
        ] as $changes) {
            $input = array_replace($row, $changes);
            $this->assertSame($input, EmailNoticeHistory::project((object) $input, $observedAt));
        }
        foreach ([
            ['id' => 'PRIVATE-ID'], ['state' => 'delivered'], ['evidence' => 'PRIVATE-EVIDENCE'],
            ['failure_code' => 'PRIVATE-ERROR'], ['created_at' => '2026-02-30 04:00:00'],
            ['created_at' => 'PRIVATE-CLOCK'], ['state' => 'handed_off'],
            ['claimed_at' => 'PRIVATE-CLOCK'], ['completed_at' => '2026-11-28 04:00:02'],
            ['state' => 'claimed'],
            ['state' => 'claimed', 'claimed_at' => '2026-11-28 04:00:01+01:00'],
            ['state' => 'handed_off', 'claimed_at' => '2026-11-28 04:00:03', 'completed_at' => '2026-11-28 04:00:02'],
            ['state' => 'cancelled', 'failure_code' => 'user_opted_out', 'completed_at' => '2026-11-28 03:59:59'],
            ['state' => 'cancelled', 'failure_code' => 'user_opted_out', 'claimed_at' => '2026-11-28 04:00:01', 'completed_at' => '2026-11-28 04:00:02'],
            ['state' => 'outcome_unknown', 'failure_code' => 'transport_outcome_unknown', 'completed_at' => '2026-11-28 04:00:02'],
            ['state' => 'outcome_unknown', 'failure_code' => 'interrupted_handoff_unknown', 'claimed_at' => '2026-11-28 04:00:01', 'completed_at' => '2026-11-28 04:15:00'],
            ['state' => 'outcome_unknown', 'failure_code' => 'interrupted_handoff_unknown', 'completed_at' => '2026-11-28 04:14:59'],
            ['created_at' => '2026-11-28 04:00:00+14:01'],
            ['created_at' => '2026-11-28 04:00:00-1430'],
            ['created_at' => '2026-11-28 04:30:00.000001Z'],
            ['state' => 'claimed', 'claimed_at' => '2026-11-28 05:30:01+01:00'],
            ['state' => 'handed_off', 'claimed_at' => '2026-11-28 04:00:01', 'completed_at' => '2026-11-28 04:30:01Z'],
        ] as $changes) {
            $projected = EmailNoticeHistory::project((object) array_replace($row, $changes), $observedAt);
            $this->assertSame('review_required', $projected['state']);
            $this->assertNull($projected['evidence']);
            $this->assertNull($projected['failure_code']);
            $this->assertStringNotContainsString('PRIVATE-', json_encode($projected, JSON_THROW_ON_ERROR));
        }
    }
}
