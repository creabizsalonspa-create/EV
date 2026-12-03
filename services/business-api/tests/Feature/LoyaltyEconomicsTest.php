<?php

namespace Tests\Feature;

use App\Http\Controllers\LoyaltyController;
use App\Models\ChargingSession;
use App\Models\Finance\TariffVersion;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Commercial\Loyalty\LoyaltyService;
use App\Services\Finance\FinanceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LoyaltyEconomicsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loyalty.enabled' => true]);
        Route::middleware(['web', 'auth'])->prefix('loyalty-test')->group(base_path('routes/loyalty.php'));
    }

    private function path(string $part): string
    {
        return '/loyalty-test/commercial/loyalty/'.$part;
    }

    private function fixture(): array
    {
        return (require base_path('tests/Fixtures/vendor-payout.php'))();
    }

    private function policy(array $f, array $extra = []): object
    {
        return app(LoyaltyService::class)->publish('loyalty_policies', $f['maker']->id, array_replace(['currency' => 'AED', 'minor_units' => 2, 'enabled' => true, 'points_numerator' => 1, 'minor_denominator' => 10, 'gold_threshold' => 100, 'platinum_threshold' => 500, 'gold_multiplier_bps' => 12500, 'platinum_multiplier_bps' => 15000, 'invoice_cap' => 1000, 'daily_cap' => 10000, 'expiry_days' => 30, 'daily_redemption_limit' => 5, 'effective_from' => now()->subDay()->format('Y-m-d H:i:s')], $extra), 'policy-'.bin2hex(random_bytes(5)));
    }

    private function reward(array $f, array $extra = []): object
    {
        return app(LoyaltyService::class)->publish('loyalty_rewards', $f['maker']->id, array_replace(['currency' => 'AED', 'name' => 'Reusable bottle TEST', 'name_ar' => 'زجاجة قابلة لإعادة الاستخدام', 'description' => 'Manual test reward; no verified partner delivery.', 'description_ar' => 'مكافأة اختبار يدوية', 'points_cost' => 80, 'stock' => 2, 'per_user_limit' => 1, 'starts_at' => now()->subHour()->format('Y-m-d H:i:s'), 'ends_at' => now()->addDays(10)->format('Y-m-d H:i:s')], $extra), 'reward-'.bin2hex(random_bytes(5)));
    }

    public function test_private_reward_review_filters_are_bounded_and_never_widen_owner_scope(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $reward = $this->reward($f);
        $service = app(LoyaltyService::class);
        $service->earn($f['invoice']->id, $f['customer']->id);
        $redemption = $service->redeem($f['customer']->id, $reward->id, $f['customer']->id, 'bounded-private-review');
        $url = $this->path('redemptions');
        $before = DB::table('loyalty_ledger')->count();
        $this->actingAs($f['maker'])->getJson($url.'?status=pending&user_id='.$f['customer']->id.'&reward_id='.$reward->id)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('scope.user_id', $f['customer']->id)
            ->assertJsonPath('scope.reward_id', $reward->id)
            ->assertJsonPath('scope.status', 'pending')
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $redemption->id)
            ->assertJsonMissingPath('data.0.request_key');
        $this->getJson($url.'?status=fulfilled')->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.'?page=2&status=pending')->assertOk()
            ->assertJsonPath('current_page', 2)->assertJsonCount(0, 'data');
        $this->actingAs(User::factory()->create())->getJson($url.'?user_id='.$f['customer']->id)
            ->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.'/'.$redemption->id)->assertNotFound();
        $this->actingAs($f['customer'])->getJson($url.'/'.$redemption->id)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        foreach (['status=unknown', 'user_id=0001', 'reward_id=9007199254740992', 'user_id[]=1'] as $invalid) {
            $this->getJson($url.'?'.$invalid)->assertUnprocessable();
        }
        foreach (['ledger', 'policies', 'rewards', 'redemptions'] as $part) {
            $this->getJson($this->path($part).'?page=100001')->assertUnprocessable();
            $this->getJson($this->path($part).'?page=0')->assertUnprocessable();
        }
        $this->assertSame($before, DB::table('loyalty_ledger')->count());
        $this->assertDatabaseHas('loyalty_redemptions', ['id' => $redemption->id, 'status' => 'pending']);
    }

    public function test_coupon_discovery_excludes_private_revoked_expired_and_exhausted_offers(): void
    {
        $fixture = $this->fixture();
        $this->policy($fixture);
        $reward = $this->reward($fixture, ['stock' => 1]);
        $url = '/loyalty-test/commercial/coupons';
        $payload = [
            'code' => 'PRIVATE-COUPON-01', 'reward_id' => $reward->id, 'claim_limit' => 1, 'per_user_limit' => 1,
            'starts_at' => now()->subMinutes(10)->toISOString(), 'ends_at' => now()->addHour()->toISOString(),
            'idempotency_key' => 'private-publication',
        ];
        $this->actingAs($fixture['maker']);
        $private = $this->postJson($url, $payload)->assertCreated()->json('id');
        $listed = $this->postJson($url, array_replace($payload, [
            'listed' => true, 'code' => 'LISTED-COUPON-01', 'idempotency_key' => 'listed-publication',
        ]))->assertCreated()->json('id');
        $expired = $this->postJson($url, array_replace($payload, [
            'listed' => true, 'code' => 'EXPIRED-COUPON-01', 'idempotency_key' => 'expired-publication',
            'ends_at' => now()->addMinute()->toISOString(),
        ]))->assertCreated()->json('id');
        $this->travel(2)->minutes();
        $this->getJson($url.'/eligible')->assertForbidden();
        $this->actingAs($fixture['customer'])->getJson($url.'/eligible')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $listed)->assertDontSee('LISTED-COUPON-01');
        $claim = ['idempotency_key' => 'listed-claim'];
        $this->postJson($url.'/eligible/'.$private.'/claim', $claim)->assertNotFound();
        $this->postJson($url.'/eligible/'.$expired.'/claim', $claim)->assertConflict();
        $this->postJson($url.'/eligible/'.$listed.'/claim', $claim)->assertOk();
        $this->getJson($url.'/eligible')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs(User::factory()->create())->postJson($url.'/claim', [
            'code' => $payload['code'], 'idempotency_key' => 'stock-exhausted',
        ])->assertConflict();
        $this->actingAs($fixture['maker'])->postJson($url.'/'.$listed.'/revoke', [
            'reason' => 'Synthetic listed coupon revocation',
        ])->assertOk()->assertJsonPath('claims', 1);
        $this->actingAs($fixture['customer'])->postJson($url.'/eligible/'.$listed.'/claim', $claim)->assertOk();
        $this->assertDatabaseCount('loyalty_coupon_claims', 1);
    }

    public function test_coupon_claim_is_private_idempotent_and_uses_canonical_reward_fulfillment(): void
    {
        $fixture = $this->fixture();
        $this->policy($fixture);
        $reward = $this->reward($fixture);
        $url = '/loyalty-test/commercial/coupons';
        $code = 'SYNTHETIC-REWARD-01';
        $payload = [
            'code' => $code, 'reward_id' => $reward->id, 'claim_limit' => 2, 'per_user_limit' => 1,
            'starts_at' => now()->subMinutes(5)->toISOString(), 'ends_at' => now()->addDay()->toISOString(),
            'idempotency_key' => 'publish-synthetic-coupon',
        ];
        $this->actingAs($fixture['customer'])->postJson($url, $payload)->assertForbidden();
        $published = $this->actingAs($fixture['maker'])->postJson($url, $payload)->assertCreated()
            ->assertJsonMissingPath('code_hash')->assertDontSee($code)->json('id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('id', $published);
        $claim = ['code' => $code, 'idempotency_key' => 'synthetic-claim'];
        $this->actingAs($fixture['customer']);
        $receipt = $this->postJson($url.'/claim', $claim)->assertOk()
            ->assertJsonPath('claim.points_cost', 0)->assertJsonPath('claim.cash_value', false)
            ->assertJsonPath('claim.status', 'pending')->json('claim');
        $this->postJson($url.'/claim', $claim)->assertOk()->assertJsonPath('claim.id', $receipt['id']);
        $this->postJson($url.'/claim', array_replace($claim, ['code' => 'CHANGED-REWARD-01']))->assertConflict();
        $this->postJson($url.'/claim', array_replace($claim, ['idempotency_key' => 'second-claim']))->assertConflict();
        $this->actingAs(User::factory()->create())->postJson($url.'/claim-receipt', ['idempotency_key' => $claim['idempotency_key']])
            ->assertOk()->assertJsonPath('claim', null);
        $this->actingAs($fixture['maker'])->postJson($url.'/'.$published.'/revoke', ['reason' => 'Synthetic administrative revocation'])->assertOk();
        app(LoyaltyService::class)->transition($receipt['redemption_id'], $fixture['maker'], 'fulfill', 'Synthetic approved manual fulfillment');
        $this->actingAs($fixture['customer'])->getJson($url.'/claims')->assertOk()
            ->assertJsonPath('data.0.status', 'fulfilled')->assertDontSee($code);
        $this->postJson($url.'/claim-receipt', ['idempotency_key' => $claim['idempotency_key']])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('claim.id', $receipt['id'])->assertJsonPath('claim.status', 'fulfilled');
        $this->assertDatabaseCount('loyalty_coupon_claims', 1);
        $this->assertDatabaseMissing('loyalty_ledger', ['redemption_id' => $receipt['redemption_id']]);
    }

    public function test_coupon_expiry_is_rechecked_after_reward_inventory_lock(): void
    {
        $fixture = $this->fixture();
        $this->policy($fixture);
        $reward = $this->reward($fixture);
        $url = '/loyalty-test/commercial/coupons';
        $expiry = now()->startOfSecond()->addMinute();
        $coupon = $this->actingAs($fixture['maker'])->postJson($url, [
            'code' => 'LOCK-EXPIRY-REWARD', 'listed' => true, 'reward_id' => $reward->id,
            'claim_limit' => 1, 'per_user_limit' => 1, 'starts_at' => now()->subMinute()->toISOString(),
            'ends_at' => $expiry->toISOString(), 'idempotency_key' => 'publish-lock-expiry',
        ])->assertCreated()->json('id');
        $lockObserved = false;
        DB::listen(function ($query) use ($expiry, &$lockObserved) {
            if (! $lockObserved && str_starts_with($query->sql, 'select * from "loyalty_rewards"')) {
                $lockObserved = true;
                $this->travelTo($expiry);
            }
        });

        try {
            $this->actingAs($fixture['customer'])->postJson($url.'/eligible/'.$coupon.'/claim', [
                'idempotency_key' => 'claim-expired-after-lock',
            ])->assertConflict()->assertJsonPath('message', 'Coupon is unavailable.');
            $this->assertTrue($lockObserved);
            $this->assertDatabaseCount('loyalty_coupon_claims', 0);
            $this->assertDatabaseCount('loyalty_redemptions', 0);
        } finally {
            $this->travelBack();
        }
    }

    public function test_revoked_admin_authority_cannot_publish_or_decide_redemptions_from_a_stale_snapshot(): void
    {
        foreach (['role', 'account_status', 'auth_epoch', 'password'] as $field) {
            $f = $this->fixture();
            $this->policy($f);
            $reward = $this->reward($f);
            $service = app(LoyaltyService::class);
            $service->earn($f['invoice']->id, $f['customer']->id);
            $redemption = $service->redeem($f['customer']->id, $reward->id, $f['customer']->id, 'before-'.$field);
            $snapshot = $f['maker']->fresh();
            $values = ['currency' => 'AED', 'name' => 'Synthetic test reward', 'name_ar' => 'مكافأة اختبار', 'description' => 'Manual noncash test benefit', 'description_ar' => 'مكافأة اختبار غير نقدية', 'points_cost' => 1, 'stock' => 1, 'per_user_limit' => 1, 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay()];
            $changed = match ($field) {
                'role' => 'customer', 'account_status' => 'suspended',
                'auth_epoch' => (int) $snapshot->auth_epoch + 1,
                'password' => bcrypt('ChangedSyntheticPassword9!'),
            };
            DB::table('users')->where('id', $snapshot->id)->update([$field => $changed]);
            $counts = [DB::table('loyalty_rewards')->count(), DB::table('loyalty_ledger')->count(), DB::table('loyalty_redemption_events')->count(), DB::table('audit_events')->count()];
            foreach (['publish', 'transition'] as $operation) {
                try {
                    if ($operation === 'publish') {
                        $service->publish('loyalty_rewards', $snapshot, $values, 'stale-'.$field);
                    } else {
                        $service->transition($redemption->id, $snapshot, 'reject', 'Stale Admin must not decide');
                    }
                    $this->fail('Revoked Admin action was accepted.');
                } catch (HttpException $e) {
                    $this->assertSame(in_array($field, ['role', 'account_status'], true) ? 403 : 409, $e->getStatusCode());
                }
            }
            $this->assertSame($counts, [DB::table('loyalty_rewards')->count(), DB::table('loyalty_ledger')->count(), DB::table('loyalty_redemption_events')->count(), DB::table('audit_events')->count()]);
            $this->assertSame('pending', DB::table('loyalty_redemptions')->where('id', $redemption->id)->value('status'));
        }
    }

    public function test_http_scope_cannot_borrow_a_revoked_admin_for_private_reads_or_foreign_awards(): void
    {
        Route::middleware(['web', 'auth', 'loyalty-stale-fixture'])->group(function () {
            Route::get('/loyalty-stale-fixture/redemptions', [LoyaltyController::class, 'redemptions']);
            Route::post('/loyalty-stale-fixture/invoices/{invoice}/earn', [LoyaltyController::class, 'earn']);
        });
        foreach (['role', 'account_status', 'auth_epoch', 'password'] as $field) {
            $f = $this->fixture();
            $this->policy($f);
            $reward = $this->reward($f);
            $service = app(LoyaltyService::class);
            $service->earn($f['invoice']->id, $f['customer']->id);
            $service->redeem($f['customer']->id, $reward->id, $f['customer']->id, 'http-'.$field);
            $foreign = $this->fixture();
            $snapshot = $f['maker']->fresh();
            $changed = match ($field) {
                'role' => 'customer', 'account_status' => 'suspended',
                'auth_epoch' => (int) $snapshot->auth_epoch + 1,
                'password' => bcrypt('ChangedSyntheticPassword9!'),
            };
            $this->app->bind('loyalty-stale-fixture', fn () => new class($field, $changed)
            {
                public function __construct(private string $field, private mixed $value) {}

                public function handle(Request $request, \Closure $next)
                {
                    DB::table('users')->where('id', $request->user()->id)->update([$this->field => $this->value]);

                    return $next($request);
                }
            });
            $counts = [DB::table('loyalty_awards')->count(), DB::table('loyalty_ledger')->count(), DB::table('audit_events')->count()];
            $status = in_array($field, ['role', 'account_status'], true) ? 403 : 409;
            $this->actingAs($snapshot)->getJson('/loyalty-stale-fixture/redemptions')->assertStatus($status)->assertJsonMissingPath('data');
            $this->actingAs($snapshot)->postJson('/loyalty-stale-fixture/invoices/'.$foreign['invoice']->id.'/earn')->assertStatus($status)->assertJsonMissingPath('account');
            $this->assertSame($counts, [DB::table('loyalty_awards')->count(), DB::table('loyalty_ledger')->count(), DB::table('audit_events')->count()]);
        }
    }

    public function test_qualifying_invoice_earns_exact_points_once_and_keeps_cash_ledger_unchanged(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $this->actingAs($f['customer'])->postJson($this->path('invoices/'.$f['invoice']->id.'/earn'))->assertCreated()->assertJsonPath('award.points', 100)->assertJsonPath('award.tier', 'Silver')->assertJsonPath('account.spendable_points', 100);
        $this->postJson($this->path('invoices/'.$f['invoice']->id.'/earn'))->assertCreated();
        $this->getJson($this->path('account'))->assertOk()->assertJsonPath('balance_points', 100)->assertJsonPath('cash_value', false)->assertJsonPath('tier_by_currency.AED.tier', 'Gold');
        $this->assertDatabaseCount('loyalty_awards', 1);
        $this->assertDatabaseCount('loyalty_ledger', 1);
        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertDatabaseCount('finance_journals', 2);
    }

    public function test_partial_refund_reverses_proportional_points_and_repeated_reconcile_is_idempotent(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $service = app(LoyaltyService::class);
        $service->earn($f['invoice']->id, $f['customer']->id);
        app(FinanceService::class)->refund($f['invoice'], $f['maker']->id, 525, 'loyalty-half', 'Half refund');
        $this->actingAs($f['customer'])->getJson($this->path('account'))->assertJsonPath('balance_points', 100)->assertJsonPath('pending_reconciliation_points', 50)->assertJsonPath('spendable_points', 50);
        $this->postJson($this->path('reconcile'))->assertOk()->assertJsonPath('account.balance_points', 50);
        $this->postJson($this->path('reconcile'))->assertOk()->assertJsonPath('account.balance_points', 50);
        $this->assertDatabaseCount('loyalty_ledger', 2);
    }

    public function test_redemption_reserves_lots_inventory_and_is_payload_bound_then_admin_fulfills(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $reward = $this->reward($f);
        $other = $this->reward($f);
        app(LoyaltyService::class)->earn($f['invoice']->id, $f['customer']->id);
        $this->actingAs($f['customer']);
        $id = $this->postJson($this->path('rewards/'.$reward->id.'/redeem'), ['idempotency_key' => 'reward'])->assertCreated()->assertJsonPath('account.balance_points', 20)->assertJsonPath('redemption.status', 'pending')->json('redemption.id');
        $this->postJson($this->path('rewards/'.$reward->id.'/redeem'), ['idempotency_key' => 'reward'])->assertCreated();
        $this->postJson($this->path('rewards/'.$other->id.'/redeem'), ['idempotency_key' => 'reward'])->assertConflict();
        $this->postJson($this->path('redemptions/'.$id.'/fulfill'), ['reason' => 'Physical bottle handed over'])->assertForbidden();
        $this->actingAs($f['maker'])->postJson($this->path('redemptions/'.$id.'/fulfill'), ['reason' => 'TEST bottle collection confirmed'])->assertOk()->assertJsonPath('redemption.status', 'fulfilled');
        $this->postJson($this->path('redemptions/'.$id.'/fulfill'), ['reason' => 'TEST bottle collection confirmed'])->assertOk();
        $this->postJson($this->path('redemptions/'.$id.'/fulfill'), ['reason' => 'Changed decision reason'])->assertConflict();
        $this->assertDatabaseCount('loyalty_redemptions', 1);
        $this->assertDatabaseCount('loyalty_allocations', 1);
        $this->assertDatabaseCount('finance_journals', 2);
    }

    public function test_refund_after_redemption_creates_points_debt_blocks_fulfillment_and_rejection_releases_safely(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $reward = $this->reward($f);
        $service = app(LoyaltyService::class);
        $service->earn($f['invoice']->id, $f['customer']->id);
        $redemption = $service->redeem($f['customer']->id, $reward->id, $f['customer']->id, 'reward');
        app(FinanceService::class)->refund($f['invoice'], $f['maker']->id, 1050, 'full-after-reward', 'Full source refund');
        $this->actingAs($f['customer'])->postJson($this->path('reconcile'))->assertOk()->assertJsonPath('account.balance_points', -80)->assertJsonPath('account.spendable_points', 0);
        $this->actingAs($f['maker'])->postJson($this->path('redemptions/'.$redemption->id.'/fulfill'), ['reason' => 'Do not fulfill debt'])->assertConflict();
        $this->postJson($this->path('redemptions/'.$redemption->id.'/reject'), ['reason' => 'Refunded source; reward cancelled'])->assertOk();
        $this->actingAs($f['customer'])->getJson($this->path('account'))->assertJsonPath('balance_points', 0);
        $this->assertDatabaseCount('loyalty_ledger', 4);
    }

    public function test_expiration_then_refund_does_not_double_claw_back_expired_points_and_rejection_does_not_revive_them(): void
    {
        $f = $this->fixture();
        $this->policy($f, ['expiry_days' => 1]);
        $reward = $this->reward($f);
        $service = app(LoyaltyService::class);
        $service->earn($f['invoice']->id, $f['customer']->id);
        $r = $service->redeem($f['customer']->id, $reward->id, $f['customer']->id, 'before-expiry');
        $this->travel(2)->days();
        $this->assertSame(0, $service->reconcile($f['customer']->id, $f['customer']->id)['balance_points']);
        app(FinanceService::class)->refund($f['invoice'], $f['maker']->id, 1050, 'after-expiry', 'Refund after points expiry');
        $this->assertSame(-80, $service->reconcile($f['customer']->id, $f['customer']->id)['balance_points']);
        $service->transition($r->id, $f['maker']->id, 'reject', 'Reward cannot be collected');
        $this->assertSame(0, $service->account($f['customer']->id)['balance_points']);
        $service->reconcile($f['customer']->id, $f['customer']->id);
        $this->assertSame(0, $service->account($f['customer']->id)['balance_points']);
    }

    public function test_partial_refund_before_first_earn_grants_only_net_points_and_future_policy_does_not_rewrite_award(): void
    {
        $f = $this->fixture();
        $p = $this->policy($f);
        app(FinanceService::class)->refund($f['invoice'], $f['maker']->id, 525, 'before-earn', 'Partial source refund');
        $service = app(LoyaltyService::class);
        $award = $service->earn($f['invoice']->id, $f['customer']->id);
        $this->assertSame($p->id, $award->policy_id);
        $this->assertSame(50, $service->account($f['customer']->id)['balance_points']);
        $this->policy($f, ['points_numerator' => 50, 'effective_from' => now()->addHour()->format('Y-m-d H:i:s')]);
        $service->earn($f['invoice']->id, $f['customer']->id);
        $this->assertSame(50, $service->account($f['customer']->id)['balance_points']);
        $this->assertDatabaseCount('loyalty_awards', 1);
    }

    public function test_pending_refund_hold_prevents_spending_previously_earned_points(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $service = app(LoyaltyService::class);
        $service->earn($f['invoice']->id, $f['customer']->id);
        $reward = $this->reward($f);
        DB::table('finance_refund_requests')->insert(['invoice_id' => $f['invoice']->id, 'user_id' => $f['customer']->id, 'amount_minor' => 100, 'reason' => 'Pending refund request', 'request_key' => hash('sha256', 'hold'), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($f['customer'])->getJson($this->path('account'))->assertJsonPath('redemption_hold', true)->assertJsonPath('spendable_points', 0);
        $this->postJson($this->path('rewards/'.$reward->id.'/redeem'), ['idempotency_key' => 'held'])->assertConflict();
        $this->assertDatabaseCount('loyalty_redemptions', 0);
    }

    public function test_roles_privacy_payload_limits_and_production_gate_are_enforced(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $reward = $this->reward($f);
        app(LoyaltyService::class)->earn($f['invoice']->id, $f['customer']->id);
        $r = app(LoyaltyService::class)->redeem($f['customer']->id, $reward->id, $f['customer']->id, 'private');
        $this->actingAs(User::factory()->create())->getJson($this->path('redemptions/'.$r->id))->assertNotFound();
        $this->getJson($this->path('redemptions'))->assertJsonCount(0, 'data');
        $this->getJson($this->path('ledger'))->assertJsonCount(0, 'data');
        $this->postJson($this->path('invoices/'.$f['invoice']->id.'/earn'))->assertNotFound();
        $this->postJson($this->path('policies'), [])->assertForbidden();
        $this->actingAs($f['maker'])->postJson($this->path('policies'), ['currency' => 'AED', 'points_numerator' => 1.5])->assertUnprocessable();
        $this->app->detectEnvironment(fn () => 'production');
        try {
            app(LoyaltyService::class)->reconcile($f['customer']->id, $f['maker']->id);
            $this->fail('Production loyalty mutation accepted');
        } catch (HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
    }

    public function test_points_ledger_is_database_immutable(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        app(LoyaltyService::class)->earn($f['invoice']->id, $f['customer']->id);
        $this->expectException(QueryException::class);
        DB::table('loyalty_ledger')->update(['points' => 999]);
    }

    private function additionalInvoice(array $f, int $paid): object
    {
        $session = ChargingSession::findOrFail($f['invoice']->charging_session_id);
        $reservation = Reservation::findOrFail($session->reservation_id);
        $next = Reservation::create(['user_id' => $f['customer']->id, 'station_id' => $reservation->station_id, 'starts_at' => Carbon::parse(Reservation::where('station_id', $reservation->station_id)->max('starts_at'))->addHour(), 'status' => 'confirmed', 'idempotency_key' => bin2hex(random_bytes(10))]);
        $charging = ChargingSession::create(['reservation_id' => $next->id, 'status' => 'stopped', 'energy_wh' => 10000, 'rate_minor_per_kwh' => 100, 'currency' => 'AED', 'total_minor' => 1000, 'stopped_at' => now()]);
        $quote = DB::table('finance_session_quotes')->find($f['invoice']->quote_id);
        $service = app(FinanceService::class);
        $service->snapshotSession($charging, TariffVersion::findOrFail($quote->tariff_version_id));
        $invoice = $service->issue($charging, $f['customer']->id);
        if ($paid > 0) {
            $service->pay($invoice, $f['customer']->id, $paid, 'additional-'.$invoice->id);
        }

        return $invoice;
    }

    public function test_invoice_fixtures_allocate_distinct_slots_with_a_frozen_clock(): void
    {
        $this->travelTo(now()->startOfHour());
        $f = $this->fixture();
        $this->additionalInvoice($f, 0);
        $this->additionalInvoice($f, 0);
        $starts = Reservation::orderBy('starts_at')->pluck('starts_at')->map(fn ($date) => (string) $date)->all();
        $this->assertSame([now()->toDateTimeString(), now()->addHour()->toDateTimeString(), now()->addHours(2)->toDateTimeString()], $starts);
    }

    public function test_partial_and_unpaid_sources_cannot_mint_points(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        foreach ([0, 500] as $paid) {
            $invoice = $this->additionalInvoice($f, $paid);
            $this->actingAs($f['customer'])->postJson($this->path('invoices/'.$invoice->id.'/earn'))->assertConflict();
        }
        $this->assertDatabaseCount('loyalty_awards', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
    }

    public function test_tier_multipliers_and_per_member_reward_limit_are_server_enforced(): void
    {
        $f = $this->fixture();
        $this->policy($f, ['gold_threshold' => 100, 'platinum_threshold' => 200, 'daily_cap' => 1000, 'invoice_cap' => 1000]);
        $service = app(LoyaltyService::class);
        $a = $service->earn($f['invoice']->id, $f['customer']->id);
        $b = $service->earn($this->additionalInvoice($f, 1050)->id, $f['customer']->id);
        $c = $service->earn($this->additionalInvoice($f, 1050)->id, $f['customer']->id);
        $this->assertSame(['Silver', 'Gold', 'Platinum'], [$a->tier, $b->tier, $c->tier]);
        $this->assertSame([100, 125, 150], [(int) $a->points, (int) $b->points, (int) $c->points]);
        $reward = $this->reward($f);
        $service->redeem($f['customer']->id, $reward->id, $f['customer']->id, 'first');
        $this->actingAs($f['customer'])->postJson($this->path('rewards/'.$reward->id.'/redeem'), ['idempotency_key' => 'second'])->assertConflict();
        $this->assertDatabaseCount('loyalty_redemptions', 1);
        $this->assertSame(295, $service->account($f['customer']->id)['balance_points']);
    }

    public function test_daily_earn_cap_is_enforced_and_expired_rejection_does_not_revive_points(): void
    {
        $f = $this->fixture();
        $this->policy($f, ['invoice_cap' => 100, 'daily_cap' => 100, 'expiry_days' => 1]);
        $service = app(LoyaltyService::class);
        $service->earn($f['invoice']->id, $f['customer']->id);
        $next = $this->additionalInvoice($f, 1050);
        $this->actingAs($f['customer'])->postJson($this->path('invoices/'.$next->id.'/earn'))->assertConflict();
        $reward = $this->reward($f);
        $r = $service->redeem($f['customer']->id, $reward->id, $f['customer']->id, 'expiry-reject');
        $this->travel(2)->days();
        $service->transition($r->id, $f['maker']->id, 'reject', 'Expired uncollected test reward');
        $this->assertSame(0, $service->account($f['customer']->id)['balance_points']);
        $this->assertSame(100, -(int) DB::table('loyalty_ledger')->where('kind', 'expiry')->sum('points'));
    }

    public function test_uncertain_psp_cannot_mint_points_and_confirmed_lost_chargeback_claws_back_without_cash_mutation(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $service = app(LoyaltyService::class);
        // Construct operational source observations, not a client success assertion or real merchant response.
        $checkout = DB::table('gateway_checkouts')->insertGetId(['invoice_id' => $f['invoice']->id, 'user_id' => $f['customer']->id, 'provider' => 'stripe_test', 'provider_reference' => 'pi_Loyalty', 'request_key' => hash('sha256', 'checkout'), 'fingerprint' => hash('sha256', 'checkout'), 'currency' => 'AED', 'amount_minor' => 1050, 'status' => 'captured', 'created_at' => now(), 'updated_at' => now()]);
        $intent = DB::table('payment_recovery_intents')->insertGetId(['identity' => hash('sha256', 'intent'), 'scope' => 'charging', 'checkout_id' => $checkout, 'actor_id' => $f['customer']->id, 'kind' => 'refund', 'fingerprint' => hash('sha256', 'intent'), 'provider' => 'stripe_test', 'currency' => 'AED', 'amount_minor' => 100, 'status' => 'uncertain', 'retry_until' => now()->addHours(23), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($f['customer'])->postJson($this->path('invoices/'.$f['invoice']->id.'/earn'))->assertConflict();
        $this->assertDatabaseCount('loyalty_awards', 0);
        DB::table('payment_recovery_intents')->where('id', $intent)->update(['status' => 'completed']);
        $service->earn($f['invoice']->id, $f['customer']->id);
        $case = DB::table('gateway_cases')->insertGetId(['invoice_id' => $f['invoice']->id, 'user_id' => $f['customer']->id, 'kind' => 'dispute', 'request_key' => hash('sha256', 'lost'), 'fingerprint' => hash('sha256', 'lost'), 'amount_minor' => 1050, 'reason' => 'TEST lost chargeback source', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('external_disputes')->insert(['checkout_id' => $checkout, 'case_id' => $case, 'provider_reference' => 'dp_Loyalty', 'charge_reference' => 'ch_Loyalty', 'currency' => 'AED', 'amount_minor' => 1050, 'status' => 'lost', 'reason' => 'fraudulent', 'settlement_hold' => true, 'provider_observed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson($this->path('reconcile'))->assertOk()->assertJsonPath('account.balance_points', 0)->assertJsonPath('account.qualified_lifetime_points', 0)->assertJsonPath('account.redemption_hold', true);
        $this->assertDatabaseCount('finance_journals', 2);
        $this->assertDatabaseCount('finance_refunds', 0);
    }
}
