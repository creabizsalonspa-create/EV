<?php

namespace App\Services\Operations;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Durable, local-only incident transitions from read-only process telemetry.
 *
 * Unknown observations never open, resolve or falsely acknowledge an incident.
 * The row lock serializes concurrent scanners, including PostgreSQL workers.
 * This service never dispatches, retries, drains, modifies or acknowledges jobs,
 * charging commands, payment instructions or external provider messages.
 */
final class OperationalIncidents
{
    private const KEYS = ['queue_worker_stale', 'scheduler_stale', 'queue_backlog', 'queue_failed_jobs', 'email_handoff_uncertain', 'email_queue_backlog'];

    private const SCANNER_MAX_AGE_SECONDS = 150;

    private function conditions(array $health): array
    {
        $components = collect($health['components'] ?? [])->keyBy('component');
        $queue = $health['queue'] ?? [];
        $worker = $components->get('queue_worker')['state'] ?? 'unknown';
        $scheduler = $components->get('scheduler')['state'] ?? 'unknown';
        $available = ($queue['state'] ?? null) === 'available';
        $ready = $available ? ($queue['ready'] ?? null) : null;
        $age = $available ? ($queue['oldest_ready_age_seconds'] ?? null) : null;
        $failed = $available ? ($queue['failed'] ?? null) : null;
        $email = $health['email_handoff'] ?? [];
        $emailReadable = ($email['state'] ?? null) === 'available';
        $unknown = $email['outcome_unknown'] ?? null;
        $stale = $email['stale_claimed'] ?? null;
        $overdue = $email['overdue_queued'] ?? null;

        return [
            'queue_worker_stale' => in_array($worker, ['recent', 'stale'], true) ? $worker === 'stale' : null,
            'scheduler_stale' => in_array($scheduler, ['recent', 'stale'], true) ? $scheduler === 'stale' : null,
            // A positive queue age without a matching, known ready count is not proof of a backlog.
            'queue_backlog' => is_int($ready) && ($ready === 0 || is_int($age))
                ? $ready >= 25 && $age >= 300 : null,
            'queue_failed_jobs' => is_int($failed) ? $failed > 0 : null,
            'email_handoff_uncertain' => $emailReadable && is_int($unknown) && is_int($stale)
                ? $unknown > 0 || $stale > 0 : null,
            'email_queue_backlog' => $emailReadable && is_int($overdue) ? $overdue > 0 : null,
        ];
    }

