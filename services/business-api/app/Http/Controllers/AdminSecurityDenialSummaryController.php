<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Security\AdminTransactionAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminSecurityDenialSummaryController extends Controller
{
    /**
     * Explicitly scoped MFA denial evidence. No threat scoring,
     * inferred account compromise, or automatic enforcement.
     */
    private const ACTIONS = [
        'admin.second_factor.enrollment_password_denied',
        'admin.second_factor.enrollment_code_denied',
        'admin.second_factor.verify_denied',
        'admin.second_factor.recovery_denied',
        'admin.second_factor.recovery_rotation_denied',
        'admin.second_factor.recovery_reset_password_denied',
    ];

    private const ACCOUNT_ACTIONS = ['account.second_factor.signin_denied'];

    public function index(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $snapshot = $request->user();
            abort_unless($snapshot instanceof User
                && $snapshot->role === 'admin'
                && $snapshot->account_status === 'active', 403);
            $current = AdminTransactionAuthority::requireCurrent($snapshot);

            $v = $request->validate([
                'window' => 'sometimes|required|in:1h,24h,7d',
                'scope' => 'sometimes|required|in:admin,account',
                'actor_id' => ['sometimes', 'bail', 'regex:/\A[1-9][0-9]{0,15}\z/', 'integer', 'between:1,9007199254740991'],
            ]);
            $scope = $v['scope'] ?? 'admin';
            $actions = $scope === 'admin' ? self::ACTIONS : self::ACCOUNT_ACTIONS;
            $window = $v['window'] ?? '24h';
            $hours = match ($window) {
                '1h' => 1,
                '24h' => 24,
                '7d' => 168,
            };
            $asOf = now('UTC');
            $from = $asOf->copy()->subHours($hours);
            $limit = 500;

            $query = DB::table('audit_events')
                ->whereIn('action', $actions)
                ->where('created_at', '>=', $from)
                ->where('created_at', '<=', $asOf)
                // Imported older records may have newer IDs. Select the
                // newest observed timestamps, using ID only as a tie-break.
                ->orderByDesc('created_at')->orderByDesc('id')
                ->limit($limit + 1);
            if (isset($v['actor_id'])) {
                $query->where('actor_id', (int) $v['actor_id']);
            }
            $rows = $query->get(['id', 'actor_id', 'action', 'created_at']);
            $sampleTruncated = $rows->count() > $limit;
            $visible = $rows->take($limit);

            $actionCounts = array_fill_keys($actions, 0);
            $actorCounts = [];
            $unattributed = 0;
            foreach ($visible as $event) {
                $actionCounts[$event->action]++;
                // Do not coerce missing, invalid or browser-unsafe actor
                // identities into an apparently attributable account.
                $raw = $event->actor_id;
                $id = (is_int($raw) || is_string($raw))
                    && preg_match('/\A[1-9][0-9]{0,15}\z/', (string) $raw) === 1
                    ? filter_var($raw, FILTER_VALIDATE_INT) : false;
                if ($id !== false && $id <= 9007199254740991) {
                    $actorCounts[$id] = ($actorCounts[$id] ?? 0) + 1;
                } else {
                    $unattributed++;
                }
            }
            // Stable tie order is actor ID ascending, not database encounter order.
            ksort($actorCounts, SORT_NUMERIC);
            arsort($actorCounts, SORT_NUMERIC);
            $actors = [];
            foreach (array_slice($actorCounts, 0, 25, true) as $id => $count) {
                $actors[] = ['actor_id' => (int) $id, 'observed_denials' => $count];
            }

            // Successful inspection is auditable without storing private
            // account names, raw requests, factor codes or source payloads.
            DB::table('audit_events')->insert([
                'actor_id' => $current->id,
                'action' => 'admin.private_list.security_denials_viewed',
                'subject' => ($scope === 'account' ? 'account:' : '').(isset($v['actor_id'])
                    ? $window.':actor:'.$v['actor_id'] : $window.':all'),
                'created_at' => now(),
            ]);

            return response()->json([
                'window' => $window,
                'actor_id' => isset($v['actor_id']) ? (int) $v['actor_id'] : null,
                'from' => $from->toISOString(),
                'as_of' => $asOf->toISOString(),
                'scope' => $scope,
                'source' => $scope === 'admin' ? 'existing_admin_mfa_denial_audit_only' : 'account_mfa_signin_denial_audit_only',
                'observed_denials' => $visible->count(),
                'per_action' => $actionCounts,
                'top_actors' => $actors,
                'unattributed_denials' => $unattributed,
                'other_attributed_denials' => array_sum(array_slice($actorCounts, 25, null, true)),
                'sample_limit' => $limit,
                'sample_truncated' => $sampleTruncated,
                'complete_for_selected_actions' => ! $sampleTruncated,
                'suspicious_activity_verified' => false,
                'incident_confirmed' => false,
                'automated_action_taken' => false,
            ])->header('Cache-Control', 'no-store, private');
        });
    }
}
