<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\SubscriptionPaidCycle;
use App\Services\Commercial\SubscriptionService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth', 'throttle:platform-api'])->prefix('subscription-test')->group(base_path('routes/subscriptions.php'));
    }

    private function plan(array $extra = []): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $v = array_replace(['code' => 'vendor-pro', 'name' => 'Operator Pro', 'audience' => 'vendor', 'currency' => 'AED', 'minor_units' => 2, 'price_minor' => 999, 'tax_bps' => 500, 'interval' => 'month', 'entitlements' => ['analytics' => true, 'staff_limit' => 5]], $extra);

        return $this->actingAs($admin)->postJson('/subscription-test/commercial/plans', $v)->assertCreated()->json();
    }

    private function subscribe(array $p, ?User $u = null): array
    {
        $u ??= User::factory()->create(['role' => $p['audience']]);
        $d = $this->actingAs($u)->postJson('/subscription-test/commercial/subscriptions', ['plan_id' => $p['id'], 'idempotency_key' => 'enroll'])->assertCreated()->json();

        return [$u, $d, '/subscription-test/commercial/subscriptions/'.$d['subscription']['id']];
    }

    private function pay(array $f, string $key = 'pay', string $outcome = 'succeeded'): array
    {
        return $this->actingAs($f[0])->postJson($f[2].'/mock-payment', ['invoice_id' => end($f[1]['invoices'])['id'], 'outcome' => $outcome, 'idempotency_key' => $key])->assertOk()->json();
    }

    public function test_stale_service_actor_cannot_enroll_change_pay_or_publish(): void
    {
        $p = $this->plan();
        $f = $this->subscribe($p);
        $service = app(SubscriptionService::class);
        $vendor = $f[0];
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'vendor']);
        $before = DB::table('commercial_subscription_ledger')->count();
        DB::table('users')->where('id', $vendor->id)->update(['auth_epoch' => (int) $vendor->auth_epoch + 1]);
        DB::table('users')->where('id', $other->id)->update(['account_status' => 'suspended']);
        DB::table('users')->where('id', $admin->id)->update(['role' => 'customer']);
        $operations = [
            fn () => $service->subscribe($other, $p['id'], 'stale-enroll'),
            fn () => $service->change($vendor, $f[1]['subscription']['id'], 'cancel_now', null, 'stale-change'),
            fn () => $service->mockPay($vendor, $f[1]['subscription']['id'], $f[1]['invoices'][0]['id'], 'succeeded', 'stale-pay'),
            fn () => $service->publish($admin, []),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Revoked service actor was accepted.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
        $this->assertDatabaseCount('commercial_plan_versions', 1);
        $this->assertDatabaseCount('commercial_subscriptions', 1);
        $this->assertDatabaseCount('commercial_subscription_invoices', 1);
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
        $this->assertDatabaseCount('commercial_subscription_events', 1);
        $this->assertSame($before, DB::table('commercial_subscription_ledger')->count());
    }

    public function test_admin_cannot_preview_or_schedule_for_suspended_subscription_owner(): void
    {
        $basic = $this->plan();
        $pro = $this->plan(['code' => 'vendor-advanced', 'price_minor' => 2999]);
        $f = $this->subscribe($basic);
        $this->pay($f);
        $admin = User::factory()->create(['role' => 'admin']);
        $service = app(SubscriptionService::class);
        $id = $f[1]['subscription']['id'];
        $before = DB::table('commercial_subscription_ledger')->count();
        $events = DB::table('commercial_subscription_events')->count();
        DB::table('users')->where('id', $f[0]->id)->update(['account_status' => 'suspended']);
        foreach ([
            fn () => $service->previewChange($admin, $id, $pro['id']),
            fn () => $service->change($admin, $id, 'change_plan', $pro['id'], 'suspended-owner'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Suspended subscription owner was eligible.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
        $this->assertNull(DB::table('commercial_subscriptions')->where('id', $id)->value('next_plan_id'));
        $this->assertDatabaseCount('commercial_subscription_invoices', 1);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
        $this->assertSame($events, DB::table('commercial_subscription_events')->count());
        $this->assertSame($before, DB::table('commercial_subscription_ledger')->count());
        DB::table('users')->where('id', $f[0]->id)->update(['account_status' => 'active']);
        $this->assertSame($pro['id'], $service->previewChange($admin, $id, $pro['id'])['proposed_plan_id']);
    }

    public function test_active_pointer_without_paid_invoice_cannot_preview_or_schedule(): void
    {
        $basic = $this->plan();
        $pro = $this->plan(['code' => 'vendor-advanced', 'price_minor' => 2999]);
        $f = $this->subscribe($basic);
        $id = $f[1]['subscription']['id'];
        $invoice = DB::table('commercial_subscription_invoices')->where('subscription_id', $id)->first();
        $original = DB::table('commercial_subscriptions')->find($id);
        // Synthetic imported pointer, not an accepted payment. Never modify
        // an immutable invoice, receipt or posting to construct this fixture.
        DB::table('commercial_subscriptions')->where('id', $id)->update([
            'status' => 'active', 'cycle_number' => $invoice->cycle_number,
            'period_start' => $invoice->period_start, 'period_end' => $invoice->period_end,
        ]);
        $events = DB::table('commercial_subscription_events')->count();
        $ledger = DB::table('commercial_subscription_ledger')->count();
        $this->getJson($f[2].'/change-preview?plan_id='.$pro['id'])->assertConflict();
        $this->postJson($f[2].'/change', [
            'action' => 'change_plan', 'plan_id' => $pro['id'], 'idempotency_key' => 'unpaid-pointer',
        ])->assertConflict();
        $this->assertNull(DB::table('commercial_subscriptions')->where('id', $id)->value('next_plan_id'));
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
        $this->assertDatabaseCount('commercial_subscription_invoices', 1);
        $this->assertSame($events, DB::table('commercial_subscription_events')->count());
        $this->assertSame($ledger, DB::table('commercial_subscription_ledger')->count());

        DB::table('commercial_subscriptions')->where('id', $id)->update([
            'status' => $original->status, 'cycle_number' => $original->cycle_number,
            'period_start' => $original->period_start, 'period_end' => $original->period_end,
        ]);
        $this->pay($f);
        $this->getJson($f[2].'/change-preview?plan_id='.$pro['id'])->assertOk();
        DB::table('commercial_subscriptions')->where('id', $id)->update(['period_end' => now()->addDays(10)]);
        $events = DB::table('commercial_subscription_events')->count();
        $this->getJson($f[2].'/change-preview?plan_id='.$pro['id'])->assertConflict();
        $this->postJson($f[2].'/change', [
            'action' => 'change_plan', 'plan_id' => $pro['id'], 'idempotency_key' => 'wrong-period',
        ])->assertConflict();
        $this->assertSame($events, DB::table('commercial_subscription_events')->count());
        $this->assertNull(DB::table('commercial_subscriptions')->where('id', $id)->value('next_plan_id'));
    }

    public function test_admin_manual_payment_requires_current_owner_eligibility(): void
    {
        $f = $this->subscribe($this->plan());
        $admin = User::factory()->create(['role' => 'admin']);
        $service = app(SubscriptionService::class);
        $id = $f[1]['subscription']['id'];
        $invoice = $f[1]['invoices'][0]['id'];
        $ledger = DB::table('commercial_subscription_ledger')->count();
        $events = DB::table('commercial_subscription_events')->count();
        foreach ([['account_status' => 'suspended'], ['role' => 'customer']] as $change) {
            DB::table('users')->where('id', $f[0]->id)->update($change);
            try {
                $service->mockPay($admin, $id, $invoice, 'succeeded', 'admin-manual');
                $this->fail('Ineligible subscriber was charged.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
            DB::table('users')->where('id', $f[0]->id)->update(['account_status' => 'active', 'role' => 'vendor']);
        }
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
        $this->assertSame($ledger, DB::table('commercial_subscription_ledger')->count());
        $this->assertSame($events, DB::table('commercial_subscription_events')->count());
        $this->assertTrue($service->mockPay($admin, $id, $invoice, 'succeeded', 'admin-manual')['entitlements_active']);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
    }

    public function test_enrollment_payment_entitlements_and_replays_are_connected(): void
    {
        $p = $this->plan();
        $f = $this->subscribe($p);
        $this->assertFalse($f[1]['entitlements_active']);
        $this->assertSame(1049, $f[1]['invoices'][0]['total_minor']);
        $this->assertSame(50, $f[1]['invoices'][0]['tax_minor']);
        $paid = $this->pay($f);
        $this->assertTrue($paid['entitlements_active']);
        $this->assertTrue($paid['ledger_balanced']);
        $this->assertSame(['analytics' => true, 'staff_limit' => 5], $paid['entitlements']);
        $this->assertSame('MOCK_PROVIDER', $paid['billing_provider']);
        $this->assertFalse($paid['real_payment_processed']);
        $this->pay($f);
        $this->postJson('/subscription-test/commercial/subscriptions', ['plan_id' => $p['id'], 'idempotency_key' => 'enroll'])->assertCreated()->assertJsonPath('subscription.id', $paid['subscription']['id']);
        $this->postJson('/subscription-test/commercial/subscriptions', ['plan_id' => $p['id'], 'idempotency_key' => 'other'])->assertConflict();
        $this->postJson($f[2].'/mock-payment', ['invoice_id' => $f[1]['invoices'][0]['id'], 'outcome' => 'failed', 'idempotency_key' => 'pay'])->assertConflict();
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
        $this->assertDatabaseCount('commercial_subscription_events', 2);
    }

    public function test_payment_failure_retry_and_period_expiry_never_grant_unpaid_features(): void
    {
        $f = $this->subscribe($this->plan());
        $failed = $this->pay($f, 'fail', 'failed');
        $this->assertSame('past_due', $failed['subscription']['status']);
        $this->assertFalse($failed['entitlements_active']);
        $paid = $this->pay($f, 'retry');
        $this->travelTo(Carbon::parse($paid['subscription']['period_end'])->addSecond());
        $this->getJson($f[2])->assertOk()->assertJsonPath('entitlements_active', false);
        $renewed = $this->postJson($f[2].'/renew')->assertOk()->assertJsonCount(2, 'invoices')->assertJsonPath('subscription.status', 'past_due')->json();
        $this->postJson($f[2].'/renew')->assertOk()->assertJsonCount(2, 'invoices');
        $f[1] = $renewed;
        $this->assertTrue($this->pay($f, 'cycle-two')['entitlements_active']);
        $this->assertDatabaseCount('commercial_subscription_invoices', 2);
        $this->assertDatabaseCount('commercial_subscription_receipts', 2);
    }

    public function test_upgrades_and_downgrades_are_scheduled_with_frozen_current_cycle_prices(): void
    {
        $basic = $this->plan();
        $pro = $this->plan(['code' => 'vendor-advanced', 'price_minor' => 2999, 'entitlements' => ['staff_limit' => 20]]);
        $f = $this->subscribe($basic);
        $paid = $this->pay($f);
        $this->actingAs($f[0])->postJson($f[2].'/change', ['action' => 'change_plan', 'plan_id' => $pro['id'], 'idempotency_key' => 'upgrade'])->assertOk()->assertJsonPath('subscription.next_plan_id', $pro['id'])->assertJsonPath('entitlements.staff_limit', 5);
        $this->postJson($f[2].'/change', ['action' => 'change_plan', 'plan_id' => $basic['id'], 'idempotency_key' => 'upgrade'])->assertConflict();
        $this->travelTo(Carbon::parse($paid['subscription']['period_end'])->addSecond());
        $renewed = $this->postJson($f[2].'/renew')->assertOk()->assertJsonPath('invoices.0.subtotal_minor', 999)->assertJsonPath('invoices.1.subtotal_minor', 2999)->json();
        $f[1] = $renewed;
        $next = $this->pay($f, 'upgrade-payment');
        $this->assertSame(20, $next['entitlements']['staff_limit']);
        $this->postJson($f[2].'/change', ['action' => 'change_plan', 'plan_id' => $basic['id'], 'idempotency_key' => 'downgrade'])->assertOk()->assertJsonPath('subscription.next_plan_id', $basic['id'])->assertJsonPath('entitlements.staff_limit', 20);
    }

    public function test_due_renewal_skips_ineligible_owners_without_blocking_other_cycles_or_cancellation(): void
    {
        $plan = $this->plan();
        $suspended = $this->subscribe($plan);
        $paid = $this->pay($suspended);
        $demoted = $this->subscribe($plan);
        $this->pay($demoted);
        $eligible = $this->subscribe($plan);
        $this->pay($eligible);
        $cancelled = $this->subscribe($plan);
        $this->pay($cancelled);
        $this->postJson($cancelled[2].'/change', [
            'action' => 'cancel_at_period_end', 'idempotency_key' => 'expire-even-if-suspended',
        ])->assertOk();
        DB::table('users')->whereIn('id', [$suspended[0]->id, $cancelled[0]->id])
            ->update(['account_status' => 'suspended']);
        DB::table('users')->where('id', $demoted[0]->id)->update(['role' => 'customer']);
        $this->travelTo(Carbon::parse($paid['subscription']['period_end'])->addMinute());
        $service = app(SubscriptionService::class);
        $id = $suspended[1]['subscription']['id'];
        $before = DB::table('commercial_subscription_ledger')->count();
        $events = DB::table('commercial_subscription_events')->count();
        $held = $service->renew($id);
        $this->assertSame('ACCOUNT_INELIGIBLE', $held['renewal_hold_reason']);
        $this->assertFalse($held['entitlements_active']);
        $this->assertSame($before, DB::table('commercial_subscription_ledger')->count());
        $this->assertSame($events, DB::table('commercial_subscription_events')->count());

        $this->artisan('commercial:renew-subscriptions')
            ->expectsOutput('Processed 2 due subscriptions. Held 2 ineligible subscriptions. No payment was collected.')
            ->assertSuccessful();
        foreach ([$suspended, $demoted, $cancelled] as $f) {
            $this->assertSame(1, DB::table('commercial_subscription_invoices')
                ->where('subscription_id', $f[1]['subscription']['id'])->count());
        }
        $this->assertSame(2, DB::table('commercial_subscription_invoices')
            ->where('subscription_id', $eligible[1]['subscription']['id'])->count());
        $this->assertDatabaseHas('commercial_subscriptions', [
            'id' => $cancelled[1]['subscription']['id'], 'status' => 'cancelled',
        ]);
        DB::table('users')->where('id', $suspended[0]->id)->update(['account_status' => 'active']);
        $this->assertCount(2, $service->renew($id)['invoices']);
        $this->assertCount(2, $service->renew($id)['invoices']);
        $this->assertDatabaseCount('commercial_subscription_receipts', 4);
    }

    public function test_cancellation_resume_and_due_command_do_not_charge_or_reenable_cancelled_subscription(): void
    {
        $f = $this->subscribe($this->plan());
        $paid = $this->pay($f);
        $this->postJson($f[2].'/change', ['action' => 'cancel_at_period_end', 'idempotency_key' => 'cancel'])->assertOk()->assertJsonPath('entitlements_active', true);
        $this->postJson($f[2].'/change', ['action' => 'resume', 'idempotency_key' => 'resume'])->assertOk()->assertJsonPath('subscription.cancel_at_period_end', false);
        $this->postJson($f[2].'/change', ['action' => 'cancel_at_period_end', 'idempotency_key' => 'cancel-again'])->assertOk();
        $this->travelTo(Carbon::parse($paid['subscription']['period_end'])->addSecond());
        $this->artisan('commercial:renew-subscriptions')->assertSuccessful();
        $this->getJson($f[2])->assertOk()->assertJsonPath('subscription.status', 'cancelled')->assertJsonPath('entitlements_active', false);
        $this->postJson($f[2].'/mock-payment', ['invoice_id' => $f[1]['invoices'][0]['id'], 'outcome' => 'succeeded', 'idempotency_key' => 'new'])->assertConflict();
        $this->assertDatabaseCount('commercial_subscription_invoices', 1);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
    }

    public function test_tenant_isolation_and_audience_apply_to_every_subscription_operation(): void
    {
        $f = $this->subscribe($this->plan());
        $other = User::factory()->create(['role' => 'vendor']);
        $this->actingAs($other)->getJson('/subscription-test/commercial/subscriptions')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($f[2])->assertNotFound();
        $this->getJson($f[2].'/events')->assertNotFound();
        $this->postJson($f[2].'/renew')->assertNotFound();
        $this->postJson($f[2].'/change', [])->assertNotFound();
        $this->postJson($f[2].'/mock-payment', [])->assertNotFound();
        $this->actingAs(User::factory()->create())->postJson('/subscription-test/commercial/subscriptions', ['plan_id' => $f[1]['plan']['id'], 'idempotency_key' => 'wrong-audience'])->assertConflict();
        $this->getJson('/subscription-test/commercial/plans')->assertJsonCount(0, 'data');
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson($f[2])->assertOk();
    }

    public function test_plan_versioning_retirement_and_validation_preserve_historical_terms(): void
    {
        $p = $this->plan();
        $f = $this->subscribe($p);
        $new = $this->plan(['price_minor' => 3000]);
        $this->assertSame(2, $new['version']);
        $this->actingAs($f[0])->getJson($f[2])->assertJsonPath('invoices.0.subtotal_minor', 999);
        $this->postJson('/subscription-test/commercial/plans', [])->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->patchJson('/subscription-test/commercial/plans/'.$p['id'].'/availability', ['available' => false])->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->postJson('/subscription-test/commercial/subscriptions', ['plan_id' => $p['id'], 'idempotency_key' => 'retired'])->assertConflict();
        $this->actingAs($f[0]);
        $this->pay($f);
        $this->postJson($f[2].'/change', ['action' => 'cancel_now', 'idempotency_key' => 'cancel'])->assertOk()->assertJsonPath('entitlements_active', false);
    }

    public function test_active_flag_without_exact_paid_cycle_does_not_authorize_features_or_change(): void
    {
        $p = $this->plan();
        $target = $this->plan(['code' => 'vendor-target']);
        $f = $this->subscribe($p);
        $invoice = $f[1]['invoices'][0];
        $id = $f[1]['subscription']['id'];
        DB::table('commercial_subscriptions')->where('id', $id)->update([
            'status' => 'active', 'cycle_number' => 1,
            'period_start' => $invoice['period_start'], 'period_end' => $invoice['period_end'],
        ]);
        $this->getJson($f[2])->assertOk()->assertJsonPath('entitlements_active', false);
        $this->getJson($f[2].'/change-preview?plan_id='.$target['id'])->assertConflict();
        $this->postJson($f[2].'/change', ['action' => 'change_plan', 'plan_id' => $target['id'], 'idempotency_key' => 'unpaid-change'])->assertConflict();
        $this->postJson($f[2].'/change', ['action' => 'cancel_at_period_end', 'idempotency_key' => 'unpaid-end'])->assertConflict();
        $this->assertDatabaseCount('commercial_subscription_events', 1);
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
        DB::table('commercial_subscription_receipts')->insert([
            'invoice_id' => $invoice['id'], 'provider_reference' => 'synthetic-wrong-denomination',
            'amount_minor' => $invoice['total_minor'], 'currency' => 'USD',
            'evidence' => 'MOCK_PROVIDER', 'created_at' => now(),
        ]);
        $this->getJson($f[2])->assertConflict();
        $this->getJson($f[2].'/change-preview?plan_id='.$target['id'])->assertConflict();
        $this->assertDatabaseCount('commercial_subscription_events', 1);
    }

    public function test_unposted_receipt_cannot_authorize_paid_marketing_entitlements(): void
    {
        $p = $this->plan(['entitlements' => ['campaign_slots' => 2, 'campaign_units' => 5]]);
        $target = $this->plan(['code' => 'marketing-target']);
        $f = $this->subscribe($p);
        $invoice = $f[1]['invoices'][0];
        DB::table('commercial_subscriptions')->where('id', $f[1]['subscription']['id'])->update([
            'status' => 'active', 'cycle_number' => 1,
            'period_start' => $invoice['period_start'], 'period_end' => $invoice['period_end'],
        ]);
        // Exact denomination and amount alone are insufficient. Preserve
        // existing immutable guards and insert only synthetic source evidence.
        DB::table('commercial_subscription_receipts')->insert([
            'invoice_id' => $invoice['id'], 'provider_reference' => 'synthetic-unposted-receipt',
            'amount_minor' => $invoice['total_minor'], 'currency' => $invoice['currency'],
            'evidence' => 'MOCK_PROVIDER', 'created_at' => now(),
        ]);
        $ledgerCount = DB::table('commercial_subscription_ledger')->count();
        $this->getJson($f[2])->assertConflict();
        $this->getJson($f[2].'/change-preview?plan_id='.$target['id'])->assertConflict();
        $this->postJson($f[2].'/change', [
            'action' => 'change_plan', 'plan_id' => $target['id'], 'idempotency_key' => 'unposted-change',
        ])->assertConflict();
        $this->assertDatabaseCount('commercial_subscription_events', 1);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
        $this->assertDatabaseCount('commercial_subscription_ledger', $ledgerCount);
    }

    public function test_unexpected_invoice_journal_cannot_authorize_paid_cycle(): void
    {
        $p = $this->plan();
        $target = $this->plan(['code' => 'invoice-journal-target']);
        $f = $this->subscribe($p);
        $this->pay($f);
        $invoice = $f[1]['invoices'][0];
        // Append two unrelated accounts under the invoice kind. They are
        // distinct from the original invoice accounts, so the unique journal
        // constraint and immutability triggers remain fully enforced.
        DB::table('commercial_subscription_ledger')->insert([
            ['invoice_id' => $invoice['id'], 'kind' => 'invoice', 'account' => 'cash:mock_subscription',
                'debit_minor' => 1, 'credit_minor' => 0, 'created_at' => now()],
            ['invoice_id' => $invoice['id'], 'kind' => 'invoice', 'account' => 'cash:stripe_test_subscription',
                'debit_minor' => 0, 'credit_minor' => 1, 'created_at' => now()],
        ]);
        $journalCount = DB::table('commercial_subscription_ledger')->count();
        $this->getJson($f[2])->assertConflict();
        $this->getJson($f[2].'/change-preview?plan_id='.$target['id'])->assertConflict();
        $this->postJson($f[2].'/change', [
            'action' => 'change_plan', 'plan_id' => $target['id'], 'idempotency_key' => 'invalid-invoice-change',
        ])->assertConflict();
        $this->assertDatabaseCount('commercial_subscription_events', 2);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
        $this->assertDatabaseCount('commercial_subscription_ledger', $journalCount);
    }

    public function test_free_and_zero_tax_invoice_journals_preserve_paid_entitlements(): void
    {
        foreach ([0, 999] as $price) {
            $f = $this->subscribe($this->plan(['price_minor' => $price, 'tax_bps' => 0]));
            $paid = $this->pay($f);
            $this->assertTrue($paid['entitlements_active']);
            $this->assertTrue($paid['ledger_balanced']);
            $this->assertSame($price, $paid['invoices'][0]['total_minor']);
        }
    }

    public function test_paid_cycle_amount_boundary_does_not_coerce_inexact_financial_sources(): void
    {
        $exact = new \ReflectionMethod(SubscriptionPaidCycle::class, 'exactMinor');
        foreach ([0, 1049, '1049', '9007199254740991'] as $valid) {
            $this->assertSame((int) $valid, $exact->invoke(null, $valid));
        }
        foreach ([1049.0, 1049.5, true, false, null, -1, '-1', '1049.0', '1e3', ' 1049', '01049', '9007199254740992'] as $invalid) {
            try {
                $exact->invoke(null, $invalid);
                $this->fail('Inexact paid-cycle amount was accepted.');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        }
    }

    public function test_fractional_sqlite_receipt_cannot_grant_paid_cycle_authority(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite can store fractional values in integer-affinity columns; PostgreSQL uses typed integers.');
        }
        $p = $this->plan();
        $target = $this->plan(['code' => 'vendor-fractional-target']);
        $f = $this->subscribe($p);
        $invoice = $f[1]['invoices'][0];
        $id = $f[1]['subscription']['id'];
        DB::table('commercial_subscriptions')->where('id', $id)->update([
            'status' => 'active', 'cycle_number' => 1,
            'period_start' => $invoice['period_start'], 'period_end' => $invoice['period_end'],
        ]);
        // Insert a synthetic invalid receipt once; never disable immutable history guards.
        DB::table('commercial_subscription_receipts')->insert([
            'invoice_id' => $invoice['id'], 'provider_reference' => 'synthetic-fractional-receipt',
            'amount_minor' => $invoice['total_minor'] + 0.5, 'currency' => $invoice['currency'],
            'evidence' => 'MOCK_PROVIDER', 'created_at' => now(),
        ]);
        $receipt = DB::table('commercial_subscription_receipts')->where('invoice_id', $invoice['id'])->first();
        $this->assertSame($invoice['total_minor'] + 0.5, (float) $receipt->amount_minor);
        $journalCount = DB::table('commercial_subscription_ledger')->count();
        $this->getJson($f[2])->assertConflict();
        $this->getJson($f[2].'/change-preview?plan_id='.$target['id'])->assertConflict();
        $this->postJson($f[2].'/change', ['action' => 'change_plan', 'plan_id' => $target['id'], 'idempotency_key' => 'fractional-change'])->assertConflict();
        $this->postJson($f[2].'/change', ['action' => 'cancel_at_period_end', 'idempotency_key' => 'fractional-end'])->assertConflict();
        $this->assertDatabaseCount('commercial_subscription_events', 1);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
        $this->assertDatabaseCount('commercial_subscription_ledger', $journalCount);
    }

    public function test_retirement_blocks_new_changes_but_preserves_already_committed_next_cycle(): void
    {
        $basic = $this->plan();
        $target = $this->plan(['code' => 'vendor-next', 'price_minor' => 2000]);
        $f = $this->subscribe($basic);
        $paid = $this->pay($f);
        $payload = ['action' => 'change_plan', 'plan_id' => $target['id'], 'idempotency_key' => 'committed-change'];
        $this->postJson($f[2].'/change', $payload)->assertOk();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->patchJson('/subscription-test/commercial/plans/'.$target['id'].'/availability', ['available' => false])->assertOk();
        $this->actingAs($f[0])->postJson($f[2].'/change', $payload)->assertOk()->assertJsonPath('subscription.next_plan_id', $target['id']);
        $this->postJson($f[2].'/change', array_replace($payload, ['idempotency_key' => 'new-after-retirement']))->assertConflict();
        $this->travelTo(Carbon::parse($paid['subscription']['period_end'])->addSecond());
        $this->postJson($f[2].'/renew')->assertOk()->assertJsonPath('invoices.1.plan_id', $target['id'])
            ->assertJsonPath('invoices.1.subtotal_minor', 2000)->assertJsonPath('entitlements_active', false);
        $this->assertDatabaseCount('commercial_subscription_invoices', 2);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
    }

    public function test_database_guards_invoice_receipt_plan_and_event_immutability(): void
    {
        $f = $this->subscribe($this->plan());
        $this->pay($f);
        foreach (['commercial_plan_versions', 'commercial_subscription_invoices', 'commercial_subscription_receipts', 'commercial_subscription_events', 'commercial_subscription_ledger'] as $table) {
            try {
                DB::transaction(fn () => DB::table($table)->delete());
                $this->fail('Immutable records were deleted');
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
        }
    }

    public function test_yearly_billing_leap_day_and_production_mock_guard(): void
    {
        $this->travelTo(Carbon::parse('2028-02-29 12:00:00'));
        $f = $this->subscribe($this->plan(['interval' => 'year']));
        $this->assertStringStartsWith('2029-02-28', $f[1]['invoices'][0]['period_end']);
        $this->app->detectEnvironment(fn () => 'production');
        try {
            app(SubscriptionService::class)->mockPay($f[0], $f[1]['subscription']['id'], $f[1]['invoices'][0]['id'], 'succeeded', 'prod');
            $this->fail('Production mock charge accepted');
        } catch (HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
    }

    public function test_month_end_anniversary_is_restored_after_short_months(): void
    {
        $this->travelTo(Carbon::parse('2027-01-31 12:00:00'));
        $f = $this->subscribe($this->plan());
        $this->assertStringStartsWith('2027-02-28', $f[1]['invoices'][0]['period_end']);
        $this->pay($f);
        $this->travelTo(Carbon::parse('2027-02-28 12:00:01'));
        $next = $this->postJson($f[2].'/renew')->assertOk()->json();
        $this->assertStringStartsWith('2027-03-31', $next['invoices'][1]['period_end']);
    }

    public function test_paginated_plan_subscription_and_private_event_reads_enforce_exact_pages_after_authority(): void
    {
        $p = $this->plan();
        $f = $this->subscribe($p);
        $id = $f[1]['subscription']['id'];
        $base = '/subscription-test/commercial';
        $this->actingAs($f[0]);

        foreach ([
            $base.'/plans',
            $base.'/subscriptions',
            $base.'/subscriptions/'.$id.'/events',
        ] as $url) {
            $this->getJson($url.'?page=1')->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('current_page', 1);
            $this->getJson($url.'?page=10000')->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('current_page', 10000)
                ->assertJsonCount(0, 'data');
            foreach (['0', '-1', 'abc', '100001', '1e5'] as $bad) {
                $this->getJson($url.'?page='.urlencode($bad))
                    ->assertUnprocessable();
            }
        }

        $other = User::factory()->create(['role' => 'vendor']);
        $this->actingAs($other)
            ->getJson($base.'/subscriptions/'.$id.'/events?page=0')
            ->assertNotFound();
        $this->assertDatabaseCount('commercial_subscriptions', 1);
        $this->assertDatabaseCount('commercial_subscription_events', 1);
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
    }

    public function test_subscription_financial_sources_are_exact_before_summary_and_mobile_display(): void
    {
        $minor = new \ReflectionMethod(SubscriptionService::class, 'exactMinor');
        $sum = new \ReflectionMethod(SubscriptionService::class, 'checkedSum');
        $add = new \ReflectionMethod(SubscriptionService::class, 'checkedAdd');
        $max = 9_007_199_254_740_991;

        $this->assertSame($max, $minor->invoke(null, (string) $max));
        $this->assertSame(0, $minor->invoke(null, '0'));
        $this->assertSame($max, $add->invoke(null, $max - 5, 5));
        $this->assertSame(0, $add->invoke(null, $max, -$max, true));
        $this->assertSame($max, $sum->invoke(null, [
            (object) ['amount_minor' => '4503599627370495'],
            (object) ['amount_minor' => 4_503_599_627_370_496],
        ], 'amount_minor'));

        foreach ([true, false, 100.0, -100.0, '-1', '1.5', '1e3',
            '9007199254740992', 'non-money'] as $bad) {
            try {
                $minor->invoke(null, $bad);
                $this->fail('Unsafe subscription source was rounded into minor units.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
        foreach ([
            [(object) ['amount_minor' => 4_503_599_627_370_496],
                (object) ['amount_minor' => 4_503_599_627_370_496]],
            [(object) ['amount_minor' => true]],
            [(object) ['amount_minor' => -1]],
        ] as $unsafe) {
            try {
                $sum->invoke(null, $unsafe, 'amount_minor');
                $this->fail('Unsafe subscription aggregate was accepted.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }

        $f = $this->subscribe($this->plan());
        $before = DB::table('commercial_subscription_ledger')->count();
        $response = $this->actingAs($f[0])->getJson($f[2])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $response->assertJsonPath('ledger_balanced', true)
            ->assertJsonPath('refunded_minor', 0)
            ->assertJsonPath('net_collected_minor', 0)
            ->assertJsonPath('invoices.0.total_minor', 1049);
        $this->assertSame($before, DB::table('commercial_subscription_ledger')->count());
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
        $this->assertDatabaseCount('subscription_credits', 0);
    }

    public function test_exact_plan_amounts_reject_invalid_tax_and_unsafe_total_before_billing(): void
    {
        $method = new \ReflectionMethod(SubscriptionService::class, 'planAmounts');
        $max = 9_007_199_254_740_991;
        $this->assertSame([999, 50, 1049], $method->invoke(null, (object) ['price_minor' => 999, 'tax_bps' => 500]));
        $this->assertSame([$max, 0, $max], $method->invoke(null, (object) ['price_minor' => $max, 'tax_bps' => 0]));
        $this->assertSame([4_000_000_000_000_000, 2_000_000_000_000_000, 6_000_000_000_000_000],
            $method->invoke(null, (object) ['price_minor' => 4_000_000_000_000_000, 'tax_bps' => 5000]));
        foreach ([[$max, 1], [1, 10001], [1, 1.5], [' 1', 0], ['+1', 0], ['01', 0]] as [$price, $bps]) {
            try {
                $method->invoke(null, (object) ['price_minor' => $price, 'tax_bps' => $bps]);
                $this->fail('Invalid published plan amount was accepted.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
        $this->assertDatabaseCount('commercial_subscription_ledger', 0);
        $this->assertDatabaseCount('commercial_subscription_invoices', 0);
    }

    public function test_pending_summary_reads_one_receipt_and_credit_population(): void
    {
        $f = $this->subscribe($this->plan());
        DB::enableQueryLog();
        try {
            $this->actingAs($f[0])->getJson($f[2])->assertOk()
                ->assertJsonPath('refunded_minor', 0)->assertJsonPath('net_collected_minor', 0)
                ->assertJsonCount(0, 'receipts')->assertJsonCount(0, 'credits');
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        foreach (['commercial_subscription_receipts', 'subscription_credits'] as $table) {
            $reads = array_filter($queries, fn ($query) => str_contains($query, $table));
            $this->assertCount(1, $reads, 'Historical summary must reuse '.$table.' source population.');
        }
    }

    public function test_pending_summary_rejects_exact_receipt_without_payment_posting(): void
    {
        $f = $this->subscribe($this->plan());
        $invoice = $f[1]['invoices'][0];
        DB::table('commercial_subscription_receipts')->insert([
            'invoice_id' => $invoice['id'], 'provider_reference' => 'imported-unposted-pending-receipt',
            'amount_minor' => $invoice['total_minor'], 'currency' => $invoice['currency'],
            'evidence' => 'MOCK_PROVIDER', 'created_at' => now(),
        ]);
        $before = DB::table('commercial_subscription_ledger')->count();
        $this->actingAs($f[0])->getJson($f[2])->assertConflict();
        $this->assertSame($before, DB::table('commercial_subscription_ledger')->count());
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
    }

    public function test_imported_receipt_with_wrong_currency_cannot_be_displayed_as_collected(): void
    {
        $f = $this->subscribe($this->plan());
        $invoice = $f[1]['invoices'][0];
        DB::table('commercial_subscription_receipts')->insert([
            'invoice_id' => $invoice['id'], 'provider_reference' => 'imported-mismatched-receipt',
            'amount_minor' => $invoice['total_minor'], 'currency' => 'USD',
            'evidence' => 'MOCK_PROVIDER', 'created_at' => now(),
        ]);
        $before = DB::table('commercial_subscription_ledger')->count();
        $this->actingAs($f[0])->getJson($f[2])->assertConflict();
        $this->assertSame($before, DB::table('commercial_subscription_ledger')->count());
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
    }

    public function test_invoice_ledger_rejects_unsafe_minor_units_before_any_partial_journal_post(): void
    {
        $ledger = new \ReflectionMethod(SubscriptionService::class, 'ledger');
        $service = app(SubscriptionService::class);
        $before = DB::table('commercial_subscription_ledger')->count();
        $max = 9_007_199_254_740_991;
        $unsafe = [
            [['cash:mock_subscription', 100.0, 0],
                ['subscription_receivable', 0, 100]],
            [['cash:mock_subscription', true, 0],
                ['subscription_receivable', 0, 1]],
            [['cash:mock_subscription', -1, 0],
                ['subscription_receivable', 0, -1]],
            [['cash:mock_subscription', $max, 0],
                ['cash:mock_subscription', 1, 0],
                ['subscription_receivable', 0, $max],
                ['subscription_receivable', 0, 1]],
        ];

        foreach ($unsafe as $entries) {
            try {
                $ledger->invoke($service, 1, 'test-invalid', $entries);
                $this->fail('Inexact ledger was accepted or partially posted.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
            $this->assertSame($before,
                DB::table('commercial_subscription_ledger')->count());
        }

        $f = $this->subscribe($this->plan());
        $posted = DB::table('commercial_subscription_ledger')->count();
        $this->actingAs($f[0])->postJson($f[2].'/mock-payment', [
            'invoice_id' => $f[1]['invoices'][0]['id'],
            'outcome' => 'succeeded',
            'idempotency_key' => 'test-exact-posting',
        ])->assertOk()->assertJsonPath('ledger_balanced', true)
            ->assertJsonPath('net_collected_minor', 1049);
        $this->assertSame($posted + 2,
            DB::table('commercial_subscription_ledger')->count());
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
    }

    public function test_subscription_operation_receipts_bind_immutable_event_after_later_lifecycle_change(): void
    {
        $f = $this->subscribe($this->plan());
        $id = $f[1]['subscription']['id'];
        $owner = $f[0]->id;
        $enrollment = $f[1]['operation_receipt'];
        $this->assertSame('enroll', $enrollment['action']);
        $this->assertSame($f[1]['plan']['id'], $enrollment['plan_id']);
        $this->assertSame(hash('sha256', "subscription-operation-v1:{$owner}:{$id}:{$enrollment['event_id']}:enroll:{$enrollment['plan_id']}:enroll"), $enrollment['request_receipt']);
        $this->pay($f);
        $payload = ['action' => 'cancel_at_period_end', 'idempotency_key' => 'receipt-cancel'];
        $first = $this->postJson($f[2].'/change', $payload)->assertOk()
            ->assertJsonPath('subscription.cancel_at_period_end', true)
            ->assertJsonPath('operation_receipt.actor_id', $owner)
            ->assertJsonPath('operation_receipt.subscription_id', $id)
            ->assertJsonPath('operation_receipt.action', 'cancel_at_period_end')
            ->assertJsonPath('operation_receipt.plan_id', null)
            ->assertJsonMissingPath('operation_receipt.request_key')
            ->assertJsonMissingPath('operation_receipt.fingerprint')
            ->json('operation_receipt');
        $this->assertSame(hash('sha256', "subscription-operation-v1:{$owner}:{$id}:{$first['event_id']}:cancel_at_period_end:0:receipt-cancel"), $first['request_receipt']);
        $this->postJson($f[2].'/change', ['action' => 'resume', 'idempotency_key' => 'receipt-resume'])
            ->assertOk()->assertJsonPath('operation_receipt.action', 'resume');
        $this->postJson($f[2].'/change', $payload)->assertOk()
            ->assertJsonPath('subscription.cancel_at_period_end', false)
            ->assertJsonPath('operation_receipt', $first);
        $this->postJson($f[2].'/change', ['action' => 'resume', 'idempotency_key' => 'receipt-cancel'])->assertConflict();
        $this->getJson($f[2])->assertOk()->assertJsonMissingPath('operation_receipt');
        $this->assertDatabaseCount('commercial_subscription_events', 4);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->postJson($f[2].'/change', $payload)->assertNotFound();
    }

    public function test_native_renewal_check_is_bound_to_reviewed_cycle_and_never_captures_payment(): void
    {
        $f = $this->subscribe($this->plan());
        $paid = $this->pay($f);
        $id = $paid['subscription']['id'];
        $path = $f[2].'/renew';
        $this->postJson($path, ['expected_cycle_number' => 1])->assertOk()->assertJsonCount(1, 'invoices');
        $this->postJson($path, ['expected_cycle_number' => 2])->assertConflict();
        $this->postJson($path, ['expected_cycle_number' => 0])->assertUnprocessable();
        $this->travelTo(Carbon::parse($paid['subscription']['period_end'])->addSecond());
        $renewed = $this->postJson($path, ['expected_cycle_number' => 1])->assertOk()
            ->assertJsonPath('subscription.cycle_number', 1)->assertJsonCount(2, 'invoices')
            ->assertJsonPath('real_payment_processed', false)->json();
        $this->postJson($path, ['expected_cycle_number' => 1])->assertOk()->assertJsonCount(2, 'invoices');
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
        $this->assertDatabaseCount('commercial_subscription_invoices', 2);
        $f[1] = $renewed;
        $this->pay($f, 'native-cycle-two');
        $this->postJson($path, ['expected_cycle_number' => 1])->assertConflict();
        $this->postJson($path, ['expected_cycle_number' => 2])->assertOk()->assertJsonCount(2, 'invoices');
        $this->assertDatabaseCount('commercial_subscription_receipts', 2);
        $this->assertDatabaseCount('commercial_subscription_invoices', 2);
        $this->assertDatabaseHas('commercial_subscriptions', ['id' => $id, 'cycle_number' => 2]);
        $this->actingAs(User::factory()->create(['role' => 'vendor']))
            ->postJson($path, ['expected_cycle_number' => 0])->assertNotFound();
    }
}