    public function scan(OperationalHealth $health): array
    {
        if (! config('operational_health.enabled')) {
            return ['skipped' => true, 'opened' => 0, 'resolved' => 0, 'uncertain' => count(self::KEYS), 'external_actions' => false];
        }

        return DB::transaction(function () use ($health) {
            $lock = DB::table('operational_incident_scan_locks')->where('id', 1)->lockForUpdate()->first();
            if (! $lock) {
                throw new \RuntimeException('Operational incident scanner is not initialized.');
            }
            // Collect inside the serialized lock so concurrent scanners do not use
            // an earlier snapshot to reverse a fresher transition.
            $snapshot = $health->report();
            $conditions = $this->conditions($snapshot);
            $result = ['skipped' => false, 'opened' => 0, 'resolved' => 0, 'uncertain' => 0, 'external_actions' => false];
            // Bind an explicit offset. The query grammar drops it when binding
            // a DateTime, so a non-UTC PostgreSQL session shifts the observation.
            $now = now('UTC')->toISOString();
            $observedOpen = [];

            foreach (self::KEYS as $key) {
                $present = $conditions[$key];
                if ($present === null) {
                    $result['uncertain']++;

                    continue;
                }
                $state = DB::table('operational_incident_states')->where('condition_key', $key)->lockForUpdate()->first();
                if (! $state && ! $present) {
                    continue;
                }
                $next = $present ? 'open' : 'resolved';
                if ($state && $state->state === $next) {
                    if ($present) {
                        $observedOpen[$key] = (int) $state->transitions;
                    }

                    continue;
                }
                if ($state) {
                    DB::table('operational_incident_states')->where('condition_key', $key)->update([
                        'state' => $next,
                        'transitions' => (int) $state->transitions + 1,
                        'opened_at' => $present ? $now : $state->opened_at,
                        'resolved_at' => $present ? null : $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    DB::table('operational_incident_states')->insert([
                        'condition_key' => $key, 'state' => 'open', 'transitions' => 1,
                        'opened_at' => $now, 'resolved_at' => null, 'updated_at' => $now,
                    ]);
                }
                DB::table('operational_incident_events')->insert([
                    'condition_key' => $key, 'transition' => $present ? 'opened' : 'resolved',
                    'observed_at' => $now,
                ]);
                if ($present) {
                    $observedOpen[$key] = $state ? (int) $state->transitions + 1 : 1;
                }
                $result[$present ? 'opened' : 'resolved']++;
            }

            // Only a fully completed, committed scan refreshes scanner liveness.
            // A separately supervised watchdog never writes this timestamp.
            DB::table('operational_incident_scan_locks')->where('id', 1)
                ->update([
                    'last_completed_at' => $now,
                    'observed_open_conditions' => json_encode($observedOpen, JSON_THROW_ON_ERROR),
                ]);

            return $result;
        }, 3);
    }

    /**
     * Exact open occurrences positively observed in the last committed scan.
     * A fresh scanner heartbeat alone cannot establish condition freshness.
     * Missing, malformed or legacy evidence never authorizes routing.
     */
    public function observedOpenConditions(?object $scan): array
    {
        $raw = $scan->observed_open_conditions ?? null;
        if (! is_string($raw) || strlen($raw) > 1024) {
            return [];
        }
        try {
            $conditions = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }
        if (! is_array($conditions) || count($conditions) > count(self::KEYS)) {
            return [];
        }
        foreach ($conditions as $key => $revision) {
            if (! in_array($key, self::KEYS, true) || ! is_int($revision)
                || $revision < 1 || $revision > 2147483647) {
                return [];
            }
        }
        // The scanner publishes canonical compact JSON. Reject alternate
        // representations, including duplicate keys lost by JSON decoding.
        if (json_encode($conditions, JSON_THROW_ON_ERROR) !== $raw) {
            return [];
        }

        return $conditions;
    }

    /**
     * Acknowledge review of an exact open occurrence, never resolve the source
     * incident or change queue, provider, payment or charger state.
     * The caller holds the current Admin account lock before this state lock.
     */
    public function acknowledge(User $actor, string $key, int $revision): array
    {
        abort_unless(DB::transactionLevel() > 0 && $actor->role === 'admin'
            && $actor->account_status === 'active', 403);
        abort_unless(in_array($key, self::KEYS, true), 422);
        $state = DB::table('operational_incident_states')->where('condition_key', $key)->lockForUpdate()->first();
        abort_unless($state && $state->state === 'open' && (int) $state->transitions === $revision, 409, 'Incident occurrence changed. Refresh the observations.');
        $identity = ['condition_key' => $key, 'transition_revision' => $revision];
        $record = DB::table('operational_incident_acknowledgements')->where($identity)->first();
        if (! $record) {
            $at = now('UTC');
            DB::table('operational_incident_acknowledgements')->insert($identity + ['acknowledged_at' => $at->toISOString()]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id, 'action' => 'operations.incident_acknowledged',
                'subject' => $key.':'.$revision, 'created_at' => $at,
            ]);
            $record = DB::table('operational_incident_acknowledgements')->where($identity)->firstOrFail();
        }

        return $identity + ['acknowledged_at' => $record->acknowledged_at,
            'incident_state' => 'open', 'external_actions' => false];
    }

    /** Deployment-configured local review target; invalid configuration is unknown. */
    private function reviewTarget(): ?int
    {
        $value = config('operational_health.review_due_minutes', '15');
        if ((! is_int($value) && ! is_string($value))
            || ! preg_match('/\A[1-9][0-9]{0,2}\z/', (string) $value)) {
            return null;
        }
        $minutes = (int) $value;

        return $minutes >= 5 && $minutes <= 120 ? $minutes : null;
    }

    private function reviewProjection(object $state, CarbonImmutable $now, ?int $target): array
    {
        $unknown = ['state' => 'unknown', 'age_seconds' => null];
        if ($target === null || ! config('operational_health.enabled')) {
            return $unknown;
        }
        try {
            // Database timestamps may include a timezone or fractional seconds.
            // Reject relative expressions and malformed or future chronology.
            $opened = ObservationClock::parse($state->opened_at);
            if (! $opened || $opened->gt($now)) {
                return $unknown;
            }
            $age = $now->getTimestamp() - $opened->getTimestamp();
            if ($state->acknowledged_at !== null) {
                $reviewed = ObservationClock::parse($state->acknowledged_at);
                if (! $reviewed || $reviewed->lt($opened) || $reviewed->gt($now)) {
                    return $unknown;
                }

                return ['state' => 'acknowledged', 'age_seconds' => $age];
            }

            return ['state' => $age >= $target * 60 ? 'overdue' : 'pending', 'age_seconds' => $age];
        } catch (Throwable) {
            return $unknown;
        }
    }

    /** Read-only, bounded and deliberately free of queue payloads or recipient data. */
    public function summary(): array
    {
        try {
            // A missing incident table must abort only this nested savepoint,
            // not poison the enclosing PostgreSQL Admin transaction.
            return DB::transaction(function () {
                // Bind the displayed occurrence evidence to the same committed
                // scanner cycle. The scanner takes this lock before changing states.
                $scan = DB::table('operational_incident_scan_locks')->where('id', 1)->lockForUpdate()->first();
                $observedAt = CarbonImmutable::now('UTC');
                $scanner = $this->scannerSnapshot($scan, $observedAt);
                $observed = config('operational_health.enabled') && $scanner['state'] === 'recent'
                    ? $this->observedOpenConditions($scan) : [];
                // Partition one result so a concurrent scan cannot make a
                // condition appear in both projections in the same response.
                $states = DB::table('operational_incident_states as incident')
                    ->leftJoin('operational_incident_acknowledgements as review', function ($join) {
                        $join->on('review.condition_key', '=', 'incident.condition_key')
                            ->on('review.transition_revision', '=', 'incident.transitions');
                    })
                    ->whereIn('incident.condition_key', self::KEYS)->orderBy('incident.condition_key')
                    ->get(['incident.condition_key', 'incident.state', 'incident.opened_at',
                        'incident.resolved_at', 'incident.updated_at', 'incident.transitions as transition_revision',
                        'review.acknowledged_at'])
                    ->map(function ($state) {
                        $state->transition_revision = (int) $state->transition_revision;

                        return $state;
                    });

                $target = $this->reviewTarget();
                $completed = ObservationClock::parse($scanner['last_completed_at']);
                $open = $states->where('state', 'open')->values()->map(function ($state) use ($target, $observedAt, $observed, $completed) {
                    $opened = ObservationClock::parse($state->opened_at);
                    $state->condition_observation = ($observed[$state->condition_key] ?? null) === $state->transition_revision
                        && $opened && $completed && $opened->lte($completed)
                        ? 'observed_open' : 'not_currently_observed';
                    $state->review_escalation = $this->reviewProjection($state, $observedAt, $target);

                    return $state;
                });
                // Overdue unreviewed occurrences are shown first. Unknown
                // evidence never becomes an apparently healthy pending state.
                $priority = ['overdue' => 0, 'unknown' => 1, 'pending' => 2, 'acknowledged' => 3];
                $open = $open->sortBy(fn ($state) => $priority[$state->review_escalation['state']])->values();

                return [
                    'store_readable' => true,
                    'monitoring_enabled' => (bool) config('operational_health.enabled'),
                    'automatic_retry' => false,
                    'external_alert_delivery' => false,
                    'production_recovery_verified' => false,
                    'scanner' => $scanner,
                    'review_policy' => ['target_minutes' => $target, 'scope' => 'local_operator_review_only',
                        'observed_at' => $observedAt->toISOString(), 'external_actions' => false],
                    'open' => $open->all(),
                    'resolved' => $states->where('state', 'resolved')->whereNotNull('resolved_at')->values()->all(),
                    'recent_events' => DB::table('operational_incident_events')->orderByDesc('id')->limit(20)
                        ->get(['id', 'condition_key', 'transition', 'observed_at'])->toArray(),
                ];
            });
        } catch (Throwable) {
            return ['store_readable' => false, 'monitoring_enabled' => (bool) config('operational_health.enabled'),
                'automatic_retry' => false, 'external_alert_delivery' => false,
                'production_recovery_verified' => false, 'scanner' => $this->unknownScanner(),
                'review_policy' => ['target_minutes' => null, 'scope' => 'local_operator_review_only',
                    'observed_at' => null, 'external_actions' => false],
                'open' => [], 'resolved' => [], 'recent_events' => []];
        }
    }

    private function unknownScanner(): array
    {
        return ['state' => 'unknown', 'last_completed_at' => null,
            'max_age_seconds' => self::SCANNER_MAX_AGE_SECONDS];
    }

    /** Liveness of committed scan cycles, never proof that every metric was known. */
    private function scannerSnapshot(?object $row, CarbonImmutable $now): array
    {
        if (! $row || $row->last_completed_at === null) {
            return $this->unknownScanner();
        }
        try {
            $observed = ObservationClock::parse($row->last_completed_at);
            if ($observed && $observed->lte($now)) {
                return ['state' => $observed->gt($now->subSeconds(self::SCANNER_MAX_AGE_SECONDS)) ? 'recent' : 'stale',
                    'last_completed_at' => $observed->toISOString(),
                    'max_age_seconds' => self::SCANNER_MAX_AGE_SECONDS];
            }
        } catch (Throwable) {
            // Future or malformed evidence must not imply a healthy scanner.
        }

        return $this->unknownScanner();
    }
}
