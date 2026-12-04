<?php

namespace App\Http\Controllers;

use App\Security\AdminTransactionAuthority;
use App\Services\Operations\ObservationClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AdminRegionalRolloutController extends Controller
{
    private const DOMAINS = ['legal', 'payments', 'tax', 'telecom', 'charging_partners'];

    public function show(Request $request, string $country): JsonResponse
    {
        return DB::transaction(function () use ($request, $country) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $region = $this->region($country);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'region.rollout_review_summary_viewed',
                'subject' => $country.':'.$region->configuration_revision,
                'created_at' => now('UTC'),
            ]);

            return response()->json($this->report($region))->header('Cache-Control', 'private, no-store');
        });
    }

    public function record(Request $request, string $country): JsonResponse
    {
        return DB::transaction(function () use ($request, $country) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $values = $request->validate([
                'configuration_revision' => 'required|integer|min:1|max:9007199254740991',
                'domain' => ['required', Rule::in(self::DOMAINS)],
                'decision' => ['required', Rule::in(['reviewed', 'blocked'])],
                'evidence_reference' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D'],
                'expected_review_id' => 'present|nullable|integer|min:1|max:9007199254740991',
            ]);

            $region = $this->region($country);
            abort_unless((int) $region->configuration_revision === (int) $values['configuration_revision'],
                409, 'Regional configuration changed. Refresh before recording a review.');

            $latest = DB::table('regional_rollout_reviews')
                ->where('country', $country)
                ->where('configuration_revision', $region->configuration_revision)
                ->where('domain', $values['domain'])
                ->orderByDesc('id')->first();
            if ($latest) {
                $this->assertReview($latest, now('UTC')->toImmutable());
            }
            $latestId = $latest ? (int) $latest->id : null;
            $expectedId = $values['expected_review_id'] === null ? null : (int) $values['expected_review_id'];
            // Only the original reviewer can replay their recorded decision.
            // A different Admin must acknowledge the current review and create
            // their own auditable decision, even when the reference is identical.
            if ($latest && (int) $latest->reviewer_id === $actor->id
                && $latest->decision === $values['decision']
                && $latest->evidence_reference === $values['evidence_reference']) {
                return response()->json($this->report($region))->header('Cache-Control', 'private, no-store');
            }

            abort_unless($latestId === $expectedId, 409, 'The review changed. Refresh before recording a new decision.');
            $id = DB::table('regional_rollout_reviews')->insertGetId([
                'country' => $country,
                'configuration_revision' => $region->configuration_revision,
                'domain' => $values['domain'],
                'decision' => $values['decision'],
                'evidence_reference' => $values['evidence_reference'],
                'reviewer_id' => $actor->id,
                'recorded_at' => now('UTC'),
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'region.rollout_review_recorded',
                'subject' => $country.':'.$id,
                'created_at' => now('UTC'),
            ]);

            return response()->json($this->report($region), 201)->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    /** Read bounded, revision-specific evidence history; never authorize rollout. */
    public function history(Request $request, string $country): JsonResponse
    {
        return DB::transaction(function () use ($request, $country) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $values = $request->validate([
                'configuration_revision' => 'required|integer|min:1|max:9007199254740991',
                'domain' => ['required', Rule::in(self::DOMAINS)],
                'before_id' => 'sometimes|integer|min:1|max:9007199254740991',
            ]);
            $region = $this->region($country);
            $revision = (int) $values['configuration_revision'];
            abort_if($revision > (int) $region->configuration_revision, 409, 'Regional configuration changed.');
            $query = DB::table('regional_rollout_reviews')
                ->where('country', $country)->where('configuration_revision', $revision)
                ->where('domain', $values['domain']);
            $before = isset($values['before_id']) ? (int) $values['before_id'] : null;
            if ($before !== null) {
                abort_unless((clone $query)->where('id', $before)->exists(), 409, 'Review history cursor changed.');
                $query->where('id', '<', $before);
            }
            $rows = $query->orderByDesc('id')->limit(26)
                ->get(['id', 'decision', 'evidence_reference', 'recorded_at']);
            $observedAt = now('UTC')->toImmutable();
            foreach ($rows as $row) {
                $this->assertReview($row, $observedAt);
            }
            $hasMore = $rows->count() > 25;
            $entries = $rows->take(25)->map(fn ($row) => [
                'review_id' => (int) $row->id,
                'decision' => $row->decision,
                'evidence_reference' => $row->evidence_reference,
                'recorded_at' => $row->recorded_at,
            ])->values();
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'region.rollout_review_history_viewed',
                'subject' => $country.':'.$revision.':'.$values['domain'],
                'created_at' => now('UTC'),
            ]);

            return response()->json([
                'country' => $country,
                'configuration_revision' => $revision,
                'current_configuration_revision' => (int) $region->configuration_revision,
                'domain' => $values['domain'],
                'before_id' => $before,
                'entries' => $entries,
                'next_before_id' => $hasMore ? $entries->last()['review_id'] : null,
                'external_evidence_verified' => false,
                'rollout_authorized' => false,
            ])->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    private function region(string $country): object
    {
        $region = DB::table('regions')->where('country', $country)->lockForUpdate()->firstOrFail();
        abort_unless((int) $region->configuration_revision >= 1
            && (int) $region->configuration_revision <= 9007199254740991,
            409, 'Regional configuration revision cannot be verified.');

        return $region;
    }

    /** Historical/imported evidence must satisfy the same contract as new decisions. */
    private function assertReview(object $review, CarbonImmutable $observedAt): void
    {
        $recorded = ObservationClock::parse($review->recorded_at);
        abort_unless((int) $review->id >= 1 && (int) $review->id <= 9007199254740991
            && in_array($review->decision, ['reviewed', 'blocked'], true)
            && is_string($review->evidence_reference)
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/', $review->evidence_reference) === 1
            && $recorded !== null && $recorded <= $observedAt,
            409, 'Regional review evidence cannot be verified.');
    }

    private function report(object $region): array
    {
        $latestIds = DB::table('regional_rollout_reviews')
            ->where('country', $region->country)
            ->where('configuration_revision', $region->configuration_revision)
            ->groupBy('domain')->selectRaw('MAX(id)');
        $reviews = DB::table('regional_rollout_reviews')
            ->whereIn('id', $latestIds)
            ->get(['id', 'domain', 'decision', 'evidence_reference', 'recorded_at'])
            ->keyBy('domain');

        $observedAt = now('UTC')->toImmutable();
        foreach ($reviews as $domain => $review) {
            abort_unless(in_array($domain, self::DOMAINS, true), 409, 'Regional review domain cannot be verified.');
            $this->assertReview($review, $observedAt);
        }

        return [
            'country' => $region->country,
            'configuration_revision' => (int) $region->configuration_revision,
            'checks' => array_map(function (string $domain) use ($reviews) {
                $review = $reviews->get($domain);

                return [
                    'domain' => $domain,
                    'review_id' => $review ? (int) $review->id : null,
                    'decision' => $review?->decision ?? 'pending',
                    'evidence_reference' => $review?->evidence_reference,
                    'recorded_at' => $review?->recorded_at,
                ];
            }, self::DOMAINS),
            'external_evidence_verified' => false,
            'rollout_authorized' => false,
        ];
    }
}
