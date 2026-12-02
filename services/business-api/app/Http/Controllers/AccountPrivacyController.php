<?php

namespace App\Http\Controllers;

use App\Models\AccountPrivacyRequest;
use App\Models\User;
use App\Security\AdminTransactionAuthority;
use App\Security\PrivacyOwnerAuthority;
use App\Services\Privacy\AccountDataExport;
use App\Services\Privacy\ErasureRetentionAssessment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class AccountPrivacyController extends Controller
{
    public function mine(Request $request)
    {
        $request->validate(['page' => 'sometimes|integer|min:1|max:100000']);

        return DB::transaction(function () use ($request) {
            $owner = PrivacyOwnerAuthority::requireCurrent($request->user());
            $page = AccountPrivacyRequest::query()
                ->where('user_id', $owner->id)
                ->select(['id', 'kind', 'status', 'request_details_encrypted', 'created_at', 'updated_at'])
                ->orderByDesc('id')->paginate(25)
                ->through(fn (AccountPrivacyRequest $case) => [
                    'id' => $case->id, 'kind' => $case->kind, 'status' => $case->status,
                    'details' => Crypt::decryptString($case->request_details_encrypted),
                    'created_at' => $case->created_at, 'updated_at' => $case->updated_at,
                    'copy' => app(AccountDataExport::class)->metadata($case->id),
                ]);

            return response()->json($page)->header('Cache-Control', 'no-store, private');
        }, 3);
    }

    /**
     * Captures privacy rights requests. No deletion, export or financial
     * ledger mutation is performed: those require separate authorized work.
     */
    public function submit(Request $request)
    {
        // Validate the actual stored explanation independently of global
        // request trimming, including direct native and browser API callers.
        if (is_string($request->input('details'))) {
            $request->merge(['details' => trim($request->input('details'))]);
        }
        $input = $request->validate([
            'kind' => 'required|in:access,correction,erasure',
            'details' => 'required|string|min:10|max:2000',
            'idempotency_key' => 'sometimes|required|string|min:12|max:100|regex:/^[A-Za-z0-9_-]+$/D',
        ]);
        $actor = $request->user();

        return DB::transaction(function () use ($actor, $input) {
            $actor = PrivacyOwnerAuthority::requireCurrent($actor);
            if (isset($input['idempotency_key'])) {
                $prior = AccountPrivacyRequest::where('user_id', $actor->id)
                    ->where('idempotency_key', $input['idempotency_key'])->lockForUpdate()->first();
                if ($prior) {
                    abort_unless($prior->kind === $input['kind']
                        && Crypt::decryptString($prior->request_details_encrypted) === $input['details'],
                        409, 'Request identity was used for different privacy details.');

                    return $this->receipt($prior);
                }
            }
            $already = AccountPrivacyRequest::query()
                ->where('user_id', $actor->id)
                ->where('kind', $input['kind'])
                ->whereIn('status', ['pending', 'reviewing', 'blocked_external'])
                ->lockForUpdate()->first(['id']);
            abort_if($already !== null, 409, 'An open request of this kind already exists.');

            $record = AccountPrivacyRequest::create([
                'user_id' => $actor->id,
                'kind' => $input['kind'],
                'status' => 'pending',
                'request_details_encrypted' => Crypt::encryptString($input['details']),
                'idempotency_key' => $input['idempotency_key'] ?? null,
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'privacy.requested.'.$record->kind,
                'subject' => (string) $record->id,
                'created_at' => now(),
            ]);

            return $this->receipt($record, 201);
        });
    }

    private function receipt(AccountPrivacyRequest $record, int $status = 200)
    {
        return response()->json([
            'id' => $record->id, 'kind' => $record->kind, 'status' => $record->status,
            'manual_processing_required' => true, 'automated_erasure_performed' => false,
        ], $status)->header('Cache-Control', 'no-store, private');
    }

    public function withdraw(Request $request, AccountPrivacyRequest $privacyCase)
    {
        abort_unless($privacyCase->user_id === $request->user()->id, 404);

        return DB::transaction(function () use ($request, $privacyCase) {
            $owner = PrivacyOwnerAuthority::requireCurrent($request->user());
            $record = AccountPrivacyRequest::whereKey($privacyCase->id)->lockForUpdate()->firstOrFail();
            abort_unless($record->user_id === $owner->id, 404);
            if ($record->status === 'withdrawn') {
                return $this->receipt($record);
            }
            abort_unless(in_array($record->status, ['pending', 'reviewing', 'blocked_external'], true),
                409, 'A completed review cannot be withdrawn.');
            $record->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
            DB::table('audit_events')->insert([
                'actor_id' => $owner->id, 'action' => 'privacy.request.withdrawn',
                'subject' => (string) $record->id, 'created_at' => now(),
            ]);

            return $this->receipt($record);
        });
    }

    private function admin(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User
            && $actor->role === 'admin'
            && $actor->account_status === 'active', 403);

        return $actor;
    }

    public function adminIndex(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $actor = AdminTransactionAuthority::requireCurrent($this->admin($request));
            $filters = $request->validate([
                'status' => 'sometimes|required|in:pending,reviewing,blocked_external,closed_review,withdrawn',
                'kind' => 'sometimes|required|in:access,correction,erasure',
                'user_id' => 'sometimes|integer|min:1',
                'page' => 'sometimes|integer|min:1|max:100000',
            ]);
            $query = AccountPrivacyRequest::query()->select([
                'id', 'user_id', 'kind', 'status', 'request_details_encrypted',
                'reviewed_by', 'reviewed_at', 'created_at',
            ])->selectSub(DB::table('account_privacy_request_reviews')
                ->whereColumn('privacy_request_id', 'account_privacy_requests.id')
                ->selectRaw('MAX(id)'), 'review_revision');
            foreach (['status', 'kind', 'user_id'] as $filter) {
                if (isset($filters[$filter])) {
                    $query->where($filter, $filters[$filter]);
                }
            }
            $page = $query->orderByDesc('id')->paginate(25);
            $actors = User::whereIn('id', $page->getCollection()->pluck('user_id'))
                ->get(['id', 'name', 'email', 'account_status'])->keyBy('id');

            $view = $page->through(function (AccountPrivacyRequest $case) use ($actors) {
                $owner = $actors->get($case->user_id);

                return [
                    'id' => $case->id,
                    'kind' => $case->kind,
                    'status' => $case->status,
                    'details' => Crypt::decryptString($case->request_details_encrypted),
                    'owner' => $owner ? [
                        'id' => $owner->id,
                        'name' => $owner->name,
                        'email' => $owner->email,
                        'account_status' => $owner->account_status,
                    ] : null,
                    'copy' => app(AccountDataExport::class)->metadata($case->id),
                    'review_revision' => (string) ($case->review_revision ?? 0),
                    'reviewed_by' => $case->reviewed_by,
                    'reviewed_at' => $case->reviewed_at,
                    'created_at' => $case->created_at,
                    'manual_processing_required' => true,
                    'automated_erasure_performed' => false,
                ];
            });

            // Decrypting private request details is a privileged data access.
            // Audit who viewed the queue, not the customer's plaintext reason.
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.private_list.privacy_viewed',
                'subject' => isset($filters['user_id'])
                    ? 'user:'.$filters['user_id'] : 'all',
                'created_at' => now(),
            ]);

            return response()->json($view)->header('Cache-Control', 'no-store, private');
        });
    }

    /**
     * Private append-only decision history. Customers see request status,
     * not internal reviewer notes or other accounts' confidential records.
     */
    public function erasureAssessment(Request $request, AccountPrivacyRequest $privacyCase, ErasureRetentionAssessment $assessment)
    {
        return DB::transaction(function () use ($request, $privacyCase, $assessment) {
            $admin = AdminTransactionAuthority::requireCurrent($this->admin($request));
            abort_if($privacyCase->user_id === $admin->id, 403);
            $owner = User::whereKey($privacyCase->user_id)->lockForUpdate()->firstOrFail();
            $case = AccountPrivacyRequest::whereKey($privacyCase->id)->lockForUpdate()->firstOrFail();
            abort_unless($case->user_id === $owner->id && $case->user_id !== $admin->id
                && $case->kind === 'erasure' && in_array($case->status, ['pending', 'reviewing', 'blocked_external'], true), 409);
            $report = $assessment->inspect($owner, $case);
            DB::table('audit_events')->insert([
                'actor_id' => $admin->id, 'action' => 'privacy.erasure.retention_assessed',
                'subject' => (string) $case->id, 'created_at' => now(),
            ]);

            return response()->json($report)->header('Cache-Control', 'no-store, private');
        }, 3);
    }

    public function adminHistory(Request $request, AccountPrivacyRequest $privacyCase)
    {
        $input = $request->validate(['page' => 'sometimes|integer|min:1|max:100000']);

        return DB::transaction(function () use ($request, $privacyCase, $input) {
            $actor = AdminTransactionAuthority::requireCurrent($this->admin($request));
            $case = AccountPrivacyRequest::whereKey($privacyCase->id)->lockForUpdate()->firstOrFail();

            $page = DB::table('account_privacy_request_reviews')
                ->where('privacy_request_id', $case->id)
                ->orderByDesc('id')
                ->paginate(25, ['*'], 'page', (int) ($input['page'] ?? 1));
            abort_if($page->currentPage() > $page->lastPage(), 422, 'Review history page is outside the available range.');

            $history = $page->through(fn ($event) => [
                'id' => (int) $event->id,
                'reviewer_id' => (int) $event->reviewer_id,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'note' => Crypt::decryptString($event->note_encrypted),
                'created_at' => $event->created_at,
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.private_history.privacy_viewed',
                'subject' => (string) $privacyCase->id,
                'created_at' => now(),
            ]);

            return response()->json($history->toArray() + ['request_id' => $case->id])->header('Cache-Control', 'no-store, private');
        });
    }

    public function review(Request $request, AccountPrivacyRequest $privacyCase)
    {
        $actor = $this->admin($request);
        // Append-only review notes must meet the explanatory minimum after
        // normalization, not merely through whitespace padding.
        if (is_string($request->input('review_note'))) {
            $request->merge(['review_note' => trim($request->input('review_note'))]);
        }
        $input = $request->validate([
            'expected_status' => 'required|in:pending,reviewing,blocked_external,closed_review,withdrawn',
            'expected_revision' => ['sometimes', 'required', 'string', 'regex:/^(0|[1-9][0-9]{0,18})$/D'],
            'status' => 'required|in:reviewing,blocked_external,closed_review',
            'review_note' => 'required|string|min:10|max:2000',
        ]);
        abort_if($actor->id === $privacyCase->user_id, 403,
            'A separate administrator must review their own request.');

        return DB::transaction(function () use ($actor, $privacyCase, $input) {
            // Protect this irreversible, encrypted reviewer timeline against
            // role demotion or session rotation after request authentication.
            $actor = AdminTransactionAuthority::requireCurrent($actor);
            $case = AccountPrivacyRequest::whereKey($privacyCase->id)
                ->lockForUpdate()->firstOrFail();
            abort_if($case->user_id === $actor->id, 403);
            abort_unless($case->status === $input['expected_status'], 409,
                'Request status changed. Refresh before reviewing.');

            $history = DB::table('account_privacy_request_reviews')->where('privacy_request_id', $case->id);
            $latest = (clone $history)->orderByDesc('id')->first(['id', 'to_status']);
            $revision = (string) ($latest->id ?? 0);
            abort_if($latest && $latest->to_status !== $case->status, 409, 'Review timeline requires integrity inspection.');
            if (isset($input['expected_revision'])) {
                abort_unless($input['expected_revision'] === $revision, 409, 'Review revision changed. Refresh before reviewing.');
            } else {
                // Older clients may act on a status only the first time it occurs.
                // A repeated status is ambiguous without the exact revision.
                abort_if((clone $history)->where('to_status', $case->status)->count() > 1,
                    409, 'Review revision required. Refresh using a current client.');
            }

            $allowed = [
                'pending' => ['reviewing', 'blocked_external'],
                'reviewing' => ['blocked_external', 'closed_review'],
                'blocked_external' => ['reviewing', 'closed_review'],
                'closed_review' => [],
                'withdrawn' => [],
            ];
            abort_unless(in_array($input['status'], $allowed[$case->status], true),
                409, 'Invalid privacy review transition.');
            $oldStatus = $case->status;
            $note = $input['review_note'];
            // Preserve an immutable, encrypted decision timeline before the
            // latest-status summary is advanced. Both writes are atomic.
            $decisionId = DB::table('account_privacy_request_reviews')->insertGetId([
                'privacy_request_id' => $case->id,
                'reviewer_id' => $actor->id,
                'from_status' => $oldStatus,
                'to_status' => $input['status'],
                'note_encrypted' => Crypt::encryptString($note),
                'created_at' => now(),
            ]);
            $case->update([
                'status' => $input['status'],
                'review_note_encrypted' => Crypt::encryptString($note),
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'privacy.review.'.$case->status,
                'subject' => (string) $case->id,
                'created_at' => now(),
            ]);

            return response()->json([
                'id' => $case->id,
                'status' => $case->status,
                'review_revision' => (string) $decisionId,
                'manual_processing_required' => true,
                'automated_erasure_performed' => false,
            ])->header('Cache-Control', 'no-store, private');
        });
    }
}
