<?php

namespace App\Services\Notifications;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Separate, explicit permission to include local incident activity in a generic email digest. */
final class IncidentEmailScope
{
    private const KIND = 'operations.incident.review';

    public static function available(): bool
    {
        return (bool) config('notification_email.incident_enabled')
            && (bool) config('operational_health.enabled');
    }

    /** The account lock serializes every local consent change. */
    public static function localRevision(User $user): ?int
    {
        if (! self::available() || $user->role !== 'admin' || $user->account_status !== 'active') {
            return null;
        }
        $local = DB::table('operational_incident_alert_preferences')->where('user_id', $user->id)->first();
        if (! $local || ! $local->enabled || ! in_array($local->delivery_mode, ['all_open', 'overdue_only'], true) || (int) $local->consent_epoch !== (int) $user->auth_epoch
            || (int) $local->revision < 1 || (int) $local->revision > 2147483647) {
            return null;
        }

        return (int) $local->revision;
    }

    public static function current(User $user, ?object $preference): bool
    {
        $local = self::localRevision($user);

        return $local !== null && $preference !== null && $preference->incident_consent_revision !== null
            && (int) $preference->incident_consent_revision === $local;
    }

    /** Apply before candidate limits, cursor updates, and every handoff visibility check. */
    public static function restrict($query, string $noticeTable)
    {
        if (! in_array($noticeTable, ['n', 'inbox_notifications'], true)) {
            throw new \LogicException('Unexpected email notice table.');
        }

        return $query->where(function ($allowed) use ($noticeTable) {
            $allowed->where($noticeTable.'.kind', '!=', self::KIND);
            if (! self::available()) {
                return;
            }
            $allowed->orWhere(function ($incident) use ($noticeTable) {
                $incident->where($noticeTable.'.kind', self::KIND)
                    ->whereExists(function ($scope) use ($noticeTable) {
                        $scope->selectRaw('1')->from('operational_incident_alert_preferences as local_scope')
                            ->join('notification_email_preferences as email_scope', 'email_scope.user_id', '=', 'local_scope.user_id')
                            ->join('users as scope_recipient', 'scope_recipient.id', '=', 'local_scope.user_id')
                            ->join('operational_incident_alert_receipts as incident_receipt', 'incident_receipt.user_id', '=', 'local_scope.user_id')
                            ->whereColumn('local_scope.user_id', $noticeTable.'.user_id')
                            ->whereColumn('incident_receipt.notification_id', $noticeTable.'.id')
                            ->where('scope_recipient.role', 'admin')->where('scope_recipient.account_status', 'active')
                            ->where('local_scope.enabled', true)->where('email_scope.enabled', true)
                            ->whereIn('local_scope.delivery_mode', ['all_open', 'overdue_only'])
                            ->whereColumn('local_scope.consent_epoch', 'scope_recipient.auth_epoch')
                            ->whereColumn('email_scope.consent_epoch', 'scope_recipient.auth_epoch')
                            ->whereColumn('email_scope.consent_role', 'scope_recipient.role')
                            ->where('local_scope.revision', '>', 0)
                            ->whereColumn('email_scope.incident_consent_revision', 'local_scope.revision')
                            ->whereColumn('incident_receipt.consent_epoch', 'local_scope.consent_epoch');
                    });
            });
        });
    }
}
