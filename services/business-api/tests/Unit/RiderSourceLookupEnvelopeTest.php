<?php

namespace Tests\Unit;

use App\Services\Charging\RiderSourceIdentity;
use PHPUnit\Framework\TestCase;

final class RiderSourceLookupEnvelopeTest extends TestCase
{
    public function test_only_typed_source_lists_can_establish_absence_or_identity(): void
    {
        $this->assertTrue(RiderSourceIdentity::validLookupEnvelope('{"data":{"Authorizations":[]}}'));
        $row = ['id' => 1, 'idToken' => 'ABC123', 'idTokenType' => 'Central',
            'additionalInfo' => [['type' => 'CREABIZ_RIDER', 'additionalIdToken' => 'nonce']]];
        $envelope = fn ($value) => json_encode(['data' => ['Authorizations' => $value]], JSON_THROW_ON_ERROR);
        $this->assertTrue(RiderSourceIdentity::validLookupEnvelope($envelope([$row])));
        foreach ([null, new \stdClass(), (object) ['0' => $row], [$row, $row], [null],
            [array_replace($row, ['id' => 2147483648])], [array_replace($row, ['id' => '1'])],
            [array_replace($row, ['additionalInfo' => (object) $row['additionalInfo']])],
            [array_replace($row, ['additionalInfo' => [['CREABIZ_RIDER', 'nonce']]])]] as $invalid) {
            $this->assertFalse(RiderSourceIdentity::validLookupEnvelope($envelope($invalid)));
        }
        $this->assertFalse(RiderSourceIdentity::validLookupEnvelope('{invalid'));
        $this->assertFalse(RiderSourceIdentity::matches(null, ['id' => 2147483648]));
        $this->assertTrue(RiderSourceIdentity::matches(2147483647, ['id' => 2147483647]));
    }

    public function test_duplicate_source_members_cannot_establish_absence_or_identity(): void
    {
        foreach ([
            '{"data":{"Authorizations":[{}],"Authorizations":[]}}',
            '{"data":{"Authorizations":[{}],"\\u0041uthorizations":[]}}',
            '{"data":{},"\\u0064ata":{"Authorizations":[]}}',
            '{"data":{"Authorizations":[{"id":7,"id":1,"idToken":"ABC123","idTokenType":"Central","additionalInfo":[{}]}]}}',
            '{"data":{"Authorizations":[{"id":1,"idToken":"ABC123","idTokenType":"Central","additionalInfo":[{"type":"other","\\u0074ype":"CREABIZ_RIDER"}]}]}}',
        ] as $raw) {
            $this->assertFalse(RiderSourceIdentity::validLookupEnvelope($raw));
        }
        $this->assertFalse(RiderSourceIdentity::validLookupEnvelope('{"data":{"Authorizations":[]},"padding":"'.str_repeat('a', 65536).'"}'));
        $this->assertTrue(RiderSourceIdentity::validLookupEnvelope('{"data":{"Authorizations":[]}}'));
        $this->assertTrue(RiderSourceIdentity::validLookupEnvelope('{"data":{"Authorizations":[{"id":1,"idToken":"ABC123","idTokenType":"Central","additionalInfo":[{"type":"a"},{"type":"b"}]}]}}'));
    }
}
