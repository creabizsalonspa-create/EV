<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\SubscriptionCollections;
use App\Services\Commercial\SubscriptionGateway;
use App\Services\Commercial\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SubscriptionCollectionSourceScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_without_matching_invoice_denomination_cannot_complete_collection(): void
    {
        config(['payments.provider' => 'mock']);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create();
        $subscriptions = app(SubscriptionService::class);
        $plan = $subscriptions->publish($admin, [
            'code' => 'receipt-denomination', 'name' => 'Receipt reconciliation plan', 'audience' => 'customer',
            'currency' => 'AED', 'minor_units' => 2, 'price_minor' => 1000,
            'tax_bps' => 500, 'interval' => 'month', 'entitlements' => '{}',
        ]);
        $summary = $subscriptions->subscribe($owner, $plan->id, 'receipt-owner');
        $invoice = $summary['invoices']->first();
        $job = DB::table('subscription_collections')->insertGetId([
            'invoice_id' => $invoice->id, 'subscription_id' => $summary['subscription']->id,
            'user_id' => $owner->id, 'state' => 'queued', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_subscription_receipts')->insert([
            'invoice_id' => $invoice->id, 'provider_reference' => 'synthetic-imported-receipt',
            'amount_minor' => $invoice->total_minor, 'currency' => 'USD',
            'evidence' => 'MOCK_PROVIDER', 'created_at' => now(),
        ]);
        $ledger = DB::table('commercial_subscription_ledger')->count();

        app(SubscriptionCollections::class)->collect($invoice->id);

        $this->assertDatabaseHas('subscription_collections', [
            'id' => $job, 'state' => 'recovery_required',
            'failure_code' => 'receipt_source_mismatch', 'lease' => null,
        ]);
        $this->assertDatabaseCount('commercial_subscription_ledger', $ledger);
        $this->assertDatabaseCount('commercial_subscription_receipts', 1);
        $this->assertDatabaseCount('subscription_gateway_operations', 0);

        // An already flagged receipt must not consume the bounded reconciliation
        // slot ahead of an independent valid payment.
        $otherOwner = User::factory()->create();
        $other = $subscriptions->subscribe($otherOwner, $plan->id, 'second-receipt-owner');
        $otherInvoice = $other['invoices']->first()->id;
        $otherJob = DB::table('subscription_collections')->insertGetId([
            'invoice_id' => $otherInvoice, 'subscription_id' => $other['subscription']->id,
            'user_id' => $otherOwner->id, 'state' => 'queued', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $subscriptions->mockPay($otherOwner, $other['subscription']->id, $otherInvoice, 'succeeded', 'second-receipt-payment');
        config(['payments.provider' => 'stripe_test', 'payments.collection_enabled' => true]);

        app(SubscriptionCollections::class)->scan(1);

        $this->assertDatabaseHas('subscription_collections', ['id' => $otherJob, 'state' => 'collected']);
        $this->assertDatabaseHas('subscription_collections', ['id' => $job, 'state' => 'recovery_required']);
        Http::assertNothingSent();
    }

    public function test_collection_worker_cannot_cancel_a_manual_checkout_for_the_same_invoice(): void
    {
        config(['payments.provider' => 'mock']);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create();
        $subscriptions = app(SubscriptionService::class);
        $plan = $subscriptions->publish($admin, [
            'code' => 'manual-source', 'name' => 'Manual checkout plan', 'audience' => 'customer',
            'currency' => 'AED', 'minor_units' => 2, 'price_minor' => 1000,
            'tax_bps' => 500, 'interval' => 'month', 'entitlements' => json_encode(['priority_support' => true]),
        ]);
        $summary = $subscriptions->subscribe($owner, $plan->id, 'manual-owner');
        $subscription = $summary['subscription']->id;
        $invoice = $summary['invoices']->first()->id;
        $checkout = app(SubscriptionGateway::class)->checkout($owner, $subscription, $invoice, 'manual-checkout');
        $this->assertNull($checkout->mandate_id);
        $job = DB::table('subscription_collections')->insertGetId([
            'invoice_id' => $invoice, 'subscription_id' => $subscription,
            'user_id' => $owner->id, 'checkout_id' => $checkout->id,
            'state' => 'queued', 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(SubscriptionCollections::class)->collect($invoice);

        $this->assertDatabaseHas('subscription_collections', [
            'id' => $job, 'state' => 'recovery_required', 'failure_code' => 'source_scope_mismatch',
            'checkout_id' => $checkout->id, 'lease' => null,
        ]);
        $this->assertDatabaseHas('subscription_gateway_checkouts', [
            'id' => $checkout->id, 'status' => 'pending',
        ]);
        $this->assertDatabaseCount('subscription_gateway_operations', 0);
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
        Http::assertNothingSent();
    }

    public function test_imported_collection_job_cannot_reconcile_or_cancel_another_customers_checkout(): void
    {
        config(['payments.provider' => 'mock']);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        $subscriptions = app(SubscriptionService::class);
        $plan = $subscriptions->publish($admin, [
            'code' => 'collection-source', 'name' => 'Source test plan', 'audience' => 'customer',
            'currency' => 'AED', 'minor_units' => 2, 'price_minor' => 1000,
            'tax_bps' => 500, 'interval' => 'month', 'entitlements' => json_encode(['premium_reports' => true]),
        ]);
        $first = $subscriptions->subscribe($owner, $plan->id, 'source-owner');
        $second = $subscriptions->subscribe($foreign, $plan->id, 'source-foreign');
        $invoice = $first['invoices']->first();
        $checkout = app(SubscriptionGateway::class)->checkout(
            $foreign, $second['subscription']->id, $second['invoices']->first()->id, 'foreign-checkout'
        );
        $job = DB::table('subscription_collections')->insertGetId([
            'invoice_id' => $invoice->id, 'subscription_id' => $first['subscription']->id,
            'user_id' => $owner->id, 'checkout_id' => $checkout->id,
            'state' => 'queued', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ledgerBefore = DB::table('commercial_subscription_ledger')->count();
        $eventsBefore = DB::table('recurring_payment_events')->count();

        app(SubscriptionCollections::class)->collect($invoice->id);

        $this->assertDatabaseHas('subscription_collections', [
            'id' => $job, 'checkout_id' => $checkout->id, 'state' => 'recovery_required',
            'failure_code' => 'source_scope_mismatch', 'lease' => null,
        ]);
        $this->assertDatabaseHas('subscription_gateway_checkouts', [
            'id' => $checkout->id, 'status' => 'pending', 'user_id' => $foreign->id,
        ]);
        $this->assertDatabaseCount('subscription_gateway_operations', 0);
        $this->assertDatabaseCount('commercial_subscription_receipts', 0);
        $this->assertDatabaseCount('commercial_subscription_ledger', $ledgerBefore);
        $this->assertDatabaseCount('recurring_payment_events', $eventsBefore);
        Http::assertNothingSent();
    }
}
