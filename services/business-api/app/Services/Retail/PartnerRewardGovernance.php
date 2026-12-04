<?php

namespace App\Services\Retail;

use App\Models\User;
use App\Security\AdminTransactionAuthority;
use App\Services\Commercial\Loyalty\NoncashActivation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PartnerRewardGovernance
{
    public function __construct(private readonly PartnerRegistry $registry) {}

    public function record(User $snapshot, int $partner, ?int $review, string $decision, array $input): array
    {
        return DB::transaction(function () use ($snapshot, $partner, $review, $decision, $input) {
            $actor = AdminTransactionAuthority::requireCurrent($snapshot);
            $key = hash('sha256', 'partner-reward:'.$actor->id.':'.$input['idempotency_key']);
            $fingerprint = hash('sha256', json_encode([$partner, $review, $decision, $input], JSON_THROW_ON_ERROR));
            DB::table('retail_partners')->where('id', $partner)->lockForUpdate()->firstOrFail();
            $terms = $this->currentPartnerTerms($partner);
            $prior = DB::table('partner_reward_review_events')->where('request_key', $key)->first();
            if ($prior) {
                abort_unless(hash_equals($prior->fingerprint, $fingerprint), 409, 'Reward review request content changed.');

                return $this->projection($this->forPartner($partner, $prior->review_id), $terms);
            }

            if ($decision === 'propose') {
                abort_unless($terms['currently_effective'] && $terms['revision'] === $input['expected_partner_revision'], 409, 'Current approved partner terms are required.');
                $reward = DB::table('loyalty_rewards')->where('id', $input['reward_id'])->firstOrFail();
                $this->validateRewardTerms($reward, $terms);
                $previous = DB::table('partner_reward_reviews')->where('partner_id', $partner)
                    ->where('partner_revision', $terms['revision'])->where('reward_id', $reward->id)
                    ->orderByDesc('id')->first();
                abort_if($previous && in_array($this->latest($previous->id)->decision, ['propose', 'approve'], true), 409, 'This reward already has a pending or approved review.');

                $review = DB::table('partner_reward_reviews')->insertGetId([
                    'partner_id' => $partner, 'partner_version_id' => $terms['version']->id,
                    'partner_revision' => $terms['revision'], 'reward_id' => $reward->id,
                    'proposed_by' => $actor->id, 'created_at' => now(),
                ]);
                $revision = 1;
            } else {
                $row = $this->forPartner($partner, $review);
                $latest = $this->latest($row->id);
                abort_unless((int) $latest->revision === $input['expected_revision'], 409, 'Review changed. Refresh before deciding.');
                if ($decision === 'revoke') {
                    abort_unless($latest->decision === 'approve', 409, 'Only approved reviews can be revoked.');
                } else {
                    abort_unless(in_array($decision, ['approve', 'reject'], true) && $latest->decision === 'propose', 409, 'Only pending reviews can be decided.');
                    abort_if((int) $row->proposed_by === $actor->id, 409, 'A different administrator must review the proposal.');
                    if ($decision === 'approve') {
                        abort_unless($this->termsCurrent($row, $terms), 409, 'Partner terms changed or are no longer effective.');
                        $this->validateRewardTerms(DB::table('loyalty_rewards')->find($row->reward_id), $terms);
                    }
                }
                $revision = (int) $latest->revision + 1;
            }

            DB::table('partner_reward_review_events')->insert([
                'review_id' => $review, 'actor_id' => $actor->id, 'decision' => $decision,
                'revision' => $revision, 'reason' => $input['reason'], 'request_key' => $key,
                'fingerprint' => $fingerprint, 'created_at' => now(),
            ]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id, 'action' => 'loyalty.partner_reward.'.$decision,
                'subject' => (string) $review, 'created_at' => now(),
            ]);

            return $this->projection($this->forPartner($partner, $review), $terms);
        }, 3);
    }

    public function index(User $actor, int $partner)
    {
        return DB::transaction(function () use ($actor, $partner) {
            AdminTransactionAuthority::requireCurrent($actor);
            DB::table('retail_partners')->where('id', $partner)->lockForUpdate()->firstOrFail();
            $terms = $this->currentPartnerTerms($partner);

            return DB::table('partner_reward_reviews')->where('partner_id', $partner)->orderByDesc('id')->paginate(25)
                ->through(fn ($row) => $this->projection($row, $terms));
        }, 3);
    }

    public function history(User $actor, int $partner, int $review, int $claimsPage = 1): array
    {
        return DB::transaction(function () use ($actor, $partner, $review, $claimsPage) {
            AdminTransactionAuthority::requireCurrent($actor);
            DB::table('retail_partners')->where('id', $partner)->lockForUpdate()->firstOrFail();
            $row = $this->forPartner($partner, $review);

            $claims = $this->claimEvidenceQuery()
                ->where('claim.review_id', $review)->orderByDesc('claim.id')
                ->paginate(25, ['*'], 'claims_page', $claimsPage)->through(function ($claim) use ($review) {
                    $this->requireClaimEvidence($claim);

                    return [
                        'id' => (int) $claim->id, 'review_id' => $review,
                        'redemption_id' => (int) $claim->redemption_id, 'approval_event_id' => (int) $claim->approval_event_id,
                        'created_at' => $claim->created_at, 'status' => $claim->status,
                    ] + $this->sandboxEvidence();
                });

            return [
                'claims' => $claims,
                'review' => $this->projection($row, $this->currentPartnerTerms($partner)),
                'events' => DB::table('partner_reward_review_events')->where('review_id', $review)
                    ->orderByDesc('revision')->paginate(25, ['actor_id', 'decision', 'reason', 'revision', 'created_at']),
            ];
        }, 3);
    }

    public function claimEvidenceQuery(): Builder
    {
        return DB::table('partner_reward_claims as claim')
            ->leftJoin('loyalty_redemptions as redemption', 'redemption.id', '=', 'claim.redemption_id')
            ->leftJoin('partner_reward_reviews as review', 'review.id', '=', 'claim.review_id')
            ->leftJoin('partner_reward_review_events as approval', 'approval.id', '=', 'claim.approval_event_id')
            ->select([
                'claim.id', 'claim.review_id', 'claim.redemption_id', 'claim.approval_event_id', 'claim.created_at', 'claim.user_id', 'claim.request_key',
                'redemption.request_key as redemption_request_key', 'redemption.created_at as redemption_created_at',
                'approval.created_at as approval_created_at',
                'redemption.user_id as redemption_user_id', 'redemption.reward_id', 'redemption.points_cost',
                'redemption.status', 'review.reward_id as reviewed_reward_id',
                'approval.review_id as approval_review_id', 'approval.decision as approval_decision',
                'approval.revision as approval_revision', 'approval.actor_id as approval_actor_id',
                'review.proposed_by as review_proposed_by',
            ])->selectSub(self::priorRevocationQuery(), 'revoked_before_claim')
            ->selectSub(self::originalProposalQuery(), 'original_proposal_count');
    }

    public function requireClaimEvidence(?object $claim): void
    {
        // Historical approval remains valid evidence after revocation, but a
        // contradictory linkage must never disclose another member's receipt.
        abort_unless($claim && $claim->redemption_user_id !== null
            && (int) $claim->user_id === (int) $claim->redemption_user_id
            && is_string($claim->request_key) && is_string($claim->redemption_request_key)
            && hash_equals($claim->request_key, $claim->redemption_request_key)
            && is_string($claim->approval_created_at) && is_string($claim->redemption_created_at) && is_string($claim->created_at)
            && $claim->approval_created_at <= $claim->redemption_created_at && $claim->redemption_created_at <= $claim->created_at
            && $claim->reviewed_reward_id !== null
            && (int) $claim->reviewed_reward_id === (int) $claim->reward_id
            && $claim->points_cost !== null && (string) $claim->points_cost === '0'
            && (int) $claim->approval_review_id === (int) $claim->review_id
            && $claim->approval_decision === 'approve'
            && (int) $claim->revoked_before_claim === 0
            && (int) $claim->original_proposal_count === 1
            && self::independentApproval($claim->approval_revision, $claim->approval_actor_id, $claim->review_proposed_by)
            && in_array($claim->status, ['pending', 'fulfilled', 'rejected'], true),
            409, 'Partner claim evidence is inconsistent.');
    }

    /** Verify the actual registry approval, not merely its imported active label. */
    private function currentPartnerTerms(int $partner): array
    {
        $terms = $this->registry->read($partner);
        $version = $terms['version'];
        $event = DB::table('retail_partner_events')->where('partner_id', $partner)
            ->where('revision', $terms['revision'])->first();
        abort_unless($event && (int) $version->partner_id === $partner
            && (int) $event->version_id === (int) $version->id
            && is_string($event->created_at) && is_string($version->created_at)
            && $event->created_at >= $version->created_at, 409, 'Partner term lineage requires reconciliation.');
        if ($terms['status'] === 'active') {
            abort_unless(in_array($event->action, ['approve', 'reinstate'], true)
                && (int) $event->actor_id > 0 && (int) $version->created_by > 0
                && (int) $event->actor_id !== (int) $version->created_by,
                409, 'Independent partner approval is required.');
        }

        return $terms + ['approval_recorded_at' => $event->created_at];
    }

    private function forPartner(int $partner, int $review): object
    {
        return DB::table('partner_reward_reviews')->where('partner_id', $partner)->where('id', $review)->firstOrFail();
    }

    public function sandboxOffers(int $user, array $account, int $page)
    {
        abort_unless(app(NoncashActivation::class)->legacyPointsEnabled(), 503, 'Synthetic partner rewards are disabled.');
        $now = now()->utc();
        $today = DB::table('loyalty_redemptions')->where('user_id', $user)
            ->where('created_at', '>=', $now->copy()->startOfDay())->count();

        $query = DB::table('partner_reward_reviews as pr')
            ->join('partner_reward_review_events as decision', 'decision.review_id', '=', 'pr.id')
            ->join('retail_partner_events as terms', 'terms.partner_id', '=', 'pr.partner_id')
            ->join('retail_partner_versions as version', 'version.id', '=', 'pr.partner_version_id')
            ->join('loyalty_rewards as reward', 'reward.id', '=', 'pr.reward_id')
            ->join('regions', 'regions.country', '=', 'version.country')
            ->where('decision.decision', 'approve')
            ->where('decision.revision', 2)
            ->whereColumn('decision.actor_id', '<>', 'pr.proposed_by')
            ->whereExists(fn ($query) => $query->from('partner_reward_review_events as proposal')
                ->whereColumn('proposal.review_id', 'pr.id')
                ->where('proposal.revision', 1)->where('proposal.decision', 'propose')
                ->whereColumn('proposal.actor_id', 'pr.proposed_by')
                ->whereColumn('proposal.created_at', '>=', 'pr.created_at')
                ->whereColumn('proposal.created_at', '<=', 'decision.created_at'))
            ->whereIn('terms.action', ['approve', 'reinstate'])
            ->whereColumn('terms.revision', 'pr.partner_revision')
            ->whereColumn('terms.version_id', 'pr.partner_version_id')
            ->whereColumn('version.partner_id', 'pr.partner_id')
            ->where('terms.actor_id', '>', 0)->where('version.created_by', '>', 0)
            ->whereColumn('terms.actor_id', '<>', 'version.created_by')
            ->whereColumn('terms.created_at', '>=', 'version.created_at')
            ->whereColumn('pr.created_at', '>=', 'terms.created_at')
            ->whereColumn('reward.currency', 'regions.currency')
            ->where('version.effective_from', '<=', $now)->where('version.expires_at', '>', $now)
            ->where('reward.starts_at', '<=', $now)->where('reward.ends_at', '>', $now)
            ->whereColumn('reward.starts_at', '>=', 'version.effective_from')
            ->whereColumn('reward.ends_at', '<=', 'version.expires_at')
            ->whereNotExists(fn ($query) => $query->from('partner_reward_review_events as later')
                ->whereColumn('later.review_id', 'decision.review_id')->whereColumn('later.revision', '>', 'decision.revision'))
            ->whereNotExists(fn ($query) => $query->from('retail_partner_events as later')
                ->whereColumn('later.partner_id', 'terms.partner_id')->whereColumn('later.revision', '>', 'terms.revision'));

        // Discovery is a current member-specific projection, not a reservation.
        // Apply the same inventory, policy and projected-debt gates as the
        // existing canonical claim before pagination. Claim rechecks under locks.
        foreach ([false, true] as $personal) {
            $query->where(function ($count) use ($personal, $user) {
                $count->from('loyalty_redemptions')->selectRaw('count(*)')
                    ->whereColumn('reward_id', 'reward.id')->whereIn('status', ['pending', 'fulfilled']);
                if ($personal) {
                    $count->where('user_id', $user);
                }
            }, '<', DB::raw($personal ? 'reward.per_user_limit' : 'reward.stock'));
        }
        $query->where(function ($policy) use ($now) {
            $policy->from('loyalty_policies')->select('daily_redemption_limit')
                ->whereColumn('currency', 'reward.currency')->where('effective_from', '<=', $now)
                ->orderByDesc('effective_from')->orderByDesc('id')->limit(1);
        }, '>', $today);
        $query->where(function ($policy) use ($now) {
            $policy->from('loyalty_policies')->select('enabled')
                ->whereColumn('currency', 'reward.currency')->where('effective_from', '<=', $now)
                ->orderByDesc('effective_from')->orderByDesc('id')->limit(1);
        }, '=', true);
        if ($account['redemption_hold'] || $account['balance_points'] < $account['pending_reconciliation_points']) {
            $query->whereRaw('1 = 0');
        }

        return $query
            ->orderByDesc('pr.id')->paginate(25, [
                'pr.id as review_id', 'version.display_name as partner_name', 'version.display_name_ar as partner_name_ar',
                'reward.name', 'reward.name_ar', 'reward.description', 'reward.description_ar', 'reward.currency',
                'reward.starts_at', 'reward.ends_at',
            ], 'page', $page)->through(fn ($row) => (array) $row + $this->sandboxEvidence());
    }

    public function lockEligibleSandboxReview(int $review, ?int $approvalEvent = null): array
    {
        abort_unless(app(NoncashActivation::class)->legacyPointsEnabled(), 503, 'Synthetic partner rewards are disabled.');
        $row = DB::table('partner_reward_reviews')->where('id', $review)->firstOrFail();
        // Registry decisions and reward review decisions hold the same partner row.
        DB::table('retail_partners')->where('id', $row->partner_id)->lockForUpdate()->firstOrFail();
        $terms = $this->currentPartnerTerms($row->partner_id);
        $event = $this->latest($review);
        abort_unless($this->termsCurrent($row, $terms) && $event->decision === 'approve'
            && self::independentApproval($event->revision, $event->actor_id, $row->proposed_by)
            && ($approvalEvent === null || (int) $event->id === $approvalEvent), 409, 'Current partner reward approval is required.');
        $this->validateRewardTerms(DB::table('loyalty_rewards')->find($row->reward_id), $terms);

        return [$row, $event];
    }

    /**
     * Historical claims remain readable after revocation, but a receipt
     * created strictly after the revocation cannot acquire earlier authority.
     * Equal database seconds remain ambiguous for legacy timestamps.
     */
    public static function priorRevocationQuery()
    {
        return DB::table('partner_reward_review_events as revoked')->selectRaw('count(*)')
            ->whereColumn('revoked.review_id', 'claim.review_id')
            ->where('revoked.decision', 'revoke')
            ->whereColumn('revoked.created_at', '<', 'claim.created_at');
    }

    /** Shared historical approval lineage for bounded customer and Admin pages. */
    public static function originalProposalQuery()
    {
        return DB::table('partner_reward_review_events as proposal')->selectRaw('count(*)')
            ->whereColumn('proposal.review_id', 'claim.review_id')
            ->where('proposal.revision', 1)->where('proposal.decision', 'propose')
            ->whereColumn('proposal.actor_id', 'review.proposed_by')
            ->whereColumn('proposal.created_at', '>=', 'review.created_at')
            ->whereColumn('proposal.created_at', '<=', 'approval.created_at');
    }

    public static function hasOriginalProposal(object $review, object $approval): bool
    {
        return DB::table('partner_reward_review_events')->where('review_id', $review->id)
            ->where('revision', 1)->where('decision', 'propose')
            ->where('actor_id', $review->proposed_by)
            ->where('created_at', '>=', $review->created_at)
            ->where('created_at', '<=', $approval->created_at)->count() === 1;
    }

    public static function revokedBeforeClaim(int $review, string $createdAt): bool
    {
        return DB::table('partner_reward_review_events')->where('review_id', $review)
            ->where('decision', 'revoke')->where('created_at', '<', $createdAt)->exists();
    }

    /** The immutable governance state machine permits exactly one independent approval at revision two. */
    public static function independentApproval(mixed $revision, mixed $reviewer, mixed $proposer): bool
    {
        $positiveId = static fn (mixed $id): bool => (is_int($id) || is_string($id))
            && preg_match('/\\A[1-9][0-9]{0,17}\\z/', (string) $id) === 1;

        return ($revision === 2 || $revision === '2')
            && $positiveId($reviewer) && $positiveId($proposer)
            && (string) $reviewer !== (string) $proposer;
    }

    public function sandboxEvidence(): array
    {
        return ['source' => 'RETAIL_PARTNER_REWARD', 'evidence' => 'SANDBOX_MANUAL_NONCASH',
            'external_fulfillment_verified' => false, 'cash_value' => false, 'points_cost' => 0];
    }

    private function latest(int $review): object
    {
        $row = DB::table('partner_reward_reviews')->where('id', $review)->firstOrFail();
        $events = DB::table('partner_reward_review_events')->where('review_id', $review)
            ->orderBy('revision')->limit(4)->get();
        abort_unless($events->count() >= 1 && $events->count() <= 3,
            409, 'Reward review history requires reconciliation.');
        $proposal = $events[0];
        abort_unless(($proposal->revision === 1 || $proposal->revision === '1')
            && $proposal->decision === 'propose'
            && (string) $proposal->actor_id === (string) $row->proposed_by
            && is_string($row->created_at) && is_string($proposal->created_at)
            && $proposal->created_at >= $row->created_at,
            409, 'Reward proposal evidence is inconsistent.');
        if ($events->count() >= 2) {
            $decision = $events[1];
            abort_unless(in_array($decision->decision, ['approve', 'reject'], true)
                && self::independentApproval($decision->revision, $decision->actor_id, $row->proposed_by)
                && is_string($decision->created_at) && $decision->created_at >= $proposal->created_at,
                409, 'Reward decision evidence is inconsistent.');
        }
        if ($events->count() === 3) {
            $revocation = $events[2];
            abort_unless($decision->decision === 'approve'
                && ($revocation->revision === 3 || $revocation->revision === '3')
                && $revocation->decision === 'revoke'
                && is_string($revocation->created_at) && $revocation->created_at >= $decision->created_at,
                409, 'Reward revocation evidence is inconsistent.');
        }

        return $events->last();
    }

    private function validateRewardTerms(object $reward, array $terms): void
    {
        $currency = DB::table('regions')->where('country', $terms['version']->country)->value('currency');
        abort_unless($currency === $reward->currency &&
            CarbonImmutable::parse($reward->starts_at)->gte(CarbonImmutable::parse($terms['version']->effective_from)) &&
            CarbonImmutable::parse($reward->ends_at)->lte(CarbonImmutable::parse($terms['version']->expires_at)) &&
            CarbonImmutable::parse($reward->ends_at)->isFuture(), 409, 'Reward currency and dates must fit the current partner terms.');
    }

    private function termsCurrent(object $row, array $terms): bool
    {
        return $terms['currently_effective'] && (int) $row->partner_revision === $terms['revision']
            && (int) $row->partner_version_id === (int) $terms['version']->id
            && is_string($row->created_at) && $row->created_at >= $terms['approval_recorded_at'];
    }

    private function projection(object $row, array $terms): array
    {
        $event = $this->latest($row->id);

        return (array) $row + [
            'decision' => $event->decision, 'revision' => (int) $event->revision,
            'decision_actor_id' => (int) $event->actor_id, 'reason' => $event->reason,
            'terms_current' => $this->termsCurrent($row, $terms),
            'fulfillment_enabled' => false,
        ];
    }
}
