<?php

namespace Tests\Unit;

use App\Services\Charging\FaultComponentIdentity;
use PHPUnit\Framework\TestCase;

final class FaultComponentIdentityTest extends TestCase
{
    public function test_only_bounded_explicit_components_are_accepted(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach ([0, 1, 2147483647] as $evse) {
                foreach ([0, 1, 2147483647] as $connector) {
                    $this->assertSame([$evse, $connector], FaultComponentIdentity::fromEvent($protocol,
                        ['evseId' => $evse, 'connectorId' => $connector]));
                }
            }
            foreach ([-1, 2147483648, '1', 1.0, true, [], null] as $bad) {
                $this->assertNull(FaultComponentIdentity::fromEvent($protocol,
                    ['evseId' => 1, 'connectorId' => $bad]));
                $expected = $protocol === '1.6' && $bad === null ? [0, 1] : null;
                $this->assertSame($expected, FaultComponentIdentity::fromEvent($protocol,
                    ['evseId' => $bad, 'connectorId' => 1]));
            }
            $this->assertNull(FaultComponentIdentity::fromEvent($protocol, ['connectorId' => 1]));
            $this->assertNull(FaultComponentIdentity::fromEvent($protocol, ['evseId' => 1]));
        }
        $this->assertNull(FaultComponentIdentity::fromEvent('3.0', ['evseId' => 1, 'connectorId' => 1]));
    }
}
