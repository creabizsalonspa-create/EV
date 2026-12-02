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

    /**
     * Internal readiness only: an independent reviewer confirms the exact
     * configuration and five referenced decisions, never external approval.
     */
    public function packet(Request $request, string $country): JsonResponse
    {
        return DB::transaction(function () use ($request, $country) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $region = $this->region($country);
            $packet = $this->packetState($region, $actor->id);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id, 'action' => 'region.rollout_packet_viewed',
                'subject' => $country.':'.$region->configuration_revision, 'created_at' => now('UTC'),
            ]);

            return response()->json($packet)->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function confirmPacket(Request $request, string $country): JsonResponse
    {
        return DB::transaction(function () use ($request, $country) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $values = $request->validate([
                'configuration_revision' => 'required|integer|min:1|max:9007199254740991',
                'packet_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
                'confirmed' => 'required|accepted',
            ]);
            $region = $this->region($country);
            $packet = $this->packetState($region, $actor->id);
            abort_unless($packet['configuration_revision'] === (int) $values['configuration_revision']
                && $packet['packet_hash'] !== null && hash_equals($packet['packet_hash'], $values['packet_hash']),
                409, 'Rollout packet changed. Refresh before confirming.');
            abort_unless($packet['independent_reviewer'], 403, 'A separate administrator must review this packet.');
            abort_unless($packet['ready_for_internal_review'], 409, 'Rollout packet has unresolved checks.');
            if (! $packet['internal_review_recorded']) {
                DB::table('regional_rollout_packet_reviews')->insert([
                    'country' => $country, 'configuration_revision' => $region->configuration_revision,
                    'packet_hash' => $packet['packet_hash'], 'reviewer_id' => $actor->id,
                    'reviewer_epoch' => $actor->auth_epoch, 'recorded_at' => now('UTC'),
                ]);
                DB::table('audit_events')->insert([
                    'actor_id' => $actor->id, 'action' => 'region.rollout_packet_confirmed',
                    'subject' => $country.':'.$region->configuration_revision, 'created_at' => now('UTC'),
                ]);
            }

            return response()->json($this->packetState($region, $actor->id))->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    private function packetState(object $region, int $actorId): array
    {
        $revision = (int) $region->configuration_revision;
        $snapshot = DB::table('regional_configuration_history')->where('country', $region->country)
            ->where('configuration_revision', $revision)->first();
        $configurationMatches = $snapshot !== null
            && $snapshot->currency === $region->currency
            && (int) $snapshot->minor_units === (int) $region->minor_units
            && $snapshot->timezone === $region->timezone
            && ($snapshot->tax_bps === null ? null : (int) $snapshot->tax_bps) === ($region->tax_bps === null ? null : (int) $region->tax_bps)
            && ObservationClock::parse($snapshot->recorded_at)?->lte(now('UTC')) === true;
        $configurationValid = $configurationMatches && ! $region->commerce_enabled
            && preg_match('/^[A-Z]{3}$/D', $region->currency) === 1
            && (int) $region->minor_units >= 0 && (int) $region->minor_units <= 3
            && in_array($region->timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $region->country), true)
            && ($region->tax_bps === null || ((int) $region->tax_bps >= 0 && (int) $region->tax_bps <= 10000));
        $latestIds = DB::table('regional_rollout_reviews')->where('country', $region->country)
            ->where('configuration_revision', $revision)->whereIn('domain', self::DOMAINS)
            ->groupBy('domain')->selectRaw('MAX(id)');
        $reviews = DB::table('regional_rollout_reviews')->whereIn('id', $latestIds)->get()->keyBy('domain');
        $reviewers = $snapshot && $snapshot->reviewer_id ? [(int) $snapshot->reviewer_id] : [];
        $checks = [];
        $evidence = [];
        foreach (self::DOMAINS as $domain) {
            $row = $reviews->get($domain);
            $valid = $row && $this->validReview($row) && $row->reviewer_id !== null;
            $checks[] = ['domain' => $domain, 'review_id' => $valid ? (int) $row->id : null,
                'decision' => $valid ? $row->decision : 'pending',
                'evidence_reference' => $valid ? $row->evidence_reference : null];
            if ($valid) {
                $reviewers[] = (int) $row->reviewer_id;
                $evidence[] = [$domain, (int) $row->id, $row->decision, $row->evidence_reference,
                    (int) $row->reviewer_id, $row->recorded_at];
            }
        }
        $ready = $configurationValid && $snapshot->reviewer_id !== null
            && count($evidence) === count(self::DOMAINS)
            && collect($checks)->every(fn ($check) => $check['decision'] === 'reviewed');
        $hash = $ready ? hash('sha256', json_encode([
            'regional-rollout-packet-v1', $region->country, $revision, $snapshot->currency,
            (int) $snapshot->minor_units, $snapshot->timezone, $snapshot->tax_bps === null ? null : (int) $snapshot->tax_bps,
            (int) $snapshot->reviewer_id, $snapshot->recorded_at, $evidence,
        ], JSON_THROW_ON_ERROR)) : null;
        $receipts = DB::table('regional_rollout_packet_reviews as receipt')
            ->where('receipt.country', $region->country)->where('receipt.configuration_revision', $revision)
            ->where('receipt.packet_hash', $hash);
        $historical = $hash !== null && (clone $receipts)->exists();
        // Retained evidence does not provide current authority after revocation.
        $currentReceipts = (clone $receipts)->join('users as reviewer', 'reviewer.id', '=', 'receipt.reviewer_id')
            ->where('reviewer.role', 'admin')->where('reviewer.account_status', 'active')
            ->whereColumn('reviewer.auth_epoch', 'receipt.reviewer_epoch')
            ->whereNotIn('receipt.reviewer_id', array_values(array_unique($reviewers)))
            ->where('receipt.recorded_at', '<=', now('UTC'));
        $recorded = $hash !== null && $currentReceipts->exists();
        return [
            'country' => $region->country, 'configuration_revision' => $revision,
            'configuration' => ['currency' => $region->currency, 'minor_units' => (int) $region->minor_units,
                'timezone' => $region->timezone, 'tax_bps' => $region->tax_bps === null ? null : (int) $region->tax_bps],
            'configuration_evidence_current' => $configurationMatches,
            'configuration_valid' => $configurationValid, 'checks' => $checks,
            'ready_for_internal_review' => $ready, 'packet_hash' => $hash,
            'independent_reviewer' => ! in_array($actorId, $reviewers, true),
            'internal_review_recorded' => $recorded,
            'historical_internal_review_recorded' => $historical,
            'external_evidence_verified' => false, 'rollout_authorized' => false,
        ];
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
