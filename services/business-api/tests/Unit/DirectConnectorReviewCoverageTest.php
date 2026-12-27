<?php

namespace Tests\Unit;

use App\Services\Charging\DirectConnectorReviewCoverage;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class DirectConnectorReviewCoverageTest extends TestCase
{
    private function fixture(): array
    {
        $hash = str_repeat('a', 64);
        $at = new DateTimeImmutable('2026-11-29T06:00:00Z');
        $inventory = $sources = $receipts = [];
        foreach ([1, 2] as $id) {
            $local = hash('sha256', (string) $id);
            $inventory[] = ['id' => $id, 'fingerprint' => $local];
            $sources[] = ['target' => '1:'.$id, 'database_id' => 10 + $id,
                'event_id' => 20 + $id, 'observed_at' => $at, 'state' => 'recent'];
            $receipts[] = ['connector_id' => $id, 'target' => '1:'.$id,
                'database_id' => 10 + $id, 'event_id' => 20 + $id,
                'registration_id' => 7, 'authority_epoch' => 2,
                'fingerprint' => $hash, 'connector_fingerprint' => $local, 'observed_at' => $at];
        }

        return [$inventory, $receipts, $sources, $hash];
    }

    private function check(array $fixture, string $expected): void
    {
        [$inventory, $receipts, $sources, $hash] = $fixture;
        $result = (new DirectConnectorReviewCoverage)->evaluate($inventory, $receipts, $sources, 7, 2, $hash, true);
        $this->assertSame($expected, $result['state']);
        $this->assertFalse($result['remote_control_authorized']);
        $this->assertFalse($result['charging_mapping_created']);
        $this->assertFalse($result['physical_availability_verified']);
    }

    public function test_receipt_event_identity_and_clock_cannot_be_reassigned(): void
    {
        $base = $this->fixture();
        $this->check($base, 'all_identities_reviewed');
        $new = $base;
        $new[2][0]['event_id'] = 30;
        $new[2][0]['observed_at'] = $new[2][0]['observed_at']->modify('+1 second');
        $this->check($new, 'all_identities_reviewed');
        foreach ([
            [2, 0, 'observed_at', $base[2][0]['observed_at']->modify('+1 second')],
            [2, 0, 'event_id', 22],
            [1, 0, 'event_id', 22],
            [2, 0, 'database_id', 2147483648],
            [2, 0, 'event_id', 2147483648],
            [1, 0, 'event_id', 0],
            [2, 0, 'target', '01:1'],
            [2, 0, 'target', '1:2147483648'],
            [2, 0, 'target', []],
            [1, 0, 'target', []],
            [2, 0, 'event_id', '21'],
            [2, 0, 'observed_at', '2026-11-29T06:00:00Z'],
        ] as [$group, $index, $field, $value]) {
            $candidate = $base;
            $candidate[$group][$index][$field] = $value;
            $this->check($candidate, 'requires_review');
        }
        foreach ([0, 1, 2] as $group) {
            $candidate = $base;
            $candidate[$group][0] = false;
            $this->check($candidate, 'requires_review');
        }
        $candidate = $base;
        unset($candidate[1][0]['event_id']);
        $this->check($candidate, 'requires_review');
        $candidate = $base;
        $candidate[2][0]['event_id'] = 30;
        $candidate[2][1]['event_id'] = 21;
        $this->check($candidate, 'requires_review');
    }
}
