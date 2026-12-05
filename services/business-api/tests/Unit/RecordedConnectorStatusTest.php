<?php

namespace Tests\Unit;

use App\Services\Charging\RecordedConnectorStatus;
use PHPUnit\Framework\TestCase;

final class RecordedConnectorStatusTest extends TestCase
{
    public function test_wire_vocabularies_are_not_interchangeable(): void
    {
        foreach (['Preparing', 'Charging', 'SuspendedEV', 'SuspendedEVSE', 'Finishing'] as $state) {
            $this->assertSame($state, RecordedConnectorStatus::report('1.6', $state, 'NoError'));
            $this->assertNull(RecordedConnectorStatus::report('2.0.1', $state, null));
        }
        $this->assertNull(RecordedConnectorStatus::report('1.6', 'Occupied', 'NoError'));
        $this->assertSame('Occupied', RecordedConnectorStatus::report('2.0.1', 'Occupied', null));
        $this->assertNull(RecordedConnectorStatus::report('unknown', 'Available', 'NoError'));
    }

    public function test_missing_and_malformed_fault_codes_cannot_become_healthy(): void
    {
        foreach (['Available', 'Charging', 'Reserved', 'Unavailable', 'Faulted'] as $state) {
            $this->assertNull(RecordedConnectorStatus::report('1.6', $state, null));
        }
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['', str_repeat('x', 81), [], 1, false] as $error) {
                $this->assertNull(RecordedConnectorStatus::report($protocol, 'Available', $error));
            }
            $this->assertSame('Faulted', RecordedConnectorStatus::report($protocol, 'Available', 'GroundFailure'));
            $this->assertSame('Available', RecordedConnectorStatus::report($protocol, 'Available', 'NoError'));
        }
        $this->assertSame('Available', RecordedConnectorStatus::report('2.0.1', 'Available', null));
    }
}
