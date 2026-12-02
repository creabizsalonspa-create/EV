<?php

namespace Tests\Unit;

use App\Services\Charging\RiderServiceCredential;
use PHPUnit\Framework\TestCase;

final class RiderServiceCredentialTest extends TestCase
{
    public function test_retirement_fingerprint_is_secret_scoped_and_domain_separated(): void
    {
        $secret = str_repeat('a', 64);
        $first = RiderServiceCredential::retirementFingerprint($secret);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $first);
        $this->assertSame($first, RiderServiceCredential::retirementFingerprint($secret));
        $this->assertNotSame($first, RiderServiceCredential::retirementFingerprint(str_repeat('b', 64)));
        $this->assertNotSame($first, RiderServiceCredential::fingerprint('rider-service', $secret));
        $this->assertNull(RiderServiceCredential::retirementFingerprint(str_repeat('a', 31)));
        $this->assertNull(RiderServiceCredential::retirementFingerprint(str_repeat('a', 257)));
    }

    public function test_rotation_and_exact_grant_lifetime(): void
    {
        $fp = RiderServiceCredential::fingerprint('rider-service', str_repeat('a', 64));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $fp);
        $claims = ['version' => 2, 'audience' => 'creabiz-rider-authorize', 'tenant_id' => 1,
            'issued_at' => 1000, 'expires_at' => 1120, 'credential_fingerprint' => $fp,
            'nonce' => '11111111-2222-4333-8444-555555555555'];
        foreach ([1000, 1050, 1119] as $now) {
            $this->assertTrue(RiderServiceCredential::valid($claims, $fp, $now));
        }
        foreach ([999, 1120, 1121] as $now) {
            $this->assertFalse(RiderServiceCredential::valid($claims, $fp, $now));
        }
        $this->assertFalse(RiderServiceCredential::valid($claims, RiderServiceCredential::fingerprint('rider-service', str_repeat('b', 64)), 1000));
        $this->assertFalse(RiderServiceCredential::valid($claims, RiderServiceCredential::fingerprint('another-service', str_repeat('a', 64)), 1000));
        foreach (['version' => 1, 'audience' => 'other', 'tenant_id' => '1', 'issued_at' => '1000',
            'expires_at' => 1121, 'credential_fingerprint' => [], 'nonce' => 'not-a-uuid'] as $key => $value) {
            $this->assertFalse(RiderServiceCredential::valid(array_replace($claims, [$key => $value]), $fp, 1000));
            $missing = $claims;
            unset($missing[$key]);
            $this->assertFalse(RiderServiceCredential::valid($missing, $fp, 1000));
        }
        foreach ([['', str_repeat('a', 64)], ['x y', str_repeat('a', 64)], ['rider', 'short'],
            ['rider', str_repeat('a', 257)]] as [$client, $secret]) {
            $this->assertNull(RiderServiceCredential::fingerprint($client, $secret));
        }
    }
}
