<?php

namespace App\Services\Charging;

use DateTimeInterface;

/** Pure review coverage check. A matching review is not a charging mapping. */
final class DirectConnectorReviewCoverage
{
    /** Pin reviewed local inventory attributes, excluding mutable maintenance status. */
    public static function connectorFingerprint(object $connector, int $generation): string
    {
        return hash('sha256', json_encode([
            (int) $connector->id, (int) $connector->charger_id,
            (int) $connector->connector_number, $connector->connector_type,
            (string) $connector->max_power_kw, $generation,
        ], JSON_THROW_ON_ERROR));
    }

    private static function sourceId(mixed $id): bool
    {
        return is_int($id) && $id > 0 && $id <= 2147483647;
    }

    private static function target(mixed $target): bool
    {
        if (! is_string($target) || ! preg_match('/^(0|[1-9][0-9]{0,9}):([1-9][0-9]{0,9})$/D', $target, $parts)) {
            return false;
        }

        return (int) $parts[1] <= 2147483647 && (int) $parts[2] <= 2147483647;
    }

    public function evaluate(array $inventory, array $receipts, array $sources, int $registration, int $epoch, string $fingerprint, bool $complete): array
    {
        $result = [
            'evidence' => 'DIRECT_CONNECTOR_REVIEW_COVERAGE_ONLY',
            'state' => 'requires_review',
            'inventory_count' => count($inventory),
            'source_target_count' => count($sources),
            'current_review_count' => 0,
            'charging_mapping_created' => false,
            'physical_availability_verified' => false,
            'remote_control_authorized' => false,
        ];
        if (! $complete || $registration < 1 || $epoch < 1 || ! preg_match('/^[a-f0-9]{64}$/D', $fingerprint)
            || ! array_is_list($inventory) || ! array_is_list($receipts) || ! array_is_list($sources)
            || count($inventory) < 1 || count($inventory) > 100
            || count($sources) !== count($inventory) || count($receipts) > count($inventory)) {
            return $result;
        }
        $owned = [];
        foreach ($inventory as $connector) {
            if (! is_array($connector)) {
                return $result;
            }
            $id = $connector['id'] ?? null;
            $localFingerprint = $connector['fingerprint'] ?? null;
            if (! is_int($id) || $id < 1 || isset($owned[$id])
                || ! is_string($localFingerprint) || ! preg_match('/^[a-f0-9]{64}$/D', $localFingerprint)) {
                return $result;
            }
            $owned[$id] = $localFingerprint;
        }
        $byTarget = [];
        $sourceIds = [];
        $sourceEvents = [];
        foreach ($sources as $source) {
            if (! is_array($source)) {
                return $result;
            }
            $target = $source['target'] ?? null;
            $id = $source['database_id'] ?? null;
            $event = $source['event_id'] ?? null;
            if (! self::target($target) || ! self::sourceId($id)
                || isset($byTarget[$target]) || isset($sourceIds[$id])
                || ($event !== null && (! self::sourceId($event) || isset($sourceEvents[$event])))) {
                return $result;
            }
            $byTarget[$target] = $source;
            $sourceIds[$id] = true;
            if ($event !== null) {
                $sourceEvents[$event] = $target;
            }
        }
        $seen = [];
        $matched = [];
        $receiptEvents = [];
        foreach ($receipts as $receipt) {
            if (! is_array($receipt)) {
                return $result;
            }
            $id = $receipt['connector_id'] ?? null;
            $target = $receipt['target'] ?? null;
            if (! self::target($target)) {
                return $result;
            }
            $source = $byTarget[$target] ?? null;
            $event = $receipt['event_id'] ?? null;
            if (! is_int($id) || ! isset($owned[$id]) || isset($seen[$id]) || isset($matched[$target])
                || ($receipt['registration_id'] ?? null) !== $registration || ($receipt['authority_epoch'] ?? null) !== $epoch
                || ! is_string($receipt['fingerprint'] ?? null) || ! hash_equals($fingerprint, $receipt['fingerprint'])
                || ! is_string($receipt['connector_fingerprint'] ?? null)
                || ! hash_equals($owned[$id], $receipt['connector_fingerprint'])
                || ! $source || $source['database_id'] !== ($receipt['database_id'] ?? null)
                || ($source['state'] ?? null) !== 'recent' || ! self::sourceId($source['event_id'] ?? null)
                || ! self::sourceId($event) || isset($receiptEvents[$event])
                || (isset($sourceEvents[$event]) && $sourceEvents[$event] !== $target)
                || $source['event_id'] < $event
                || ! (($source['observed_at'] ?? null) instanceof DateTimeInterface)
                || ! (($receipt['observed_at'] ?? null) instanceof DateTimeInterface)
                || $source['observed_at'] < $receipt['observed_at']
                || ($source['event_id'] === $event && $source['observed_at'] != $receipt['observed_at'])) {
                return $result;
            }
            $seen[$id] = true;
            $matched[$target] = true;
            $receiptEvents[$event] = true;
        }
        $result['current_review_count'] = count($seen);
        if (count($seen) === count($owned) && count($matched) === count($byTarget)) {
            $result['state'] = 'all_identities_reviewed';
        }

        return $result;
    }
}
