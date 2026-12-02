<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AdminSecondFactorGate;
use App\Models\User;
use App\Security\AdminTransactionAuthority;
use App\Services\Operations\ObservationClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Review-only support-access governance. Never creates a target session or token. */
final class AdminImpersonationReviewController extends Controller
{
    private function actor(Request $request): User
    {
        $snapshot = $request->user();
        abort_unless($snapshot instanceof User, 403);
        $actor = AdminTransactionAuthority::requireCurrent($snapshot);
        abort_unless(AdminSecondFactorGate::verified($request, $actor), 403, 'Administrator authenticator verification is required.');
        $age = now()->timestamp - (int) $request->session()->get('admin_second_factor_verified_at');
        abort_unless($age >= 0 && $age < 300, 403, 'Fresh administrator authenticator verification is required.');

        return $actor;
    }

    /** Reject contradictory retained review evidence before disclosure or approval. */
    private function reviewExpiry(object $row): CarbonImmutable
    {
        $safe = static fn ($value) => (is_int($value) || is_string($value))
            && preg_match('/\A[1-9][0-9]{0,15}\z/', (string) $value) === 1
            && (int) $value <= 9_007_199_254_740_991;
        $created = ObservationClock::parse($row->created_at);
        $expires = ObservationClock::parse($row->expires_at);
        $decided = ObservationClock::parse($row->decided_at);
        abort_unless($safe($row->id) && $safe($row->requester_id) && $safe($row->target_id)
            && (int) $row->requester_id !== (int) $row->target_id
            && in_array($row->target_role, ['customer', 'vendor'], true)
            && in_array($row->purpose, ['support_diagnosis', 'account_issue_review'], true)
            && $created && $expires && $created->addMinutes(15)->equalTo($expires)
            && $created->lte(now('UTC')), 409, 'Review evidence requires integrity inspection.');
        $valid = match ($row->state) {
            'pending' => $row->reviewer_id === null && $row->decided_at === null,
            'approved_for_review', 'denied' => $safe($row->reviewer_id)
                && (int) $row->reviewer_id !== (int) $row->requester_id
                && (int) $row->reviewer_id !== (int) $row->target_id
                && $decided && $decided->gte($created) && $decided->lt($expires)
                && $decided->lte(now('UTC')),
            default => false,
        };
        abort_unless($valid, 409, 'Review evidence requires integrity inspection.');

        return $expires;
    }

    private function privateReason(object $row): string
    {
        try {
            $reason = Crypt::decryptString($row->reason_encrypted);
        } catch (DecryptException) {
            abort(409, 'Review reason requires integrity inspection.');
        }
        abort_unless(mb_strlen(trim($reason)) >= 20 && mb_strlen($reason) <= 1000,
            409, 'Review reason requires integrity inspection.');

        return $reason;
    }

    private function projection(object $row): array
    {
        $expired = $this->reviewExpiry($row)->lte(now('UTC'));

        return [
            'id' => (int) $row->id,
            'requester_id' => (int) $row->requester_id,
            'target_id' => (int) $row->target_id,
            'target_role' => $row->target_role,
            'purpose' => $row->purpose,
            'reason_available' => true,
            'state' => $row->state === 'pending' && $expired ? 'expired' : $row->state,
            'expires_at' => $row->expires_at,
            'reviewer_id' => $row->reviewer_id === null ? null : (int) $row->reviewer_id,
            'decided_at' => $row->decided_at,
            'session_granted' => false,
            'target_identity_assumed' => false,
            'execution_available' => false,
        ];
    }

