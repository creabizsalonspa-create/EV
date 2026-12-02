<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VendorOps\VendorCompany;
use App\Security\AdminTransactionAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminAccountDirectoryController extends Controller
{
    private const COMPANY_PREVIEW_LIMIT = 5;

    /**
     * Bounded Admin account and business-review directory.
     *
     * Do not serialize full User or VendorCompany models: those contain
     * credentials, recovery data, KYC material and other private fields.
     */
    public function index(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $actor = AdminTransactionAuthority::requireCurrent(
                $this->requireActiveAdmin($request)
            );

            $filters = $request->validate([
                'q' => 'sometimes|required|string|max:100',
                'role' => 'sometimes|required|in:customer,vendor,admin',
                'account_status' => 'sometimes|required|in:active,suspended',
                'verified' => 'sometimes|required|in:yes,no',
                'company_q' => 'sometimes|required|string|max:100',
                'company_country' => ['sometimes', 'required', 'regex:/^[A-Z]{2}$/D'],
                'company_status' => 'sometimes|required|in:draft,submitted,approved,rejected,changes_requested,suspended',
                'page' => 'sometimes|integer|min:1|max:100000',
            ]);

            $query = User::query()->select([
                'id', 'name', 'email', 'role', 'locale', 'email_verified_at', 'account_status', 'created_at', 'auth_epoch',
            ]);

            if (isset($filters['q'])) {
                $term = trim($filters['q']);
                abort_if($term === '', 422, 'Enter an account search term.');
                $operator = match (DB::connection()->getDriverName()) {
                    'pgsql' => 'ILIKE',
                    'sqlite' => 'LIKE',
                    default => throw new \LogicException('Unsupported Admin account directory database.'),
                };
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
                $query->where(function ($q) use ($operator, $pattern) {
                    $q->whereRaw("name $operator ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("email $operator ? ESCAPE '!'", [$pattern]);
                });
            }

            // Multiple business filters must match the SAME owned company.
            // Separate WHERE EXISTS clauses could falsely match two unrelated
            // companies owned by one account (e.g. UAE approved + CA rejected).
            if (isset($filters['company_q']) || isset($filters['company_country'])
                || isset($filters['company_status'])) {
                $query->whereExists(function ($company) use ($filters) {
                    $company->selectRaw('1')->from('vendor_companies')
                        ->whereColumn('vendor_companies.owner_id', 'users.id');
                    if (isset($filters['company_q'])) {
                        // Match literal business text (including %, _, and !) on
                        // supported databases, with case-insensitive lookup.
                        $operator = match (DB::connection()->getDriverName()) {
                            'pgsql' => 'ILIKE',
                            'sqlite' => 'LIKE',
                            default => throw new \LogicException('Unsupported Admin business directory database.'),
                        };
                        $needle = trim($filters['company_q']);
                        abort_if($needle === '', 422, 'Enter a business search term.');
                        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle).'%';
                        $company->whereRaw("vendor_companies.legal_name $operator ? ESCAPE '!'", [$pattern]);
                    }
                    if (isset($filters['company_country'])) {
                        $company->where('vendor_companies.country', $filters['company_country']);
                    }
                    if (isset($filters['company_status'])) {
                        $company->where('vendor_companies.status', $filters['company_status']);
                    }
                });
            }

            if (isset($filters['role'])) {
                $query->where('role', $filters['role']);
            }

            if (isset($filters['account_status'])) {
                $query->where('account_status', $filters['account_status']);
            }

            if (isset($filters['verified'])) {
                if ($filters['verified'] === 'yes') {
                    $query->whereNotNull('email_verified_at');
                } else {
                    $query->whereNull('email_verified_at');
                }
            }

            $page = $query->orderByDesc('id')->paginate(25)->appends($filters);
            $ids = $page->getCollection()->pluck('id');
            // Bound nested data as well as the account page. The window
            // selects at most five company rows per owner and retains the
            // exact total from the same database statement.
            $ranked = VendorCompany::query()->whereIn('owner_id', $ids)
                ->select(['id', 'owner_id', 'legal_name', 'country', 'status', 'reviewed_at'])
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY owner_id ORDER BY id DESC) AS preview_rank')
                ->selectRaw('COUNT(*) OVER (PARTITION BY owner_id) AS company_total');
            $companies = DB::query()->fromSub($ranked, 'ranked_companies')
                ->where('preview_rank', '<=', self::COMPANY_PREVIEW_LIMIT)
                ->orderByDesc('id')->get()->groupBy('owner_id');

            $view = $page->through(function (User $user) use ($companies) {
                $owned = $companies->get($user->id) ?? collect();

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'account_status' => $user->account_status,
                    'moderation_revision' => $user->role === 'admin' ? null : (string) $user->auth_epoch,
                    'locale' => $user->locale,
                    'email_verified' => $user->email_verified_at !== null,
                    'created_at' => $user->created_at,
                    'company_total' => (int) ($owned->first()->company_total ?? 0),
                    'companies' => $owned->map(fn ($company) => $this->companySummary($company))->values(),
                ];
            });

            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.private_list.accounts_viewed',
                'subject' => isset($filters['role'])
                    ? 'role:'.$filters['role'] : 'all',
                'created_at' => now(),
            ]);

            return response()->json($view)->header('Cache-Control', 'no-store, private');
        });
    }

    private function companySummary(object $company): array
    {
        return [
            'id' => (int) $company->id,
            'legal_name' => $company->legal_name,
            'country' => $company->country,
            'status' => $company->status,
            'reviewed_at' => $company->reviewed_at,
        ];
    }

    /** Full owned-company directory, separate from the bounded account preview. */
    public function companies(Request $request, User $target)
    {
        return DB::transaction(function () use ($request, $target) {
            $actor = AdminTransactionAuthority::requireCurrent($this->requireActiveAdmin($request));
            $input = $request->validate(['page' => 'sometimes|integer|min:1|max:100000']);
            $owner = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            $page = VendorCompany::where('owner_id', $owner->id)->orderByDesc('id')
                ->paginate(25, ['id', 'legal_name', 'country', 'status', 'reviewed_at'], 'page', (int) ($input['page'] ?? 1));
            abort_if($page->currentPage() > $page->lastPage(), 422, 'Company directory page is outside the available range.');
            $page->through(fn ($company) => $this->companySummary($company));

            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.private_list.owned_companies_viewed',
                'subject' => (string) $owner->id,
                'created_at' => now(),
            ]);

            return response()->json($page->toArray() + ['target_user_id' => $owner->id])
                ->header('Cache-Control', 'no-store, private');
        }, 3);
    }

    private function requireActiveAdmin(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User
            && $actor->role === 'admin'
            && $actor->account_status === 'active', 403);

        return $actor;
    }

    /**
     * Admin-only, version-bound moderation decision. Never accepts account
     * role changes or exposes encrypted private review reasons in the catalog.
     */
    public function moderate(Request $request, User $target)
    {
        $actor = $this->requireActiveAdmin($request);
        // Validate the normalized explanation even when global input
        // trimming is unavailable. Do not write whitespace-only evidence
        // to the encrypted moderation ledger.
        if (is_string($request->input('reason'))) {
            $request->merge(['reason' => trim($request->input('reason'))]);
        }
        $input = $request->validate([
            'expected_status' => 'required|in:active,suspended',
            'expected_revision' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,18})\z/'],
            'account_status' => 'required|in:active,suspended',
            'reason' => 'required|string|min:10|max:2000',
        ]);

        abort_if($actor->id === $target->id || $target->role === 'admin', 403);
        abort_if($input['account_status'] === $input['expected_status'], 422, 'Choose a different moderation state.');

        return DB::transaction(function () use ($actor, $target, $input) {
            // The request's authenticated User may predate a role, status or
            // credential change. Lock current Admin authority first.
            AdminTransactionAuthority::requireCurrent($actor);
            $account = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            // Revalidate role/status under lock; stale decisions must not
            // overwrite another review or disable an administrator.
            abort_if($account->role === 'admin' || $actor->id === $account->id, 403);
            abort_unless($account->account_status === $input['expected_status'], 409, 'Account state changed. Refresh before reviewing.');
            // Every client must present the generation it reviewed. A
            // status-only request can otherwise survive suspend/restore ABA.
            abort_unless(hash_equals((string) $account->auth_epoch, $input['expected_revision']),
                409, 'Account generation changed. Refresh before reviewing.');
            abort_unless((int) $account->auth_epoch >= 0 && (int) $account->auth_epoch < PHP_INT_MAX,
                409, 'Account generation cannot be advanced safely.');

            $account->forceFill([
                'account_status' => $input['account_status'],
                // Every moderation transition revokes old browser session
                // grants, even when the session driver is not database.
                'auth_epoch' => (int) $account->auth_epoch + 1,
                'suspended_at' => $input['account_status'] === 'suspended' ? now() : null,
                'remember_token' => Str::random(60),
            ])->save();

            // Immediately end every known bearer token and database session.
            // AccountStatusGate also blocks any already-in-flight credential
            // after this transaction commits.
            $account->tokens()->delete();
            DB::table('sessions')->where('user_id', $account->id)->delete();
            DB::table('password_reset_tokens')->where('email', $account->email)->delete();

            DB::table('admin_account_moderations')->insert([
                'target_user_id' => $account->id,
                'actor_user_id' => $actor->id,
                'from_status' => $input['expected_status'],
                'to_status' => $input['account_status'],
                'reason_encrypted' => Crypt::encryptString($input['reason']),
                'created_at' => now(),
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.account.'.$input['account_status'],
                'subject' => (string) $account->id,
                'created_at' => now(),
            ]);

            return response()->json([
                'id' => $account->id,
                'account_status' => $account->account_status,
                'moderation_revision' => (string) $account->auth_epoch,
            ])->header('Cache-Control', 'no-store, private');
        });
    }

    public function moderationHistory(Request $request, User $target)
    {
        return DB::transaction(function () use ($request, $target) {
            AdminTransactionAuthority::requireCurrent(
                $this->requireActiveAdmin($request)
            );
            $page = $request->validate(['page' => 'sometimes|integer|min:1|max:100000']);
            $history = DB::table('admin_account_moderations')
                ->where('target_user_id', $target->id)
                ->orderByDesc('id')
                ->paginate(25, ['*'], 'page', (int) ($page['page'] ?? 1));
            abort_if($history->currentPage() > $history->lastPage(), 422, 'Review history page is outside the available range.');
            $history->through(fn ($event) => [
                'id' => $event->id,
                'actor_user_id' => $event->actor_user_id,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'reason' => Crypt::decryptString($event->reason_encrypted),
                'created_at' => $event->created_at,
            ]);

            // The private reason is for authorized reviewers, not audit logs.
            DB::table('audit_events')->insert([
                'actor_id' => $request->user()->id,
                'action' => 'admin.private_history.account_viewed',
                'subject' => (string) $target->id,
                'created_at' => now(),
            ]);

            return response()->json($history->toArray() + ['target_user_id' => $target->id])->header('Cache-Control', 'no-store, private');
        });
    }
}
