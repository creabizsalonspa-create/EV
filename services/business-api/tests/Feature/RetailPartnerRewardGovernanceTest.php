<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\Loyalty\LoyaltyService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RetailPartnerRewardGovernanceTest extends TestCase
{
    use RefreshDatabase;

    private const REGISTRY = '/api/admin/retail-partners';

    private function evidence(array $extra = []): array
    {
        return ['reason' => 'Reviewed synthetic contractual restriction', 'idempotency_key' => (string) Str::uuid()] + $extra;
    }

    private function setupReview(array $rewardOverrides = []): array
    {
        config(['loyalty.enabled' => true]);
        $maker = User::factory()->create(['role' => 'admin']);
        $reviewer = User::factory()->create(['role' => 'admin']);
        $this->actingAs($maker);
        $partner = $this->postJson(self::REGISTRY, $this->evidence([
            'reference' => 'TEST-'.strtoupper(Str::random(8)), 'legal_name' => 'Synthetic Partner',
            'display_name' => 'Synthetic Partner', 'display_name_ar' => 'شريك تجريبي',
            'country' => 'AE', 'category' => 'retail', 'terms' => 'Internal review of a synthetic noncash reward.',
            'effective_from' => now()->subDay()->format('Y-m-d\TH:i:sP'),
            'expires_at' => now()->addDays(7)->format('Y-m-d\TH:i:sP'),
        ]))->assertCreated()->json('partner.id');
        $reward = $this->postJson('/api/commercial/loyalty/rewards', $rewardOverrides + [
            'name' => 'Synthetic reward', 'name_ar' => 'مكافأة تجريبية',
            'description' => 'Internal review only.', 'description_ar' => 'مراجعة داخلية فقط.',
            'currency' => 'AED', 'points_cost' => 1, 'stock' => 2, 'per_user_limit' => 1,
            'starts_at' => now()->toISOString(), 'ends_at' => now()->addDays(2)->toISOString(),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('reward.id');

        return [$maker, $reviewer, $partner, $reward];
    }

    private function approvePartner(User $reviewer, int $partner): void
    {
        $this->actingAs($reviewer)->postJson(self::REGISTRY."/{$partner}/approve", $this->evidence(['expected_revision' => 1]))->assertOk();
    }

    private function sandboxOffer(array $overrides = []): array
    {
        [$maker, $reviewer, $partner, $reward] = $this->setupReview($overrides + ['starts_at' => now()->subMinute()->toISOString()]);
        $this->approvePartner($reviewer, $partner);
        $path = self::REGISTRY."/{$partner}/reward-reviews";
        $review = $this->actingAs($maker)->postJson($path, $this->evidence(['reward_id' => $reward, 'expected_partner_revision' => 2]))
            ->assertCreated()->json('review.id');
        $this->actingAs($reviewer)->postJson("$path/$review/approve", $this->evidence(['expected_revision' => 1]))->assertOk();
        app(LoyaltyService::class)->publish('loyalty_policies', $maker, [
            'currency' => 'AED', 'minor_units' => 2, 'enabled' => true, 'points_numerator' => 1,
            'minor_denominator' => 10, 'gold_threshold' => 100, 'platinum_threshold' => 500,
            'gold_multiplier_bps' => 12500, 'platinum_multiplier_bps' => 15000, 'invoice_cap' => 1000,
            'daily_cap' => 10000, 'expiry_days' => 30, 'daily_redemption_limit' => 5,
            'effective_from' => now()->subDay()->toDateTimeString(),
        ], 'partner-sandbox-policy');

        return [$reviewer, $review, $path];
    }

    public function test_synthetic_offer_creates_one_private_zero_point_claim_and_uses_canonical_fulfillment(): void
    {
        [$reviewer, $review] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $this->getJson("$base/offers")->assertForbidden();
        $this->actingAs($customer)->getJson("$base/offers")->assertOk()->assertJsonPath('data.0.review_id', $review)
            ->assertJsonPath('data.0.evidence', 'SANDBOX_MANUAL_NONCASH')->assertJsonMissingPath('data.0.proposed_by');
        $payload = ['idempotency_key' => 'customer-operation'];
        $claim = $this->postJson("$base/offers/$review/claim", $payload)->assertCreated()
            ->assertJsonPath('claim.status', 'pending')->assertJsonPath('claim.points_cost', 0)
            ->assertJsonPath('claim.external_fulfillment_verified', false)->assertJsonMissingPath('claim.request_key')->json('claim');
        $this->postJson("$base/offers/$review/claim", $payload)->assertCreated()->assertJsonPath('claim.id', $claim['id']);
        $this->postJson("$base/offers/999/claim", $payload)->assertConflict();
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'new-request'])->assertConflict();
        $this->actingAs(User::factory()->create())->getJson("$base/claims")->assertOk()->assertJsonCount(0, 'data');
        $redemption = '/api/commercial/loyalty/redemptions/'.$claim['redemption_id'];
        $this->postJson("$redemption/fulfill", ['reason' => 'Manual synthetic fulfillment'])->assertForbidden();
        $this->actingAs($reviewer)->postJson("$redemption/fulfill", ['reason' => 'Manual synthetic fulfillment'])
            ->assertOk()->assertJsonPath('redemption.status', 'fulfilled');
        $this->actingAs($customer)->getJson("$base/claims")->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.status', 'fulfilled')->assertJsonPath('data.0.external_fulfillment_verified', false);
        $this->assertDatabaseCount('partner_reward_claims', 1);
        $this->assertDatabaseCount('loyalty_redemptions', 1);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
        $this->expectException(QueryException::class);
        DB::table('partner_reward_claims')->where('id', $claim['id'])->delete();
    }

    public function test_customer_history_and_replay_reject_contradictory_redemption_owner(): void
    {
        [$reviewer, $review] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $other = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $source = DB::table('partner_reward_reviews')->find($review);
        $approval = DB::table('partner_reward_review_events')->where('review_id', $review)
            ->where('decision', 'approve')->first();
        $key = 'contradictory-owner';
        $request = hash('sha256', 'partner-reward-claim:'.$customer->id.':'.$key);
        $redemption = DB::table('loyalty_redemptions')->insertGetId([
            'user_id' => $other->id, 'reward_id' => $source->reward_id, 'points_cost' => 0,
            'status' => 'pending', 'request_key' => $request, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('partner_reward_claims')->insert([
            'review_id' => $review, 'approval_event_id' => $approval->id, 'user_id' => $customer->id,
            'redemption_id' => $redemption, 'request_key' => $request, 'created_at' => now(),
        ]);
        $this->actingAs($customer)->getJson("$base/claims")->assertConflict();
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => $key])->assertConflict();
        $this->postJson("$base/claim-receipt", ['idempotency_key' => $key])->assertConflict();
        $this->postJson("$base/claim-intents/cancel", ['review_id' => $review, 'idempotency_key' => $key])->assertConflict();
        $this->actingAs($other)->getJson("$base/claims")->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($reviewer);
        foreach (['fulfill', 'reject'] as $action) {
            $this->postJson("/api/commercial/loyalty/redemptions/$redemption/$action",
                ['reason' => 'Contradictory imported claim must remain unchanged'])->assertConflict();
        }
        $this->assertDatabaseHas('loyalty_redemptions', ['id' => $redemption, 'status' => 'pending']);
        $this->assertDatabaseCount('loyalty_redemption_events', 0);
        $this->assertDatabaseCount('partner_reward_claims', 1);
        $this->assertDatabaseCount('loyalty_redemptions', 1);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_imported_claim_after_revocation_cannot_borrow_historical_approval(): void
    {
        [$reviewer, $review, $path] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $source = DB::table('partner_reward_reviews')->find($review);
        $approval = DB::table('partner_reward_review_events')->where('review_id', $review)
            ->where('decision', 'approve')->first();
        $this->actingAs($reviewer)->postJson("$path/$review/revoke", $this->evidence(['expected_revision' => 2]))->assertOk();
        $this->travel(2)->seconds();
        $key = 'imported-after-revocation';
        $request = hash('sha256', 'partner-reward-claim:'.$customer->id.':'.$key);
        $redemption = DB::table('loyalty_redemptions')->insertGetId([
            'user_id' => $customer->id, 'reward_id' => $source->reward_id, 'points_cost' => 0,
            'status' => 'pending', 'request_key' => $request, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('partner_reward_claims')->insert([
            'review_id' => $review, 'approval_event_id' => $approval->id, 'user_id' => $customer->id,
            'redemption_id' => $redemption, 'request_key' => $request, 'created_at' => now(),
        ]);
        $base = '/api/commercial/partner-rewards';
        $this->actingAs($customer)->getJson("$base/claims")->assertConflict();
        $this->postJson("$base/claim-receipt", ['idempotency_key' => $key])->assertConflict();
        $this->actingAs($reviewer)->getJson("$path/$review")->assertConflict();
        foreach (['fulfill', 'reject'] as $action) {
            $this->postJson("/api/commercial/loyalty/redemptions/$redemption/$action",
                ['reason' => 'Invalid historical authority'])->assertConflict();
        }
        $this->assertDatabaseHas('loyalty_redemptions', ['id' => $redemption, 'status' => 'pending']);
        $this->assertDatabaseCount('loyalty_redemption_events', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_imported_later_approval_cannot_authorize_new_claim_or_historical_receipt(): void
    {
        [$reviewer, $review, $path] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $source = DB::table('partner_reward_reviews')->find($review);
        $this->actingAs($reviewer)->postJson("$path/$review/revoke", $this->evidence(['expected_revision' => 2]))->assertOk();
        $approval = DB::table('partner_reward_review_events')->insertGetId([
            'review_id' => $review, 'actor_id' => $reviewer->id, 'decision' => 'approve',
            'revision' => 4, 'reason' => 'Contradictory imported approval',
            'request_key' => hash('sha256', 'imported-later-approval'),
            'fingerprint' => hash('sha256', 'imported-later-approval'), 'created_at' => now(),
        ]);
        $base = '/api/commercial/partner-rewards';
        $this->actingAs($customer)->getJson("$base/offers")->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'new-after-revoke'])->assertConflict();
        $request = hash('sha256', 'partner-reward-claim:'.$customer->id.':imported-claim');
        $redemption = DB::table('loyalty_redemptions')->insertGetId([
            'user_id' => $customer->id, 'reward_id' => $source->reward_id, 'points_cost' => 0,
            'status' => 'pending', 'request_key' => $request, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('partner_reward_claims')->insert([
            'review_id' => $review, 'approval_event_id' => $approval, 'user_id' => $customer->id,
            'redemption_id' => $redemption, 'request_key' => $request, 'created_at' => now(),
        ]);
        $this->getJson("$base/claims")->assertConflict();
        $this->postJson("$base/claim-receipt", ['idempotency_key' => 'imported-claim'])->assertConflict();
        $this->actingAs($reviewer)->getJson("$path/$review")->assertConflict();
        foreach (['fulfill', 'reject'] as $action) {
            $this->postJson("/api/commercial/loyalty/redemptions/$redemption/$action",
                ['reason' => 'Imported invalid approval must not release or fulfill'])->assertConflict();
        }
        $this->assertDatabaseHas('loyalty_redemptions', ['id' => $redemption, 'status' => 'pending']);
        $this->assertDatabaseCount('loyalty_redemption_events', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_partner_claim_history_and_fulfillment_require_same_operation_and_approval_chronology(): void
    {
        [$reviewer, $review, $reviewPath] = $this->sandboxOffer();
        $base = '/api/commercial/partner-rewards';
        $source = DB::table('partner_reward_reviews')->find($review);
        $approval = DB::table('partner_reward_review_events')->where('review_id', $review)
            ->where('decision', 'approve')->first();
        foreach (['different-operation', 'before-approval'] as $case) {
            $customer = User::factory()->create();
            $key = hash('sha256', 'partner-reward-claim:'.$customer->id.':'.$case);
            $created = $case === 'before-approval' ? now()->subMinute() : now();
            $redemption = DB::table('loyalty_redemptions')->insertGetId([
                'user_id' => $customer->id, 'reward_id' => $source->reward_id, 'points_cost' => 0,
                'status' => 'pending', 'request_key' => $case === 'different-operation' ? hash('sha256', 'unrelated') : $key,
                'created_at' => $created, 'updated_at' => $created,
            ]);
            DB::table('partner_reward_claims')->insert([
                'review_id' => $review, 'approval_event_id' => $approval->id, 'user_id' => $customer->id,
                'redemption_id' => $redemption, 'request_key' => $key, 'created_at' => now(),
            ]);
            $this->actingAs($customer)->getJson("$base/claims")->assertConflict();
            $this->postJson("$base/claim-receipt", ['idempotency_key' => $case])->assertConflict();
            $this->actingAs($reviewer)->getJson("$reviewPath/$review")->assertConflict();
            $this->postJson("/api/commercial/loyalty/redemptions/$redemption/fulfill",
                ['reason' => 'Invalid claim evidence must remain unchanged'])->assertConflict();
            $this->assertDatabaseHas('loyalty_redemptions', ['id' => $redemption, 'status' => 'pending']);
        }
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('loyalty_redemption_events', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_member_eligibility_is_rechecked_at_fulfillment_but_not_valid_release(): void
    {
        [$reviewer, $review] = $this->sandboxOffer();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $one = $this->actingAs($first)->postJson("$base/offers/$review/claim",
            ['idempotency_key' => 'first-current-member'])->assertCreated()->json('claim');
        $two = $this->actingAs($second)->postJson("$base/offers/$review/claim",
            ['idempotency_key' => 'second-current-member'])->assertCreated()->json('claim');
        DB::table('users')->where('id', $first->id)->update(['account_status' => 'suspended']);
        DB::table('users')->where('id', $second->id)->update(['email_verified_at' => null]);
        $this->actingAs($reviewer);
        $events = DB::table('loyalty_redemption_events')->count();
        foreach ([$one, $two] as $claim) {
            $this->postJson('/api/commercial/loyalty/redemptions/'.$claim['redemption_id'].'/fulfill',
                ['reason' => 'Manual synthetic fulfillment'])->assertConflict();
            $this->assertDatabaseHas('loyalty_redemptions', ['id' => $claim['redemption_id'], 'status' => 'pending']);
        }
        $this->assertDatabaseCount('loyalty_redemption_events', $events);
        DB::table('users')->where('id', $first->id)->update(['account_status' => 'active']);
        $this->postJson('/api/commercial/loyalty/redemptions/'.$one['redemption_id'].'/fulfill',
            ['reason' => 'Member eligibility restored'])->assertOk()->assertJsonPath('redemption.status', 'fulfilled');
        $this->postJson('/api/commercial/loyalty/redemptions/'.$two['redemption_id'].'/reject',
            ['reason' => 'Release unavailable member entitlement'])->assertOk()->assertJsonPath('redemption.status', 'rejected');
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_customer_claim_history_is_bounded_and_private(): void
    {
        [, $review] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $claim = $this->actingAs($customer)->postJson("$base/offers/$review/claim",
            ['idempotency_key' => 'bounded-history'])->assertCreated()->json('claim');
        $this->getJson("$base/claims?page=1")->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('per_page', 25)->assertJsonPath('data.0.id', $claim['id']);
        $this->getJson("$base/claims?page=2")->assertOk()->assertJsonPath('current_page', 2)
            ->assertJsonPath('total', 1)->assertJsonCount(0, 'data');
        foreach (['0', '-1', '100001', '1.5', 'invalid'] as $invalid) {
            $this->getJson("$base/claims?page=$invalid")->assertUnprocessable();
        }
        $this->getJson("$base/claims?page[]=1")->assertUnprocessable();
        $this->actingAs(User::factory()->create())->getJson("$base/claims")->assertOk()
            ->assertJsonPath('total', 0)->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('partner_reward_claims', 1);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_admin_claim_history_is_scoped_to_exact_review_and_preserves_historical_approval(): void
    {
        [$reviewer, $review, $path] = $this->sandboxOffer();
        [$maker, $otherReviewer, $otherPartner, $otherReward] = $this->setupReview(['starts_at' => now()->subMinute()->toISOString()]);
        $this->approvePartner($otherReviewer, $otherPartner);
        $otherPath = self::REGISTRY."/{$otherPartner}/reward-reviews";
        $otherReview = $this->actingAs($maker)->postJson($otherPath, $this->evidence(['reward_id' => $otherReward, 'expected_partner_revision' => 2]))->assertCreated()->json('review.id');
        $customer = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $claim = $this->actingAs($customer)->postJson("$base/offers/$review/claim", ['idempotency_key' => 'admin-history'])
            ->assertCreated()->json('claim');
        $this->getJson("$path/$review")->assertForbidden();
        $this->actingAs($reviewer)->getJson("$path/$review?claims_page=1")->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('claims.total', 1)
            ->assertJsonPath('claims.data.0.id', $claim['id'])
            ->assertJsonPath('claims.data.0.review_id', $review)
            ->assertJsonPath('claims.data.0.redemption_id', $claim['redemption_id'])
            ->assertJsonPath('claims.data.0.status', 'pending')
            ->assertJsonPath('claims.data.0.points_cost', 0)
            ->assertJsonPath('claims.data.0.external_fulfillment_verified', false)
            ->assertJsonMissingPath('claims.data.0.user_id')
            ->assertJsonMissingPath('claims.data.0.request_key');
        $approval = DB::table('partner_reward_claims')->where('id', $claim['id'])->value('approval_event_id');
        $this->getJson("$otherPath/$otherReview")->assertOk()->assertJsonPath('claims.total', 0);
        $this->getJson("$otherPath/$review")->assertNotFound();
        $this->getJson("$path/$review?claims_page=2")->assertOk()->assertJsonCount(0, 'claims.data')
            ->assertJsonPath('claims.current_page', 2)->assertJsonPath('events.current_page', 1);
        $this->getJson("$path/$review?claims_page=0")->assertUnprocessable();
        $this->postJson("$path/$review/revoke", $this->evidence(['expected_revision' => 2]))->assertOk();
        $this->postJson('/api/commercial/loyalty/redemptions/'.$claim['redemption_id'].'/reject', ['reason' => 'Release revoked offer'])->assertOk();
        config(['loyalty.enabled' => false]);
        $this->getJson("$path/$review")->assertOk()
            ->assertJsonPath('review.decision', 'revoke')
            ->assertJsonPath('claims.data.0.approval_event_id', (int) $approval)
            ->assertJsonPath('claims.data.0.status', 'rejected')
            ->assertJsonPath('claims.data.0.cash_value', false);
        $this->assertDatabaseCount('finance_journals', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
    }

    public function test_admin_history_rejects_a_claim_linked_to_different_intent_evidence(): void
    {
        [$reviewer, $review, $path] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $offer = DB::table('partner_reward_reviews')->find($review);
        $approval = DB::table('partner_reward_review_events')->where('review_id', $review)
            ->where('decision', 'approve')->first();
        $redemption = DB::table('loyalty_redemptions')->insertGetId([
            'user_id' => $customer->id, 'reward_id' => $offer->reward_id, 'points_cost' => 0,
            'status' => 'pending', 'request_key' => hash('sha256', 'different-intent'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('partner_reward_claims')->insert([
            'user_id' => $customer->id, 'review_id' => $review, 'approval_event_id' => $approval->id,
            'redemption_id' => $redemption, 'request_key' => hash('sha256', 'original-intent'),
            'created_at' => now(),
        ]);

        $base = '/api/commercial/partner-rewards';
        $this->actingAs($customer)->getJson("$base/claims")->assertConflict()->assertJsonMissingPath('data');
        $this->actingAs($reviewer)->getJson("$path/$review")->assertConflict()
            ->assertJsonMissingPath('claims');
        foreach (['fulfill', 'reject'] as $action) {
            $this->postJson("/api/commercial/loyalty/redemptions/$redemption/$action",
                ['reason' => 'Mismatched immutable intent must not transition'])->assertConflict();
        }
        $this->assertDatabaseHas('loyalty_redemptions', ['id' => $redemption, 'status' => 'pending']);
        $this->assertDatabaseCount('loyalty_redemption_events', 0);
        $this->assertDatabaseCount('partner_reward_claims', 1);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_cancelled_partner_claim_fences_delayed_dispatch_and_is_idempotent_without_reserving_inventory(): void
    {
        [, $review] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $foreign = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $payload = ['review_id' => $review, 'idempotency_key' => 'uncertain-cancel'];
        $key = hash('sha256', 'partner-reward-claim:'.$customer->id.':uncertain-cancel');
        $binding = hash('sha256', 'partner-reward-cancel-v1:'.$review.':'.$key);
        $this->actingAs($customer)->postJson("$base/claim-intents/cancel", $payload)
            ->assertOk()->assertJsonPath('state', 'cancelled')
            ->assertJsonPath('review_id', $review)->assertJsonPath('claim', null)
            ->assertJsonPath('request_binding', $binding)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonMissingPath('request_key');
        $this->postJson("$base/claim-intents/cancel", $payload)
            ->assertOk()->assertJsonPath('request_binding', $binding);
        $this->postJson("$base/claim-intents/cancel", array_replace($payload, ['review_id' => $review + 1]))
            ->assertConflict();
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'uncertain-cancel'])
            ->assertConflict();
        $this->assertDatabaseCount('partner_reward_cancelled_intents', 1);
        $this->assertDatabaseCount('partner_reward_claims', 0);
        $this->assertDatabaseCount('loyalty_redemptions', 0);

        // The same client key is independent for another authenticated member.
        $this->actingAs($foreign)->postJson("$base/offers/$review/claim", ['idempotency_key' => 'uncertain-cancel'])
            ->assertCreated()->assertJsonPath('claim.status', 'pending');
        $this->assertDatabaseCount('partner_reward_claims', 1);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);

        $this->expectException(QueryException::class);
        DB::table('partner_reward_cancelled_intents')->where('request_key', $key)->delete();
    }

    public function test_cancellation_returns_already_accepted_claim_even_after_activation_disabled(): void
    {
        [$reviewer, $review] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $payload = ['review_id' => $review, 'idempotency_key' => 'accepted-first'];
        $claim = $this->actingAs($customer)->postJson("$base/offers/$review/claim", ['idempotency_key' => $payload['idempotency_key']])
            ->assertCreated()->json('claim');

        config(['loyalty.enabled' => false]);
        $this->postJson("$base/claim-intents/cancel", $payload)->assertOk()
            ->assertJsonPath('state', 'accepted')->assertJsonPath('claim.id', $claim['id'])
            ->assertJsonPath('claim.status', 'pending')->assertJsonMissingPath('claim.request_key')
            ->assertJsonPath('claim.external_fulfillment_verified', false);
        $this->postJson("$base/claim-intents/cancel", array_replace($payload, ['review_id' => $review + 1]))
            ->assertConflict();
        $this->actingAs($reviewer)->postJson("$base/claim-intents/cancel", $payload)->assertForbidden();
        $this->assertDatabaseCount('partner_reward_cancelled_intents', 0);
        $this->assertDatabaseCount('partner_reward_claims', 1);
        $this->assertDatabaseCount('loyalty_redemptions', 1);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_offer_discovery_filters_member_and_shared_inventory_before_pagination(): void
    {
        [$reviewer, $review] = $this->sandboxOffer(['stock' => 2, 'per_user_limit' => 1]);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $third = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $this->actingAs($first)->getJson("$base/offers?page=0")->assertUnprocessable();
        $this->getJson("$base/offers?page=100001")->assertUnprocessable();
        $this->getJson("$base/offers?page=1")->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.review_id', $review);
        $this->getJson("$base/offers?page=2")->assertOk()->assertJsonPath('current_page', 2)
            ->assertJsonPath('total', 1)->assertJsonCount(0, 'data');
        $claim = $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'first-claim'])
            ->assertCreated()->json('claim');
        $this->getJson("$base/offers")->assertOk()->assertJsonPath('total', 0)->assertJsonCount(0, 'data');
        $this->actingAs($second)->getJson("$base/offers")->assertOk()->assertJsonPath('total', 1);
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'second-claim'])->assertCreated();
        $this->actingAs($third)->getJson("$base/offers")->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($reviewer)->postJson('/api/commercial/loyalty/redemptions/'.$claim['redemption_id'].'/reject',
            ['reason' => 'Release synthetic reward inventory'])->assertOk();
        $this->actingAs($third)->getJson("$base/offers")->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($first)->getJson("$base/offers")->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($second)->getJson("$base/offers")->assertOk()->assertJsonPath('total', 0);
        $this->assertDatabaseCount('partner_reward_claims', 2);
        $this->assertDatabaseCount('loyalty_redemptions', 2);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_revoked_review_blocks_new_claims_and_fulfillment_but_preserves_receipt_and_release(): void
    {
        [$reviewer, $review, $path] = $this->sandboxOffer();
        $customer = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $payload = ['idempotency_key' => 'pre-revocation'];
        $claim = $this->actingAs($customer)->postJson("$base/offers/$review/claim", $payload)->assertCreated()->json('claim');
        $this->actingAs($reviewer)->postJson("$path/$review/revoke", $this->evidence(['expected_revision' => 2]))->assertOk();
        $redemption = '/api/commercial/loyalty/redemptions/'.$claim['redemption_id'];
        $this->postJson("$redemption/fulfill", ['reason' => 'Stale review must not fulfill'])->assertConflict();
        $this->postJson("$redemption/reject", ['reason' => 'Reviewed offer revoked'])->assertOk()->assertJsonPath('redemption.status', 'rejected');
        $this->actingAs($customer)->getJson("$base/offers")->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("$base/offers/$review/claim", $payload)->assertCreated()->assertJsonPath('claim.status', 'rejected');
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'post-revocation'])->assertConflict();
        config(['loyalty.enabled' => false]);
        $this->getJson("$base/offers")->assertStatus(503);
        $this->getJson("$base/claims")->assertOk()->assertJsonPath('data.0.status', 'rejected');
        $this->postJson("$base/claim-receipt", $payload)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('claim.status', 'rejected');
        $this->actingAs(User::factory()->create())->postJson("$base/claim-receipt", $payload)
            ->assertOk()->assertJsonPath('claim', null);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_native_bearer_claim_requires_current_verified_customer_and_stays_synthetic(): void
    {
        [, $review] = $this->sandboxOffer();
        $base = '/api/v1/commercial/partner-rewards';
        $unverified = User::factory()->unverified()->create();
        $customer = User::factory()->create();
        $this->app['auth']->forgetGuards();
        $this->withToken($unverified->createToken('mobile')->plainTextToken)
            ->getJson("$base/offers")->assertForbidden();
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'unverified'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($customer->createToken('mobile')->plainTextToken)
            ->postJson("$base/offers/$review/claim", ['idempotency_key' => 'native'])->assertCreated();

        config(['loyalty.noncash.mode' => 'reviewed_manual', 'loyalty.noncash.fulfillment_reviewed' => true,
            'loyalty.noncash.approval_reference' => 'QA-DO-NOT-ACTIVATE', 'loyalty.noncash.terms_sha256' => str_repeat('a', 64)]);
        $this->app->instance('env', 'production');
        try {
            $this->getJson("$base/offers")->assertStatus(503);
            $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'production'])->assertStatus(503);
            $this->getJson("$base/claims")->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.evidence', 'SANDBOX_MANUAL_NONCASH');
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_review_requires_exact_partner_terms_and_independent_admin_without_fulfilling_rewards(): void
    {
        [$maker, $reviewer, $partner, $reward] = $this->setupReview();
        $path = self::REGISTRY."/{$partner}/reward-reviews";
        $proposal = $this->evidence(['reward_id' => $reward, 'expected_partner_revision' => 2]);
        $this->postJson($path, $proposal)->assertConflict();
        $this->approvePartner($reviewer, $partner);
        $this->actingAs($maker);
        $review = $this->postJson($path, $proposal)->assertCreated()->assertJsonPath('review.decision', 'propose')
            ->assertJsonPath('review.partner_revision', 2)->assertJsonPath('review.fulfillment_enabled', false)->json('review.id');
        $this->postJson($path, $proposal)->assertCreated()->assertJsonPath('review.id', $review);
        $this->postJson($path, $this->evidence(['reward_id' => $reward, 'expected_partner_revision' => 2]))->assertConflict();
        $decision = $this->evidence(['expected_revision' => 1]);
        $this->postJson("$path/$review/approve", $decision)->assertConflict();
        $this->actingAs($reviewer)->postJson("$path/$review/approve", $decision)->assertOk()
            ->assertJsonPath('review.terms_current', true)->assertJsonPath('review.fulfillment_enabled', false);
        $this->postJson("$path/$review/reject", $decision)->assertConflict();
        $this->postJson("$path/$review/approve", $decision)->assertOk()->assertJsonPath('review.revision', 2);
        $this->postJson("$path/$review/revoke", $this->evidence(['expected_revision' => 2]))->assertOk();
        $this->getJson("$path/$review")->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('review.decision', 'revoke')->assertJsonCount(3, 'events.data')->assertJsonMissingPath('events.data.0.request_key');
        $this->assertDatabaseCount('loyalty_redemptions', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
        $this->assertSame(3, DB::table('audit_events')->where('action', 'like', 'loyalty.partner_reward.%')->count());
    }

    public function test_suspension_and_reinstatement_require_a_new_review_and_records_are_private(): void
    {
        [$maker, $reviewer, $partner, $reward] = $this->setupReview();
        $this->approvePartner($reviewer, $partner);
        $path = self::REGISTRY."/{$partner}/reward-reviews";
        $review = $this->actingAs($maker)->postJson($path, $this->evidence(['reward_id' => $reward, 'expected_partner_revision' => 2]))
            ->assertCreated()->json('review.id');
        $this->actingAs($reviewer)->postJson(self::REGISTRY."/{$partner}/suspend", $this->evidence(['expected_revision' => 2]))->assertOk();
        $this->postJson("$path/$review/approve", $this->evidence(['expected_revision' => 1]))->assertConflict();
        $this->postJson(self::REGISTRY."/{$partner}/reinstate", $this->evidence(['expected_revision' => 3]))->assertOk();
        $this->getJson("$path/$review")->assertOk()->assertJsonPath('review.terms_current', false);
        $this->postJson("$path/$review/approve", $this->evidence(['expected_revision' => 1]))->assertConflict();
        $this->postJson("$path/$review/reject", $this->evidence(['expected_revision' => 1]))->assertOk();
        $this->actingAs($maker)->postJson($path, $this->evidence(['reward_id' => $reward, 'expected_partner_revision' => 4]))->assertCreated();

        foreach (['customer', 'vendor'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson("$path/$review")->assertForbidden();
        }
    }

    public function test_wrong_currency_or_out_of_term_reward_is_ineligible(): void
    {
        [$maker, $reviewer, $partner, $reward] = $this->setupReview(['currency' => 'USD', 'ends_at' => now()->addDays(8)->toISOString()]);
        $this->approvePartner($reviewer, $partner);
        $this->actingAs($maker)->postJson(self::REGISTRY."/{$partner}/reward-reviews", $this->evidence(['reward_id' => $reward, 'expected_partner_revision' => 2]))
            ->assertConflict();
        $this->assertDatabaseCount('partner_reward_reviews', 0);
    }

    public function test_imported_approval_without_original_proposal_cannot_authorize_discovery_or_transition(): void
    {
        [$reviewer, $validReview, $path] = $this->sandboxOffer();
        $source = DB::table('partner_reward_reviews')->find($validReview);
        $this->actingAs($reviewer)->postJson("$path/$validReview/revoke", $this->evidence(['expected_revision' => 2]))->assertOk();
        $review = DB::table('partner_reward_reviews')->insertGetId([
            'partner_id' => $source->partner_id, 'partner_version_id' => $source->partner_version_id,
            'partner_revision' => $source->partner_revision, 'reward_id' => $source->reward_id,
            'proposed_by' => $source->proposed_by, 'created_at' => now(),
        ]);
        DB::table('partner_reward_review_events')->insert([
            'review_id' => $review, 'actor_id' => $reviewer->id, 'decision' => 'approve',
            'revision' => 2, 'reason' => 'Imported approval without proposal',
            'request_key' => hash('sha256', 'missing-proposal'), 'fingerprint' => hash('sha256', 'missing-proposal'),
            'created_at' => now(),
        ]);
        $before = DB::table('partner_reward_review_events')->count();
        $customer = User::factory()->create();
        $base = '/api/commercial/partner-rewards';
        $this->actingAs($customer)->getJson("$base/offers")->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'missing-proposal'])->assertConflict();
        $this->actingAs($reviewer)->getJson("$path/$review")->assertConflict();
        $this->postJson("$path/$review/revoke", $this->evidence(['expected_revision' => 2]))->assertConflict();
        $this->assertSame($before, DB::table('partner_reward_review_events')->count());
        $this->assertDatabaseCount('partner_reward_claims', 0);
        $this->assertDatabaseCount('loyalty_redemptions', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_independent_reward_approval_cannot_borrow_self_approved_partner_terms(): void
    {
        [, $validReview] = $this->sandboxOffer();
        [$maker, $reviewer, $partner, $reward] = $this->setupReview(['starts_at' => now()->subMinute()->toISOString()]);
        $version = DB::table('retail_partner_versions')->where('partner_id', $partner)->first();
        // Imported registry approval bypasses the normal independent reviewer.
        DB::table('retail_partner_events')->insert([
            'partner_id' => $partner, 'version_id' => $version->id,
            'action' => 'approve', 'reason' => 'Imported self approval',
            'actor_id' => $maker->id, 'revision' => 2,
            'request_key' => hash('sha256', 'self-approved-partner'), 'fingerprint' => hash('sha256', 'self-approved-partner'),
            'created_at' => now(),
        ]);
        $path = self::REGISTRY."/{$partner}/reward-reviews";
        $this->actingAs($maker)->postJson($path, $this->evidence(['reward_id' => $reward, 'expected_partner_revision' => 2]))
            ->assertConflict();

        // Even an independently approved reward cannot legitimize this registry.
        $review = DB::table('partner_reward_reviews')->insertGetId([
            'partner_id' => $partner, 'partner_version_id' => $version->id,
            'partner_revision' => 2, 'reward_id' => $reward,
            'proposed_by' => $maker->id, 'created_at' => now(),
        ]);
        foreach (['propose' => $maker, 'approve' => $reviewer] as $decision => $actor) {
            DB::table('partner_reward_review_events')->insert([
                'review_id' => $review, 'actor_id' => $actor->id, 'decision' => $decision,
                'revision' => $decision === 'propose' ? 1 : 2, 'reason' => 'Imported reward review',
                'request_key' => hash('sha256', 'self-approved-partner-'.$decision),
                'fingerprint' => hash('sha256', 'self-approved-partner-'.$decision), 'created_at' => now(),
            ]);
        }

        $base = '/api/commercial/partner-rewards';
        $this->actingAs(User::factory()->create())->getJson("$base/offers")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.review_id', $validReview);
        $this->postJson("$base/offers/$review/claim", ['idempotency_key' => 'self-approved-partner'])->assertConflict();
        $this->actingAs($reviewer)->getJson("$path/$review")->assertConflict();
        $this->assertDatabaseCount('partner_reward_claims', 0);
        $this->assertDatabaseCount('loyalty_redemptions', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_historical_claim_requires_the_original_proposal_even_with_matching_independent_approval(): void
    {
        [$reviewer, $validReview, $path] = $this->sandboxOffer();
        $source = DB::table('partner_reward_reviews')->find($validReview);
        $customer = User::factory()->create();
        $review = DB::table('partner_reward_reviews')->insertGetId([
            'partner_id' => $source->partner_id, 'partner_version_id' => $source->partner_version_id,
            'partner_revision' => $source->partner_revision, 'reward_id' => $source->reward_id,
            'proposed_by' => $source->proposed_by, 'created_at' => now(),
        ]);
        $approval = DB::table('partner_reward_review_events')->insertGetId([
            'review_id' => $review, 'actor_id' => $reviewer->id, 'decision' => 'approve',
            'revision' => 2, 'reason' => 'Historical approval without proposal',
            'request_key' => hash('sha256', 'historical-no-proposal'), 'fingerprint' => hash('sha256', 'historical-no-proposal'),
            'created_at' => now(),
        ]);
        $key = 'historical-no-proposal-claim';
        $request = hash('sha256', 'partner-reward-claim:'.$customer->id.':'.$key);
        $redemption = DB::table('loyalty_redemptions')->insertGetId([
            'user_id' => $customer->id, 'reward_id' => $source->reward_id, 'points_cost' => 0,
            'status' => 'pending', 'request_key' => $request, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('partner_reward_claims')->insert([
            'review_id' => $review, 'approval_event_id' => $approval, 'user_id' => $customer->id,
            'redemption_id' => $redemption, 'request_key' => $request, 'created_at' => now(),
        ]);
        $base = '/api/commercial/partner-rewards';
        $this->actingAs($customer)->getJson("$base/claims")->assertConflict();
        $this->postJson("$base/claim-receipt", ['idempotency_key' => $key])->assertConflict();
        $this->actingAs($reviewer)->getJson("$path/$review")->assertConflict();
        foreach (['fulfill', 'reject'] as $action) {
            $this->postJson("/api/commercial/loyalty/redemptions/$redemption/$action",
                ['reason' => 'Missing original proposal evidence'])->assertConflict();
        }
        $this->assertDatabaseHas('loyalty_redemptions', ['id' => $redemption, 'status' => 'pending']);
        $this->assertDatabaseCount('loyalty_redemption_events', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_governance_history_is_immutable(): void
    {
        [$maker, $reviewer, $partner, $reward] = $this->setupReview();
        $this->approvePartner($reviewer, $partner);
        $review = $this->actingAs($maker)->postJson(self::REGISTRY."/{$partner}/reward-reviews", $this->evidence(['reward_id' => $reward, 'expected_partner_revision' => 2]))
            ->assertCreated()->json('review.id');
        $this->expectException(QueryException::class);
        DB::table('partner_reward_review_events')->where('review_id', $review)->update(['reason' => 'Altered evidence']);
    }
}
