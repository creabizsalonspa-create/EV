<?php

namespace App\Services\Charging;

use DateTimeImmutable;
use JsonException;

/** Snapshot source testimony at repair review, never a claim of physical clearance. */
final class RepairClosureEvidence
{
    public static function capture(string $generation, object $fault, object $recovery, object $latest, DateTimeImmutable $asOf): ?array
    {
        if (! self::digest($generation)) {
            return null;
        }
        $receipt = [
            'version' => 1,
            'source_generation' => $generation,
            'reviewed_at' => $asOf->format('Y-m-d\TH:i:s.uP'),
        ];
        foreach (['fault' => $fault, 'recovery' => $recovery, 'latest' => $latest] as $name => $row) {
            $at = FaultRecoveryEvidence::timestamp($row->occurred_at ?? null);
            if (($row->source_generation ?? null) !== $generation
                || ! is_int($row->source_event_id ?? null)
                || $row->source_event_id < 1 || $row->source_event_id > 2147483647
                || ! self::digest($row->fingerprint ?? null)
                || $at === null || $at > $asOf) {
                return null;
            }
            $receipt[$name] = [
                'source_event_id' => $row->source_event_id,
                'fingerprint' => $row->fingerprint,
                'occurred_at' => $at->format('Y-m-d\TH:i:s.uP'),
            ];
        }

        return self::valid($receipt) ? $receipt : null;
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function valid(array $receipt): bool
    {
        if (($receipt['version'] ?? null) !== 1 || ! self::digest($receipt['source_generation'] ?? null)) {
            return false;
        }
        $reviewed = FaultRecoveryEvidence::timestamp($receipt['reviewed_at'] ?? null);
        if ($reviewed === null) {
            return false;
        }
        $times = [];
        foreach (['fault', 'recovery', 'latest'] as $name) {
            $row = $receipt[$name] ?? null;
            if (! is_array($row) || ! is_int($row['source_event_id'] ?? null)
                || $row['source_event_id'] < 1 || $row['source_event_id'] > 2147483647
                || ! self::digest($row['fingerprint'] ?? null)) {
                return false;
            }
            $time = FaultRecoveryEvidence::timestamp($row['occurred_at'] ?? null);
            if ($time === null || $time > $reviewed) {
                return false;
            }
            $times[$name] = $time;
        }

        return $receipt['fault']['source_event_id'] < $receipt['recovery']['source_event_id']
            && $receipt['recovery']['source_event_id'] <= $receipt['latest']['source_event_id']
            && $times['fault'] < $times['recovery'] && $times['recovery'] <= $times['latest']
            && $times['latest'] > $reviewed->modify('-5 minutes')
            && ($receipt['recovery']['source_event_id'] !== $receipt['latest']['source_event_id']
                || ($receipt['recovery']['fingerprint'] === $receipt['latest']['fingerprint']
                    && $times['recovery'] == $times['latest']));
    }

    /** Present only whitelisted historical facts; old closures have no inferred receipt. */
    public static function present(mixed $stored): array
    {
        $fallback = ['status' => 'requires_review', 'physical_repair_verified' => false];
        if (! is_string($stored) || strlen($stored) > 4096) {
            return $fallback;
        }
        try {
            $receipt = json_decode($stored, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $fallback;
        }
        if (! is_array($receipt) || ! self::valid($receipt)) {
            return $fallback;
        }
        $result = [
            'status' => 'source_recovery_recorded',
            'reviewed_at' => $receipt['reviewed_at'],
            'physical_repair_verified' => false,
        ];
        foreach (['fault', 'recovery', 'latest'] as $name) {
            $result[$name] = [
                'source_event_id' => $receipt[$name]['source_event_id'],
                'occurred_at' => $receipt[$name]['occurred_at'],
            ];
        }

        return $result;
    }
}
