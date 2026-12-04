<?php

namespace App\Services\Charging;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Bounded observation accounting. Neither heartbeats nor silence prove status. */
final class SourceStatusDurations
{
    public const WINDOW_SECONDS = 86400;

    public const MAX_HOLD_SECONDS = 300;

    public const MAX_EVENTS = 12000;

    public static function observedStatus(string $protocol, string $status, ?string $errorCode): ?string
    {
        $statuses = match ($protocol) {
            '1.6' => ['Available', 'Preparing', 'Charging', 'SuspendedEVSE', 'SuspendedEV', 'Finishing', 'Reserved', 'Unavailable', 'Faulted'],
            '2.0.1' => ['Available', 'Occupied', 'Reserved', 'Unavailable', 'Faulted'],
            default => [],
        };
        if (! in_array($status, $statuses, true)) {
            return null;
        }
        if (! in_array($errorCode, [null, '', 'NoError'], true)) {
            return 'Faulted';
        }
        if ($protocol === '1.6' && $status !== 'Faulted' && $errorCode !== 'NoError') {
            // Missing OCPP 1.6 error evidence cannot establish healthy status.
            return null;
        }

        return $status;
    }

    public static function followsSourceEvent(mixed $id, int $previous): bool
    {
        // Match the persisted source protocol's signed 32-bit ID range.
        // Do not coerce floats, booleans, leading-zero or overflowing strings.
        if (! is_int($id) && (! is_string($id)
            || preg_match('/\\A[1-9][0-9]{0,9}\\z/', $id) !== 1)) {
            return false;
        }

        return $previous >= 0 && (int) $id > $previous && (int) $id <= 2147483647;
    }

    /** Preserve raw disagreement even when two observations map to one fault bucket. */
    public static function mergeObservation(?array $prior, string $protocol, string $status, ?string $errorCode): array
    {
        $identity = [$status, $errorCode];
        if ($prior !== null) {
            if ($prior['identity'] !== $identity) {
                $prior['ambiguous'] = true;
            }

            return $prior;
        }

        return [
            'identity' => $identity, 'ambiguous' => false,
            'status' => self::observedStatus($protocol, $status, $errorCode),
        ];
    }

    public function report(object $binding): array
    {
        $asOf = CarbonImmutable::now('UTC');
        $end = $asOf->startOfSecond();
        $start = $end->subSeconds(self::WINDOW_SECONDS);
        $rows = DB::table('charging_status_observations')
            ->where('binding_id', $binding->id)
            ->where('source_generation', FaultMonitor::generation($binding))
            ->where('occurred_at', '>=', $start->subSeconds(self::MAX_HOLD_SECONDS))
            // Preserve subsecond read precision: a real observation in the
            // current second exists, although it contributes no whole elapsed
            // second yet. DateTime bindings otherwise truncate microseconds.
            ->where('occurred_at', '<=', $asOf->format('Y-m-d H:i:s.u'))
            ->orderBy('occurred_at')->orderBy('source_event_id')->limit(self::MAX_EVENTS + 1)->get();
        $base = ['window_started_at' => $start->toISOString(), 'window_ended_at' => $end->toISOString(),
            'window_seconds' => self::WINDOW_SECONDS, 'max_observation_hold_seconds' => self::MAX_HOLD_SECONDS,
            'basis' => 'BOUNDED_SIMULATED_STATUS_OBSERVATIONS', 'physical_uptime_verified' => false,
            'commands_sent' => false, 'components' => []];
        if ($rows->count() > self::MAX_EVENTS) {
            return $base + ['state' => 'requires_review', 'reason' => 'observation_budget_exceeded'];
        }
        // The source event ID is the canonical progression boundary. If the
        // stored observation timestamp order disagrees with source ID order,
        // historical imports or corruption may make older "Available" states
        // appear newer than a subsequent fault. Do not publish partial uptime
        // durations from such contradictory evidence.
        $lastSourceId = 0;
        foreach ($rows as $row) {
            if (! self::followsSourceEvent($row->source_event_id, $lastSourceId)) {
                return $base + ['state' => 'requires_review', 'reason' => 'source_event_order_conflict'];
            }
            $lastSourceId = (int) $row->source_event_id;
        }
        $components = [];
        foreach ($rows as $row) {
            $key = $row->evse_number.':'.$row->connector_number;
            $instant = CarbonImmutable::parse($row->occurred_at, 'UTC');
            $time = $instant->getTimestamp();
            $prior = $components[$key][$time] ?? null;
            $observation = self::mergeObservation(
                $prior, $binding->protocol, $row->status, $row->error_code
            );
            // A partial first second cannot prove a full second of status.
            // Retain the earliest observation in each second; conflicting
            // observations in that second still invalidate the entire bucket.
            $observation['whole_second_start'] = $prior['whole_second_start']
                ?? ($time + ((int) $instant->format('u') > 0 ? 1 : 0));
            $components[$key][$time] = $observation;
        }
        if (count($components) > 64) {
            return $base + ['state' => 'requires_review', 'reason' => 'component_budget_exceeded'];
        }
        foreach ($components as $key => $timeline) {
            ksort($timeline, SORT_NUMERIC);
            $times = array_keys($timeline);
            $durations = [];
            foreach ($times as $index => $time) {
                $until = min($times[$index + 1] ?? $end->getTimestamp(), $time + self::MAX_HOLD_SECONDS, $end->getTimestamp());
                $event = $timeline[$time];
                $seconds = max(0, $until - max($event['whole_second_start'], $start->getTimestamp()));
                if (! $event['ambiguous'] && $event['status'] !== null && $seconds > 0) {
                    $status = $event['status'];
                    $durations[$status] = ($durations[$status] ?? 0) + $seconds;
                }
            }
            [$evse, $connector] = array_map('intval', explode(':', $key));
            $base['components'][] = ['evse_number' => $evse, 'connector_number' => $connector,
                'observed_status_seconds' => (object) $durations, 'unknown_seconds' => self::WINDOW_SECONDS - array_sum($durations)];
        }

        return $base + ['state' => $rows->isEmpty() ? 'not_observed' : 'observed'];
    }
}
