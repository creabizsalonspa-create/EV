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
}
