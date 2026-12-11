<?php

namespace Tests\Unit;

use App\Services\Charging\SessionMeterBaseline;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class SessionMeterBaselineTest extends TestCase
{
    public function test_meter_baseline_must_be_complete_and_consistent(): void
    {
        $time = new DateTimeImmutable('2026-12-04T04:00:00Z');
        $link = (object) ['meter_start_wh' => 1000, 'last_meter_wh' => 1500,
            'last_sequence' => 1, 'started_at' => $time, 'last_event_at' => $time->modify('+1 second')];
        $session = (object) ['energy_wh' => 500, 'status' => 'charging', 'stopped_at' => null, 'total_minor' => null];
        $this->assertTrue(SessionMeterBaseline::valid($link, $session));
        $this->assertTrue(SessionMeterBaseline::valid($link, (object) array_replace((array) $session, ['status' => 'stopping'])));
        foreach ([
            ['meter_start_wh' => null], ['last_meter_wh' => null],
            ['meter_start_wh' => 1600], ['last_meter_wh' => 1400],
            ['last_sequence' => -1], ['last_sequence' => '1'],
            ['started_at' => null], ['last_event_at' => null],
            ['last_event_at' => $time->modify('-1 second')],
        ] as $patch) {
            $this->assertFalse(SessionMeterBaseline::valid((object) array_replace((array) $link, $patch), $session));
        }
        foreach ([
            ['energy_wh' => 0], ['energy_wh' => '500'], ['status' => 'stopped'],
            ['status' => 'pending_start'], ['stopped_at' => $time], ['total_minor' => 0],
        ] as $patch) {
            $this->assertFalse(SessionMeterBaseline::valid($link, (object) array_replace((array) $session, $patch)));
        }
        $link->last_meter_wh = 1001000;
        $session->energy_wh = 1000000;
        $this->assertTrue(SessionMeterBaseline::valid($link, $session));
        $link->last_meter_wh++;
        $session->energy_wh++;
        $this->assertFalse(SessionMeterBaseline::valid($link, $session));
    }
}
