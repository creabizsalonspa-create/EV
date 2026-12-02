<?php

namespace App\Services\Operations;

use App\Models\InboxNotification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Emits local notices only; any generic email handoff requires separate explicit incident scope consent. */
final class IncidentAlertRouting
{
    private const MODES = ['all_open', 'overdue_only'];

    /** Only fresh observed occurrences with a verified overdue review projection qualify. */
    private function overdue(array $summary, array $observed): array
    {
        $due = [];
        foreach ($summary['open'] ?? [] as $item) {
            if (($item->condition_observation ?? null) === 'observed_open'
                && ($item->review_escalation['state'] ?? null) === 'overdue'
                && isset($observed[$item->condition_key])
                && $observed[$item->condition_key] === (int) $item->transition_revision) {
                $due[$item->condition_key] = (int) $item->transition_revision;
            }
        }

        return $due;
    }

    private function eligible(User $user, ?object $preference): bool
    {
        return $preference && $preference->enabled && in_array($preference->delivery_mode, self::MODES, true) && $user->role === 'admin'
            && $user->account_status === 'active' && (int) $preference->consent_epoch === (int) $user->auth_epoch;
    }

    public function preference(User $user): array
    {
        $row = DB::table('operational_incident_alert_preferences')->where('user_id', $user->id)->first();

        return ['enabled' => (bool) ($row->enabled ?? false), 'consent_current' => $this->eligible($user, $row),
            'revision' => (string) ($row->revision ?? 0),
            'delivery_mode' => in_array($row->delivery_mode ?? 'all_open', self::MODES, true) ? ($row->delivery_mode ?? 'all_open') : null,
            'scope' => 'current_admin_local_inbox', 'external_delivery_confirmed' => false];
    }

    /** Caller holds the current Admin account lock. */
    public function setPreference(User $user, bool $enabled, string $expectedRevision, ?string $mode = null): array
    {
        abort_unless(DB::transactionLevel() > 0 && $user->role === 'admin' && $user->account_status === 'active', 403);
        $row = DB::table('operational_incident_alert_preferences')->where('user_id', $user->id)->lockForUpdate()->first();
        $revision = (int) ($row->revision ?? 0);
        abort_unless($expectedRevision === (string) $revision, 409, 'Alert preference changed. Refresh before another action.');
        $mode ??= $row->delivery_mode ?? 'all_open';
        abort_unless(in_array($mode, self::MODES, true) || ! $enabled, 422);
        if (! in_array($mode, self::MODES, true)) {
            $mode = 'all_open';
        }
        if (($enabled && $this->eligible($user, $row) && $row->delivery_mode === $mode) || (! $enabled && ! ($row->enabled ?? false))) {
            return $this->preference($user);
        }
        abort_unless($revision < 2147483647, 409, 'Alert preference revision exhausted.');
        DB::table('operational_incident_alert_preferences')->updateOrInsert(['user_id' => $user->id], [
            'enabled' => $enabled, 'consent_epoch' => $user->auth_epoch, 'revision' => $revision + 1, 'delivery_mode' => $mode, 'updated_at' => now('UTC'),
        ]);
        DB::table('audit_events')->insert([
            'actor_id' => $user->id, 'action' => $enabled ? 'operations.alerts_opt_in' : 'operations.alerts_opt_out',
            'subject' => (string) $user->id, 'created_at' => now('UTC'),
        ]);

        return $this->preference($user);
    }

