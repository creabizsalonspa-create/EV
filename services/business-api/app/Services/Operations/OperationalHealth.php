<?php

namespace App\Services\Operations;

use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Process observations and aggregate queue counts, never payloads or uptime claims. */
final class OperationalHealth
{
    private array $lastAttempt = [];

    private function scope(string $component): string
    {
        if ($component !== 'queue_worker') {
            return hash('sha256', json_encode(['scheduler'], JSON_THROW_ON_ERROR));
        }
        $connection = (string) config('queue.default');
        $queue = config('queue.connections.'.$connection, []);
        // A worker observation for the old database table or connection
        // must not certify a replacement queue with the same logical name.
        $identity = ['queue_worker', $connection, $this->queueName(), $queue['driver'] ?? null];
        if (($queue['driver'] ?? null) === 'database') {
            $identity[] = $queue['connection'] ?? config('database.default');
            $identity[] = $queue['table'] ?? 'jobs';
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    private function queueName(): string
    {
        return (string) config('queue.connections.'.config('queue.default').'.queue', 'default');
    }

    public function record(string $component): bool
    {
        if (! config('operational_health.enabled')) {
            return false;
        }
        abort_unless(in_array($component, ['queue_worker', 'scheduler'], true), 422);
        $scope = $this->scope($component);
        $now = CarbonImmutable::now('UTC');
        $key = $component.':'.$scope;
        if (isset($this->lastAttempt[$key]) && $now->getTimestamp() >= $this->lastAttempt[$key] && $now->getTimestamp() - $this->lastAttempt[$key] < 30) {
            return false;
        }
        $this->lastAttempt[$key] = $now->getTimestamp();
        try {
            DB::transaction(fn () => DB::table('operational_heartbeats')->upsert([['component' => $component, 'scope_hash' => $scope, 'observed_at' => $now->toISOString()]], ['component'], ['scope_hash', 'observed_at']));

            return true;
        } catch (\Throwable) {
            // Monitoring must not stop a worker or leak SQL/credentials into logs.
            Log::warning('operational_health.observation_unavailable');

            return false;
        }
    }

    public function workerLoop(Looping $event): void
    {
        if ($event->connectionName !== config('queue.default')) {
            return;
        }
        $queues = is_string($event->queue) ? array_map('trim', explode(',', $event->queue)) : [];
        if (in_array($this->queueName(), $queues, true)) {
            $this->record('queue_worker');
        }
    }

    private function metrics(CarbonImmutable $now): array
    {
        $unknown = ['state' => 'unavailable', 'ready' => null, 'reserved' => null, 'delayed' => null, 'failed' => null, 'oldest_ready_age_seconds' => null];
        $connection = (string) config('queue.default');
        $config = config('queue.connections.'.$connection, []);
        if (($config['driver'] ?? null) !== 'database') {
            return array_replace($unknown, ['state' => 'unsupported']);
        }
        try {
            $queueDatabase = DB::connection($config['connection'] ?? null);

            return $queueDatabase->transaction(function () use ($queueDatabase, $config, $connection, $now) {
                $timestamp = $now->getTimestamp();
                $expired = $timestamp - ($config['retry_after'] ?? 60);
                // Laravel's database worker may claim either a due job or a job
                // whose prior reservation expired. Read the buckets together.
                $ready = '(reserved_at IS NULL AND available_at <= ?) OR reserved_at <= ?';
                $invalidClock = $queueDatabase->getDriverName() === 'sqlite'
                    ? "(created_at IS NULL OR typeof(created_at) != 'integer' OR created_at < 0 OR created_at > ?)"
                    : '(created_at IS NULL OR created_at < 0 OR created_at > ?)';
                $counts = $queueDatabase->table($config['table'] ?? 'jobs')->where('queue', $this->queueName())
                    ->selectRaw("COUNT(CASE WHEN {$ready} THEN 1 END) AS ready", [$timestamp, $expired])
                    ->selectRaw('COUNT(CASE WHEN reserved_at > ? THEN 1 END) AS reserved', [$expired])
                    ->selectRaw('COUNT(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 END) AS delayed', [$timestamp])
                    ->selectRaw("MIN(CASE WHEN {$ready} THEN created_at END) AS oldest_ready", [$timestamp, $expired])
                    ->selectRaw("MAX(CASE WHEN {$ready} THEN created_at END) AS newest_ready", [$timestamp, $expired])
                    ->selectRaw("COUNT(CASE WHEN ({$ready}) AND {$invalidClock} THEN 1 END) AS invalid_ready_clock", [$timestamp, $expired, $timestamp])
                    ->first();
                $created = $counts->oldest_ready;
                // A future ready-row creation time makes the oldest-ready
                // observation ambiguous, even if another row has a valid age.
                $newest = $counts->newest_ready;
                // A separate failed-job store may be unavailable while
                // the active queue remains observable. Keep its count unknown
                // instead of discarding verified ready/reserved/delayed counts.
                $failed = null;
                if (in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true)) {
                    try {
                        $failedDatabase = DB::connection(config('queue.failed.database'));
                        $failed = $failedDatabase->transaction(fn () => $failedDatabase->table(config('queue.failed.table', 'failed_jobs'))
                            ->where('connection', $connection)->where('queue', $this->queueName())->count());
                    } catch (\Throwable) {
                        // The nested transaction rolls back its savepoint on
                        // PostgreSQL, including when both stores share a connection.
                    }
                }

                return ['state' => 'available', 'ready' => (int) $counts->ready, 'reserved' => (int) $counts->reserved,
                    'delayed' => (int) $counts->delayed, 'failed' => $failed,
                    'oldest_ready_age_seconds' => (int) $counts->invalid_ready_clock === 0 && $created !== null && $newest !== null && (int) $created >= 0 && (int) $newest <= $now->getTimestamp() ? $now->getTimestamp() - (int) $created : null];
            });
        } catch (\Throwable) {
            return $unknown;
        }
    }

    public function report(): array
    {
        $now = CarbonImmutable::now('UTC');
        $enabled = (bool) config('operational_health.enabled');
        $rows = collect();
        $readable = $enabled;
        if ($enabled) {
            try {
                $rows = DB::transaction(fn () => DB::table('operational_heartbeats')->whereIn('component', ['queue_worker', 'scheduler'])->get()->keyBy('component'));
            } catch (\Throwable) {
                $readable = false;
            }
        }
        $components = [];
        foreach (['queue_worker', 'scheduler'] as $name) {
            $state = $enabled ? 'unknown' : 'disabled';
            $at = null;
            $row = $rows->get($name);
            if ($readable && $row && hash_equals($this->scope($name), $row->scope_hash)) {
                try {
                    $observed = ObservationClock::parse($row->observed_at);
                    if ($observed && $observed->lte($now)) {
                        $at = $observed->toISOString();
                        $state = $observed->gt($now->subSeconds(150)) ? 'recent' : 'stale';
                    }
                } catch (\Throwable) {
                    // Invalid or future telemetry remains unknown.
                }
            }
            $components[] = ['component' => $name, 'state' => $state, 'observed_at' => $at];
        }

        return ['as_of' => $now->toISOString(), 'enabled' => $enabled, 'heartbeat_store_readable' => $readable, 'max_age_seconds' => 150,
            'scope' => 'default_queue_and_scheduler_observations', 'components' => $components,
            'queue' => $enabled ? $this->metrics($now) : ['state' => 'disabled', 'ready' => null, 'reserved' => null, 'delayed' => null, 'failed' => null, 'oldest_ready_age_seconds' => null],
            'email_handoff' => app(EmailHandoffHealth::class)->snapshot(),
            'all_workers_verified' => false, 'job_success_verified' => false, 'charger_connectivity_verified' => false, 'production_readiness_verified' => false];
    }
}