    public function index(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $actor = $this->actor($request);
            $v = $request->validate(['page' => 'sometimes|integer|between:1,100000']);
            $page = DB::table('admin_impersonation_reviews')->orderByDesc('id')
                ->paginate(25, ['*'], 'page', (int) ($v['page'] ?? 1))
                ->through(fn ($row) => $this->projection($row));

            $this->audit($actor, (int) $page->currentPage(), 'index_viewed');

            return response()->json($page)->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    /** Explicit, audited disclosure instead of decrypting every reason in a list. */
    public function reason(Request $request, string $review)
    {
        // The route accepts only canonical positive decimal IDs.
        $review = (int) $review;

        return DB::transaction(function () use ($request, $review) {
            $actor = $this->actor($request);
            abort_unless(preg_match('/\A[1-9][0-9]{0,15}\z/', (string) $request->route('review')) === 1, 404);
            abort_unless($review > 0 && $review <= 9_007_199_254_740_991, 422);
            $row = DB::table('admin_impersonation_reviews')->where('id', $review)->lockForUpdate()->first();
            abort_unless($row, 404);
            $this->reviewExpiry($row);
            $reason = $this->privateReason($row);
            $this->audit($actor, $review, 'reason_viewed');

            return response()->json([
                'id' => $review, 'reason' => $reason,
                'session_granted' => false, 'execution_available' => false,
            ])->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function create(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $actor = $this->actor($request);
            $v = $request->validate([
                'target_id' => ['required', 'bail', 'regex:/\A[1-9][0-9]{0,15}\z/', 'integer', 'max:9007199254740991'],
                'purpose' => ['required', Rule::in(['support_diagnosis', 'account_issue_review'])],
                'reason' => 'required|string|min:20|max:1000',
            ]);
            abort_unless(mb_strlen(trim($v['reason'])) >= 20, 422);
            $target = User::whereKey((int) $v['target_id'])->lockForUpdate()->firstOrFail();
            abort_unless($target->id !== $actor->id && in_array($target->role, ['customer', 'vendor'], true)
                && $target->account_status === 'active', 403);

            $now = now('UTC');
            $prior = DB::table('admin_impersonation_reviews')->where('requester_id', $actor->id)
                ->where('target_id', $target->id)->where('state', 'pending')
                ->where('expires_at', '>', $now->toISOString())->exists();
            abort_if($prior, 409, 'An unexpired review already exists for this target.');
            $id = DB::table('admin_impersonation_reviews')->insertGetId([
                'requester_id' => $actor->id, 'target_id' => $target->id,
                'requester_epoch' => $actor->auth_epoch, 'target_epoch' => $target->auth_epoch,
                'target_role' => $target->role, 'purpose' => $v['purpose'],
                'reason_encrypted' => Crypt::encryptString(trim($v['reason'])), 'state' => 'pending',
                'created_at' => $now->toISOString(), 'expires_at' => $now->copy()->addMinutes(15)->toISOString(),
            ]);
            $this->audit($actor, $id, 'requested');

            return response()->json($this->projection(DB::table('admin_impersonation_reviews')->find($id)), 201)
                ->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function decide(Request $request, string $review)
    {
        // The route accepts only canonical positive decimal IDs.
        $review = (int) $review;

        return DB::transaction(function () use ($request, $review) {
            $actor = $this->actor($request);
            abort_unless(preg_match('/\A[1-9][0-9]{0,15}\z/', (string) $request->route('review')) === 1, 404);
            abort_unless($review > 0 && $review <= 9_007_199_254_740_991, 422);
            $v = $request->validate(['decision' => 'required|in:approve,deny']);
            $row = DB::table('admin_impersonation_reviews')->where('id', $review)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if((int) $row->requester_id === $actor->id, 403, 'Independent review is required.');
            $expires = $this->reviewExpiry($row);
            abort_unless($row->state === 'pending' && $expires->gt(now('UTC')),
                409, 'Review is no longer pending.');
            // Approval binds the exact target and requester authorization generation.
            // Denial remains possible even when either account is no longer eligible.
            if ($v['decision'] === 'approve') {
                $this->privateReason($row);
                $requester = User::whereKey($row->requester_id)->lockForUpdate()->first();
                $target = User::whereKey($row->target_id)->lockForUpdate()->first();
                abort_unless($requester && $requester->role === 'admin' && $requester->account_status === 'active'
                    && (int) $requester->auth_epoch === (int) $row->requester_epoch
                    && $target && $target->role === $row->target_role && $target->account_status === 'active'
                    && (int) $target->auth_epoch === (int) $row->target_epoch, 409, 'Review account authority changed.');
            }
            $decisionAt = now('UTC');
            abort_unless($expires->gt($decisionAt), 409, 'Review is no longer pending.');
            $state = $v['decision'] === 'approve' ? 'approved_for_review' : 'denied';
            DB::table('admin_impersonation_reviews')->where('id', $review)->update([
                'state' => $state, 'reviewer_id' => $actor->id, 'decided_at' => $decisionAt->toISOString(),
            ]);
            $this->audit($actor, $review, $state);

            return response()->json($this->projection(DB::table('admin_impersonation_reviews')->find($review)))
                ->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    private function audit(User $actor, int $id, string $state): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actor->id, 'action' => 'admin.impersonation_review.'.$state,
            'subject' => (string) $id, 'created_at' => now(),
        ]);
    }
}