    public function run(int $maximum = 100): array
    {
        $result = ['notices_created' => 0, 'external_actions' => false];
        if (! config('operational_health.enabled')) {
            return $result;
        }
        $maximum = min(100, max(1, $maximum));
        $incidents = app(OperationalIncidents::class);
        $observed = $incidents->observedOpenConditions(DB::table('operational_incident_scan_locks')->where('id', 1)->first());
        if ($observed === []) {
            return $result;
        }
        $summary = $incidents->summary();
        if (($summary['scanner']['state'] ?? null) !== 'recent') {
            return $result;
        }
        $overdue = $this->overdue($summary, $observed);
        // Only eligible recipients with unreviewed, unrecorded work consume
        // bounded candidate slots. Recheck all authority under locks below.
        $ids = DB::table('operational_incident_alert_preferences as pref')->join('users as recipient', 'recipient.id', '=', 'pref.user_id')
            ->where('pref.enabled', true)->where('recipient.role', 'admin')->where('recipient.account_status', 'active')
            ->whereColumn('pref.consent_epoch', 'recipient.auth_epoch')
            ->whereExists(function ($query) use ($observed, $overdue) {
                $query->selectRaw('1')->from('operational_incident_states as incident')->where('incident.state', 'open')
                    ->where(function ($occurrences) use ($observed) {
                        foreach ($observed as $key => $revision) {
                            $occurrences->orWhere(fn ($occurrence) => $occurrence
                                ->where('incident.condition_key', $key)->where('incident.transitions', $revision));
                        }
                    })
                    ->where(function ($mode) use ($overdue) {
                        $mode->where('pref.delivery_mode', 'all_open');
                        if ($overdue !== []) {
                            $mode->orWhere(function ($due) use ($overdue) {
                                $due->where('pref.delivery_mode', 'overdue_only')->where(function ($occurrences) use ($overdue) {
                                    foreach ($overdue as $key => $revision) {
                                        $occurrences->orWhere(fn ($occurrence) => $occurrence
                                            ->where('incident.condition_key', $key)->where('incident.transitions', $revision));
                                    }
                                });
                            });
                        }
                    })
                    ->whereNotExists(fn ($review) => $review->selectRaw('1')->from('operational_incident_acknowledgements as ack')
                        ->whereColumn('ack.condition_key', 'incident.condition_key')->whereColumn('ack.transition_revision', 'incident.transitions'))
                    ->whereNotExists(fn ($receipt) => $receipt->selectRaw('1')->from('operational_incident_alert_receipts as sent')
                        ->whereColumn('sent.user_id', 'pref.user_id')->whereColumn('sent.condition_key', 'incident.condition_key')
                        ->whereColumn('sent.transition_revision', 'incident.transitions'));
            })->orderBy('pref.user_id')->limit($maximum)->pluck('pref.user_id');
        foreach ($ids as $id) {
            $result['notices_created'] += DB::transaction(function () use ($id) {
                $user = User::whereKey($id)->lockForUpdate()->first();
                $preference = DB::table('operational_incident_alert_preferences')->where('user_id', $id)->lockForUpdate()->first();
                if (! $user || ! $this->eligible($user, $preference) || ! config('operational_health.enabled')) {
                    return 0;
                }
                // Serialize with the scanner and reject old or missing scan
                // evidence. Open records are observations, not live alarms.
                $scan = DB::table('operational_incident_scan_locks')->where('id', 1)->lockForUpdate()->first();
                if (! $scan || ! $scan->last_completed_at) {
                    return 0;
                }
                $incidents = app(OperationalIncidents::class);
                $summary = $incidents->summary();
                $observed = $incidents->observedOpenConditions($scan);
                if (($summary['scanner']['state'] ?? null) !== 'recent' || $observed === []) {
                    return 0;
                }
                $overdue = $this->overdue($summary, $observed);
                $count = 0;
                $states = DB::table('operational_incident_states')->where('state', 'open')
                    ->whereIn('condition_key', array_keys($observed))->orderBy('condition_key')->limit(6)->lockForUpdate()->get();
                foreach ($states as $state) {
                    if ($observed[$state->condition_key] !== (int) $state->transitions) {
                        continue;
                    }
                    if ($preference->delivery_mode === 'overdue_only' && ! isset($overdue[$state->condition_key])) {
                        continue;
                    }
                    $identity = ['condition_key' => $state->condition_key, 'transition_revision' => $state->transitions];
                    if (DB::table('operational_incident_acknowledgements')->where($identity)->exists()) {
                        continue;
                    }
                    if (! DB::table('operational_incident_alert_receipts')->insertOrIgnore($identity + ['user_id' => $user->id, 'created_at' => now('UTC')])) {
                        continue;
                    }
                    $notice = InboxNotification::create(['user_id' => $user->id, 'kind' => 'operations.incident.review',
                        'metadata' => ['condition_key' => $state->condition_key, 'transition_revision' => (int) $state->transitions,
                            'consent_epoch' => (string) $user->auth_epoch, 'source' => 'local_operational_observation']]);
                    $bound = DB::table('operational_incident_alert_receipts')->where($identity + ['user_id' => $user->id])
                        ->whereNull('notification_id')->whereNull('consent_epoch')
                        ->update(['notification_id' => $notice->id, 'consent_epoch' => $user->auth_epoch]);
                    abort_unless($bound === 1, 409, 'Incident routing receipt could not be bound.');
                    $count++;
                }

                return $count;
            }, 3);
        }

        return $result;
    }
}
