<?php

namespace App\Http\Controllers;

use App\Security\AdminTransactionAuthority;
use App\Services\Operations\ObservationClock;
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
                'actor_id' => $actor->id, 'action' => 'region.rollout_review_viewed',
                'subject' => $country.':'.$region->configuration_revision, 'created_at' => now('UTC'),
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
            $latestId = $latest ? (int) $latest->id : null;
            abort_if($latest && ! $this->validReview($latest), 409, 'Stored rollout review requires integrity inspection.');
            $expectedId = $values['expected_review_id'] === null ? null : (int) $values['expected_review_id'];
            if ($latest && $latest->decision === $values['decision']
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
            abort_unless($rows->every(fn ($row) => $this->validReview($row)), 409, 'Stored rollout review requires integrity inspection.');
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

    /** Only revisions actually recorded by the configuration transaction are historical evidence. */
    public function configurationHistory(Request $request, string $country): JsonResponse
    {
        return DB::transaction(function () use ($request, $country) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $values = $request->validate([
                'expected_revision' => 'required|integer|min:1|max:9007199254740991',
                'before_revision' => 'sometimes|integer|min:1|max:9007199254740991',
            ]);
            $region = $this->region($country);
            $current = (int) $region->configuration_revision;
            abort_unless($current === (int) $values['expected_revision'], 409, 'Regional configuration changed.');
            $query = DB::table('regional_configuration_history')->where('country', $country);
            $before = isset($values['before_revision']) ? (int) $values['before_revision'] : null;
            if ($before !== null) {
                abort_unless($before <= $current && (clone $query)->where('configuration_revision', $before)->exists(), 409);
            }
            $rows = (clone $query)->where('configuration_revision', '<=', $current)
                ->when($before !== null, fn ($q) => $q->where('configuration_revision', '<', $before))
                ->orderByDesc('configuration_revision')->limit(26)->get();
            $entries = $rows->take(25)->map(function ($row) {
                abort_unless((int) $row->configuration_revision >= 1
                    && preg_match('/^[A-Z]{3}$/D', $row->currency) === 1
                    && (int) $row->minor_units >= 0 && (int) $row->minor_units <= 3
                    && in_array($row->timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true)
                    && ($row->tax_bps === null || ((int) $row->tax_bps >= 0 && (int) $row->tax_bps <= 10000))
                    && ObservationClock::parse($row->recorded_at)?->lte(now('UTC')) === true, 409, 'Stored configuration requires integrity inspection.');

                return [
                    'configuration_revision' => (int) $row->configuration_revision,
                    'currency' => $row->currency, 'minor_units' => (int) $row->minor_units,
                    'timezone' => $row->timezone, 'tax_bps' => $row->tax_bps === null ? null : (int) $row->tax_bps,
                    'recorded_at' => $row->recorded_at,
                ];
            })->values();
            $latest = (clone $query)->orderByDesc('configuration_revision')->first();
            abort_if($latest && (int) $latest->configuration_revision > $current, 409, 'Stored configuration requires integrity inspection.');
            if ($latest && (int) $latest->configuration_revision === $current) {
                abort_unless($latest->currency === $region->currency && (int) $latest->minor_units === (int) $region->minor_units
                    && $latest->timezone === $region->timezone
                    && ($latest->tax_bps === null ? null : (int) $latest->tax_bps) === ($region->tax_bps === null ? null : (int) $region->tax_bps),
                    409, 'Current configuration differs from recorded history.');
            }
            $first = (clone $query)->min('configuration_revision');
            $count = (clone $query)->count();
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id, 'action' => 'region.configuration_history_viewed',
                'subject' => $country.':'.$current, 'created_at' => now('UTC'),
            ]);

            return response()->json([
                'country' => $country, 'current_configuration_revision' => $current,
                'before_revision' => $before, 'entries' => $entries,
                'next_before_revision' => $rows->count() > 25 ? $entries->last()['configuration_revision'] : null,
                'first_recorded_revision' => $first === null ? null : (int) $first,
                'history_complete' => $first !== null && (int) $first === 1 && $count === $current,
                'rollout_authorized' => false,
            ])->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    private function region(string $country): object
    {
        $region = DB::table('regions')->where('country', $country)->lockForUpdate()->firstOrFail();
        abort_unless((int) $region->configuration_revision >= 1 && (int) $region->configuration_revision <= 9_007_199_254_740_991, 409, 'Invalid regional configuration revision.');

        return $region;
    }

    private function validReview(object $row): bool
    {
        return (int) $row->id > 0 && (int) $row->id <= 9_007_199_254_740_991
            && in_array($row->decision, ['reviewed', 'blocked'], true)
            && is_string($row->evidence_reference)
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $row->evidence_reference) === 1
            && ObservationClock::parse($row->recorded_at)?->lte(now('UTC')) === true;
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

        return [
            'country' => $region->country,
            'configuration_revision' => (int) $region->configuration_revision,
            'checks' => array_map(function (string $domain) use ($reviews) {
                $review = $reviews->get($domain);
                abort_if($review && ! $this->validReview($review), 409, 'Stored rollout review requires integrity inspection.');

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
