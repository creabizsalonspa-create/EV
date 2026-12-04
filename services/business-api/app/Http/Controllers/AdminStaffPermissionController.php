<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorCompanyStaff;
use App\Security\AdminTransactionAuthority;
use App\Services\VendorOps\VendorAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminStaffPermissionController extends Controller
{
    private function activeAdmin(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User
            && $actor->role === 'admin'
            && $actor->account_status === 'active', 403);

        return $actor;
    }

    /** Advisory review of this delegated grant only; not a live access decision. */
    private function delegationReview(VendorCompanyStaff $staff, ?VendorCompany $company, ?User $user, array $permissions, bool $integrity): string
    {
        if ($staff->admin_revoked_at !== null) {
            return 'held';
        }
        if ($staff->status !== 'active') {
            return 'inactive_membership';
        }
        if (! $company || ! $user || ! $integrity) {
            return 'not_evaluable';
        }
        if ($user->account_status !== 'active') {
            return 'inactive_account';
        }
        if (! $user->hasVerifiedEmail()) {
            return 'email_unverified';
        }
        if ($permissions === [] || array_intersect($permissions, VendorAccess::PERMISSIONS) === []) {
            return 'no_recognized_scopes';
        }

        return 'stored_scopes_present';
    }

    /**
     * A bounded read-only view of the *existing* company staff grants.
     * The underlying VendorAccess permission checks remain authoritative.
     */
    public function index(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $actor = AdminTransactionAuthority::requireCurrent(
                $this->activeAdmin($request)
            );
            $input = $request->validate([
                'company_id' => 'sometimes|integer|min:1|max:9007199254740991',
                'user_id' => 'sometimes|integer|min:1|max:9007199254740991',
                'status' => 'sometimes|in:active,invited,revoked',
                'hold' => 'sometimes|in:held,unheld',
                'page' => 'sometimes|integer|min:1|max:100000',
            ]);

            $query = VendorCompanyStaff::query()->select([
                'id', 'company_id', 'user_id', 'status', 'permissions',
                'invitation_version', 'accepted_at', 'admin_revoked_at',
            ]);
            if (isset($input['company_id'])) {
                $query->where('company_id', $input['company_id']);
            }
            if (isset($input['user_id'])) {
                $query->where('user_id', $input['user_id']);
            }
            if (isset($input['status'])) {
                $query->where('status', $input['status']);
            }
            if (($input['hold'] ?? null) === 'held') {
                $query->whereNotNull('admin_revoked_at');
            } elseif (($input['hold'] ?? null) === 'unheld') {
                $query->whereNull('admin_revoked_at');
            }

            $page = $query->orderByDesc('id')->paginate(25)->appends($input);
            $rows = $page->getCollection();
            $companies = VendorCompany::query()
                ->whereIn('id', $rows->pluck('company_id'))
                ->get(['id', 'legal_name', 'country'])
                ->keyBy('id');
            $users = User::query()
                ->whereIn('id', $rows->pluck('user_id'))
                ->get(['id', 'name', 'email', 'account_status', 'email_verified_at'])
                ->keyBy('id');

            $view = $page->through(function (VendorCompanyStaff $staff) use ($companies, $users) {
                $company = $companies->get($staff->company_id);
                $user = $users->get($staff->user_id);
                $permissions = $staff->permissions;
                // A malformed legacy row remains reviewable and revocable,
                // but never displays arbitrary values as permission scopes.
                $integrity = is_array($permissions) && array_is_list($permissions)
                    && count($permissions) <= count(VendorAccess::PERMISSIONS)
                    && collect($permissions)->every(fn ($scope) => in_array($scope, VendorAccess::PERMISSIONS, true))
                    && count(array_unique($permissions)) === count($permissions);
                $permissions = $integrity ? $permissions : [];

                return [
                    'id' => $staff->id,
                    'company_id' => $staff->company_id,
                    'user_id' => $staff->user_id,
                    'status' => $staff->status,
                    'permissions' => $permissions,
                    'permissions_integrity' => $integrity,
                    'delegation_review' => $this->delegationReview($staff, $company, $user, $permissions, $integrity),
                    'invitation_version' => $staff->invitation_version,
                    'accepted_at' => $staff->accepted_at,
                    'admin_emergency_hold' => $staff->admin_revoked_at !== null,
                    'company' => $company ? [
                        'id' => $company->id,
                        'name' => $company->legal_name,
                        'country' => $company->country,
                    ] : null,
                    'user' => $user ? [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'account_status' => $user->account_status,
                        'email_verified' => $user->hasVerifiedEmail(),
                    ] : null,
                ];
            });

            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.private_list.staff_viewed',
                'subject' => isset($input['company_id'])
                    ? 'company:'.$input['company_id'] : 'all',
                'created_at' => now(),
            ]);

            return response()->json($view->toArray() + ['filters' => [
                'company_id' => isset($input['company_id']) ? (int) $input['company_id'] : null,
                'user_id' => isset($input['user_id']) ? (int) $input['user_id'] : null,
                'status' => $input['status'] ?? null,
                'hold' => $input['hold'] ?? null,
            ]])->header('Cache-Control', 'no-store, private');
        });
    }

    /**
     * Emergency revocation by Admin. Does not create a competing RBAC ledger
     * or revoke the person's unrelated company/consumer credentials.
     */
    public function revoke(Request $request, VendorCompanyStaff $membership)
    {
        $actor = $this->activeAdmin($request);
        // Enforce the minimum on the explanation actually stored, not
        // whitespace padding supplied by a direct API caller.
        if (is_string($request->input('reason'))) {
            $request->merge(['reason' => trim($request->input('reason'))]);
        }
        $input = $request->validate([
            'expected_version' => 'required|integer|min:1',
            'reason' => 'required|string|min:10|max:2000',
        ]);

        return DB::transaction(function () use ($actor, $membership, $input) {
            AdminTransactionAuthority::requireCurrent($actor);
            $locked = VendorCompanyStaff::whereKey($membership->id)
                ->lockForUpdate()->firstOrFail();
            // A company owner might revoke a membership just before the
            // administrator acts. Admin can still place a durable hold on
            // owner-revoked records, but cannot double-revoke an existing hold.
            abort_unless(in_array($locked->status, ['active', 'invited', 'revoked'], true)
                && $locked->admin_revoked_at === null,
                409, 'Membership is already under an administrator hold.');
            abort_unless($locked->invitation_version === (int) $input['expected_version'],
                409, 'Staff permissions changed. Refresh before revoking.');

            $previousVersion = $locked->invitation_version;
            $locked->status = 'revoked';
            $locked->admin_revoked_at = now();
            $locked->invitation_version = $previousVersion + 1;
            $locked->save();

            DB::table('admin_permission_revocations')->insert([
                'membership_id' => $locked->id,
                'actor_user_id' => $actor->id,
                'replaced_version' => $previousVersion,
                'action' => 'revoked',
                'reason_encrypted' => Crypt::encryptString($input['reason']),
                'created_at' => now(),
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.permission.revoked',
                'subject' => (string) $locked->id,
                'created_at' => now(),
            ]);

            return response()->json([
                'id' => $locked->id,
                'status' => 'revoked',
                'invitation_version' => $locked->invitation_version,
                'admin_emergency_hold' => true,
            ])->header('Cache-Control', 'no-store, private');
        });
    }

    /**
     * Release an administrative hold but do NOT regrant access. The company
     * owner must send a new invite, and the staff user must accept it afresh.
     */
    public function release(Request $request, VendorCompanyStaff $membership)
    {
        $actor = $this->activeAdmin($request);
        // Enforce the minimum on the explanation actually stored, not
        // whitespace padding supplied by a direct API caller.
        if (is_string($request->input('reason'))) {
            $request->merge(['reason' => trim($request->input('reason'))]);
        }
        $input = $request->validate([
            'expected_version' => 'required|integer|min:1',
            'reason' => 'required|string|min:10|max:2000',
        ]);

        return DB::transaction(function () use ($actor, $membership, $input) {
            AdminTransactionAuthority::requireCurrent($actor);
            $locked = VendorCompanyStaff::whereKey($membership->id)
                ->lockForUpdate()->firstOrFail();
            // A legacy writer may have incorrectly marked a held membership
            // active. Admin may resolve that hold, but must never turn the
            // release into an access grant.
            abort_unless($locked->admin_revoked_at !== null,
                409, 'No emergency hold to release.');
            abort_unless($locked->invitation_version === (int) $input['expected_version'],
                409, 'Staff permissions changed. Refresh before releasing.');

            $previousVersion = $locked->invitation_version;
            $locked->status = 'revoked';
            $locked->admin_revoked_at = null;
            $locked->invitation_version = $previousVersion + 1;
            $locked->save();

            DB::table('admin_permission_revocations')->insert([
                'membership_id' => $locked->id,
                'actor_user_id' => $actor->id,
                'replaced_version' => $previousVersion,
                'action' => 'released',
                'reason_encrypted' => Crypt::encryptString($input['reason']),
                'created_at' => now(),
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.permission.hold_released',
                'subject' => (string) $locked->id,
                'created_at' => now(),
            ]);

            return response()->json([
                'id' => $locked->id,
                'status' => 'revoked',
                'invitation_version' => $locked->invitation_version,
                'admin_emergency_hold' => false,
                'requires_fresh_invitation' => true,
            ])->header('Cache-Control', 'no-store, private');
        });
    }

    public function restrict(Request $request, VendorCompanyStaff $membership)
    {
        $actor = $this->activeAdmin($request);
        if (is_string($request->input('reason'))) {
            $request->merge(['reason' => trim($request->input('reason'))]);
        }
        $input = $request->validate([
            'expected_version' => 'required|integer|min:1|max:2147483646',
            'permissions' => 'required|array|list|min:1|max:4',
            'permissions.*' => ['required', 'string', 'distinct:strict', Rule::in(VendorAccess::PERMISSIONS)],
            'reason' => 'required|string|min:10|max:2000',
        ]);

        return DB::transaction(function () use ($actor, $membership, $input) {
            AdminTransactionAuthority::requireCurrent($actor);
            $locked = VendorCompanyStaff::whereKey($membership->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'active' && $locked->admin_revoked_at === null,
                409, 'Only an active grant can be restricted.');
            abort_unless($locked->invitation_version === (int) $input['expected_version'],
                409, 'Staff permissions changed. Refresh before restricting.');

            $previous = $locked->permissions;
            $requested = $input['permissions'];
            abort_unless(is_array($previous) && array_is_list($previous)
                && collect($previous)->every(fn ($scope) => in_array($scope, VendorAccess::PERMISSIONS, true))
                && count(array_unique($previous)) === count($previous), 409, 'Stored permission scopes require review.');
            abort_unless(count($requested) < count($previous) && array_diff($requested, $previous) === [],
                422, 'Choose a strict subset of the current grant.');

            $previousVersion = $locked->invitation_version;
            $locked->permissions = array_values(array_intersect($previous, $requested));
            $locked->invitation_version = $previousVersion + 1;
            $locked->save();

            DB::table('admin_permission_revocations')->insert([
                'membership_id' => $locked->id,
                'actor_user_id' => $actor->id,
                'replaced_version' => $previousVersion,
                'action' => 'restricted',
                'reason_encrypted' => Crypt::encryptString($input['reason']),
                'created_at' => now(),
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.permission.restricted',
                'subject' => (string) $locked->id,
                'created_at' => now(),
            ]);

            return response()->json([
                'id' => $locked->id,
                'status' => 'active',
                'permissions' => $locked->permissions,
                'invitation_version' => $locked->invitation_version,
            ])->header('Cache-Control', 'no-store, private');
        }, 3);
    }

    public function revocations(Request $request, VendorCompanyStaff $membership)
    {
        return DB::transaction(function () use ($request, $membership) {
            $actor = AdminTransactionAuthority::requireCurrent(
                $this->activeAdmin($request)
            );
            // Confidential histories must reject malformed/unbounded paging
            // before returning decrypted reasons or recording a view audit.
            $input = $request->validate(['page' => 'sometimes|integer|min:1|max:100000']);
            $history = DB::table('admin_permission_revocations')
                ->where('membership_id', $membership->id)
                ->orderByDesc('id')
                ->paginate(25, ['*'], 'page', (int) ($input['page'] ?? 1));
            abort_if($history->currentPage() > $history->lastPage(), 422, 'Review history page is outside the available range.');
            $history->through(fn ($entry) => [
                    'id' => $entry->id,
                    'actor_user_id' => $entry->actor_user_id,
                    'replaced_version' => $entry->replaced_version,
                    'action' => $entry->action,
                    'reason' => Crypt::decryptString($entry->reason_encrypted),
                    'created_at' => $entry->created_at,
                ]);

            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.private_history.staff_viewed',
                'subject' => (string) $membership->id,
                'created_at' => now(),
            ]);

            return response()->json($history->toArray() + [
                'membership_id' => $membership->id,
            ])->header('Cache-Control', 'no-store, private');
        });
    }
}
