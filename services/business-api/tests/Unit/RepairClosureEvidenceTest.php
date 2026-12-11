<?php

namespace Tests\Unit;

use App\Services\Charging\RepairClosureEvidence;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class RepairClosureEvidenceTest extends TestCase
{
    public function test_closure_snapshot_requires_coherent_bounded_recovery_and_does_not_expose_digests(): void
    {
        $generation = str_repeat('a', 64);
        $now = new DateTimeImmutable('2026-12-04T04:05:00Z');
        $row = fn (int $id, string $at) => (object) [
            'source_generation' => $generation, 'source_event_id' => $id,
            'fingerprint' => hash('sha256', (string) $id), 'occurred_at' => $at,
        ];
        $fault = $row(1, '2026-12-04T04:00:00Z');
        $recovery = $row(2, '2026-12-04T08:01:00+04:00');
        $latest = $row(3, '2026-12-04T04:04:00Z');
        $receipt = RepairClosureEvidence::capture($generation, $fault, $recovery, $latest, $now);
        $this->assertNotNull($receipt);
        $view = RepairClosureEvidence::present(json_encode($receipt, JSON_THROW_ON_ERROR));
        $this->assertSame('source_recovery_recorded', $view['status']);
        $this->assertSame(3, $view['latest']['source_event_id']);
        $this->assertFalse($view['physical_repair_verified']);
        $this->assertArrayNotHasKey('source_generation', $view);
        $this->assertArrayNotHasKey('fingerprint', $view['latest']);
        $this->assertNotNull(RepairClosureEvidence::capture($generation, $fault, $recovery, $recovery, $now));

        foreach ([
            ['source_generation' => str_repeat('b', 64)], ['source_event_id' => 2147483648],
            ['source_event_id' => '3'], ['source_event_id' => 1],
            ['fingerprint' => 'malformed'], ['occurred_at' => 'tomorrow'],
            ['occurred_at' => '2026-12-04T04:05:00.000001Z'],
            ['occurred_at' => '2026-12-04T04:00:00Z'],
            ['source_event_id' => 2],
        ] as $patch) {
            $bad = (object) array_replace((array) $latest, $patch);
            $this->assertNull(RepairClosureEvidence::capture($generation, $fault, $recovery, $bad, $now));
        }

        foreach ([null, 'malformed', '{}', '[]', str_repeat('x', 4097)] as $stored) {
            $this->assertSame(['status' => 'requires_review', 'physical_repair_verified' => false],
                RepairClosureEvidence::present($stored));
        }
        $receipt['latest']['source_event_id'] = 1;
        $this->assertSame('requires_review', RepairClosureEvidence::present(json_encode($receipt, JSON_THROW_ON_ERROR))['status']);
    }
}
