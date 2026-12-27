<?php

namespace App\Services\Charging;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Public projection of accepted observations, never command or booking authority. */
final class ConnectorFreshness
{
    public const STATUSES = ['Available', 'Occupied', 'Preparing', 'Charging', 'SuspendedEV', 'SuspendedEVSE', 'Finishing', 'Reserved', 'Unavailable', 'Faulted'];

    public function present(?object $binding, ?int $evse, ?int $connector): array
    {
        $now = CarbonImmutable::now('UTC');
        $result = ['state' => 'unknown', 'reported_status' => null, 'observed_at' => null,
            'checked_at' => $now->toISOString(), 'valid_until' => null, 'max_age_seconds' => 300,
            'evidence' => 'SIMULATED_SOURCE', 'physical_availability_verified' => false];
        if (! $binding || $evse === null || $connector === null) {
            return $result;
        }
        $query = DB::table('charging_status_observations')->where('binding_id', $binding->id)
            ->where('source_generation', FaultMonitor::generation($binding))
            ->where('evse_number', $evse)->where('connector_number', $connector);
        $latest = (clone $query)->orderByDesc('occurred_at')->orderByDesc('id')->first();
        if (! $latest) {
            return $result;
        }
        // A later source event ID with an earlier timestamp is conflicting
        // evidence, not proof that the older "Available" observation still
        // describes this connector. This also quarantines previously stored
        // out-of-order data, while the source observer rejects new rollbacks.
        $latestBySource = (clone $query)->orderByDesc('source_event_id')->first();
        if (! $latestBySource || (int) $latestBySource->source_event_id !== (int) $latest->source_event_id) {
            return $result;
        }
        $observedAt = FaultRecoveryEvidence::timestamp($latest->occurred_at);
        $createdAt = FaultRecoveryEvidence::timestamp($latest->created_at);
        if ($observedAt === null || $createdAt === null) {
            return $result;
        }
        $observed = CarbonImmutable::instance($observedAt);
        $result['observed_at'] = $observed->toISOString();
        $result['valid_until'] = $observed->addSeconds(300)->toISOString();
        // Conflicting reports at the same instant cannot be resolved by row ID.
        $conflict = (clone $query)->where('occurred_at', $latest->occurred_at)
            ->where(function ($q) use ($latest, $binding) {
                $q->where('status', '!=', $latest->status);
                if ($binding->protocol === '1.6') {
                    if ($latest->error_code === null) {
                        $q->orWhereNotNull('error_code');
                    } else {
                        $q->orWhereNull('error_code')->orWhere('error_code', '!=', $latest->error_code);
                    }
                } else {
                    $q->orWhereRaw('COALESCE(error_code, ?) <> ?', ['NoError', $latest->error_code ?? 'NoError']);
                }
            })->exists();
        if ($conflict || $observed->gt($now) || $createdAt > $now) {
            return $result;
        }
        if ($observed->addSeconds(300)->lte($now)) {
            return array_replace($result, ['state' => 'stale']);
        }
        $status = RecordedConnectorStatus::report($binding->protocol, $latest->status, $latest->error_code);
        if ($status === null) {
            return $result;
        }

        return array_replace($result, ['state' => 'recent', 'reported_status' => $status]);
    }
}
