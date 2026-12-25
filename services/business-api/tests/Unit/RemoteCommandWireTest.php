<?php

namespace Tests\Unit;

use App\Services\Charging\RemoteCommandWire;
use PHPUnit\Framework\TestCase;

final class RemoteCommandWireTest extends TestCase
{
    public function test_exact_protocol_wire_contracts(): void
    {
        $this->assertSame(['action' => 'remoteStartTransaction', 'payload' => ['idTag' => 'EV-SIMULATOR', 'connectorId' => 3]],
            RemoteCommandWire::build('1.6', 'start', 7, [], 3, 0));
        $this->assertSame(['action' => 'requestStartTransaction', 'payload' => ['idToken' => ['idToken' => 'EV-7', 'type' => 'Central'],
            'remoteStartId' => 7, 'evseId' => 2]], RemoteCommandWire::build('2.0.1', 'start', 7, ['session_id' => 4, 'id_token' => 'EV-7'], 3, 2));
        $this->assertSame(['action' => 'remoteStopTransaction', 'payload' => ['transactionId' => 2147483647]],
            RemoteCommandWire::build('1.6', 'stop', 7, ['transaction_id' => '2147483647'], 3, 0));
        $this->assertSame(['action' => 'requestStopTransaction', 'payload' => ['transactionId' => 'abc-123']],
            RemoteCommandWire::build('2.0.1', 'stop', 7, ['transaction_id' => 'abc-123'], 3, 2));
    }

    public function test_session_tokens_cannot_be_retargeted_or_downgraded(): void
    {
        $token = 'EV-0123456789ABCDEF';
        $digest = hash('sha256', $token);
        $nonce = '11111111-2222-4333-8444-555555555555';
        $this->assertTrue(RemoteCommandWire::matchesSessionToken(7, 'EV-SIM-7', null, null));
        $this->assertTrue(RemoteCommandWire::matchesSessionToken(7, $token, $digest, $nonce));
        foreach ([
            [7, 'EV-SIM-8', null, null], [7, 'EV-SIMULATOR', null, null],
            [7, null, null, null], [0, 'EV-SIM-0', null, null],
            [7, $token, null, null], [7, $token, $digest, null],
            [7, $token, null, $nonce], [7, $token, $digest, 'invalid'],
            [7, $token, strtoupper($digest), $nonce],
            [7, 'EV-FFFFFFFFFFFFFFFF', $digest, $nonce],
            [7, 'EV-SIM-7', hash('sha256', 'EV-SIM-7'), $nonce],
        ] as [$id, $tag, $hash, $registration]) {
            $this->assertFalse(RemoteCommandWire::matchesSessionToken($id, $tag, $hash, $registration));
        }
    }

    public function test_malformed_intents_cannot_become_transport_commands(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['reset', '', 'START'] as $action) {
                $this->assertNull(RemoteCommandWire::build($protocol, $action, 7, ['transaction_id' => '123'], 1, 1));
            }
            foreach ([null, '', false, 123, [], "bad\nvalue", str_repeat('a', 37)] as $token) {
                $this->assertNull(RemoteCommandWire::build($protocol, 'start', 7, ['id_token' => $token], 1, 1));
            }
            $this->assertNull(RemoteCommandWire::build($protocol, 'start', 7, ['session_id' => 3], 1, 1));
            foreach ([0, -1, 2147483648] as $id) {
                $this->assertNull(RemoteCommandWire::build($protocol, 'start', $id, [], 1, 1));
                $this->assertNull(RemoteCommandWire::build($protocol, 'start', 7, [], $id, 1));
            }
        }
        $this->assertNull(RemoteCommandWire::build('1.6', 'start', 7, ['id_token' => str_repeat('a', 21)], 1, 0));
        $this->assertNull(RemoteCommandWire::build('2.0.1', 'start', 7, [], 1, 0));
        $this->assertNull(RemoteCommandWire::build('2.0.1', 'start', 7, [], 1, 2147483648));
        $this->assertNull(RemoteCommandWire::build('3.0', 'start', 7, [], 1, 1));
        foreach (['01', 1, '2147483648', '', null] as $id) {
            $this->assertNull(RemoteCommandWire::build('1.6', 'stop', 7, ['transaction_id' => $id], 1, 0));
        }
        foreach ([1, '', null, "bad\nid", str_repeat('a', 37)] as $id) {
            $this->assertNull(RemoteCommandWire::build('2.0.1', 'stop', 7, ['transaction_id' => $id], 1, 1));
        }
    }
}
