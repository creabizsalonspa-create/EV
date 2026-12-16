<?php

namespace Tests\Unit;

use App\Services\Charging\ChargerCertificateVerifier;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ManagedCertificateValidityTest extends TestCase
{
    public function test_stored_lifetime_must_match_the_verified_certificate_instant(): void
    {
        $verified = [
            'not_before' => new DateTimeImmutable('2026-12-01T01:02:03Z'),
            'not_after' => new DateTimeImmutable('2026-12-10T01:02:03Z'),
        ];
        $stored = (object) [
            'not_before' => '2026-12-01 01:02:03',
            'not_after' => '2026-12-10 01:02:03',
        ];
        $this->assertTrue(ChargerCertificateVerifier::matchesValidity($stored, $verified));
        $this->assertTrue(ChargerCertificateVerifier::matchesValidity((object) [
            'not_before' => '2026-12-01T05:02:03+04:00',
            'not_after' => '2026-12-09T20:02:03-05:00',
        ], $verified));

        foreach (['not_before', 'not_after'] as $field) {
            foreach ([null, 123, 'now', '2026-02-30 01:02:03', '2026-12-11 01:02:03',
                '2026-12-01 01:02:03.000001', '2026-12-10 01:02:03.000001'] as $invalid) {
                $changed = clone $stored;
                $changed->$field = $invalid;
                $this->assertFalse(ChargerCertificateVerifier::matchesValidity($changed, $verified));
            }
            $changed = $verified;
            $changed[$field] = $changed[$field]->format(DATE_ATOM);
            $this->assertFalse(ChargerCertificateVerifier::matchesValidity($stored, $changed));
        }
        $this->assertFalse(ChargerCertificateVerifier::matchesValidity((object) [
            'not_before' => $stored->not_after, 'not_after' => $stored->not_before,
        ], $verified));
        $this->assertFalse(ChargerCertificateVerifier::matchesValidity($stored, []));
    }
}
