<?php

namespace Tests\Feature;

use App\Models\ChargingSession;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Services\Commercial\Payments\GatewayService;
use App\Services\Commercial\Payments\PaymentRecovery;
use App\Services\Commercial\Payments\StripeSandboxProvider;
use App\Services\Commercial\SubscriptionGateway;
use App\Services\Commercial\SubscriptionService;
use App\Services\Finance\FinanceService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PaymentRecoveryTest extends TestCase
{
    private bool $disposableDatabasePrepared = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freshDisposableDatabase();
        $this->disposableDatabasePrepared = true;
        config(['payments.provider' => 'stripe_test', 'payments.stripe_test_secret' => 'sk_test_recoverycontract', 'payments.stripe_test_webhook_secret' => 'whsec_'.str_repeat('r', 40)]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->disposableDatabasePrepared) {
                // Forward rebuild avoids unrelated rollback-only migration defects
                // and leaves shared PostgreSQL clean for later transaction suites.
                $this->freshDisposableDatabase();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function freshDisposableDatabase(): void
    {
        $driver = DB::getDriverName();
        $database = DB::connection()->getDatabaseName();
        $this->assertTrue(app()->environment('testing') && (($driver === 'sqlite' && $database === ':memory:') || ($driver === 'pgsql' && preg_match('/_(review|test|testing)$/D', $database))), 'Recovery tests require an isolated in-memory SQLite or explicitly disposable PostgreSQL testing database.');
        $this->assertSame(0, DB::transactionLevel(), 'Durability tests must not run inside ambient test transactions.');
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    private function fixture(bool $captured = false, string $providerReference = 'pi_recovery'): array
    {
        $vendor = User::factory()->create(['role' => 'vendor']);
        $user = User::factory()->create();
        $station = Station::create(['vendor_id' => $vendor->id, 'name' => 'Recovery test simulator', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55, 'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50]);
        $reservation = Reservation::create(['user_id' => $user->id, 'station_id' => $station->id, 'starts_at' => now(), 'status' => 'confirmed', 'idempotency_key' => 'recovery-fixture']);
        $session = ChargingSession::create(['reservation_id' => $reservation->id, 'status' => 'stopped', 'energy_wh' => 1000, 'rate_minor_per_kwh' => 100, 'currency' => 'AED', 'total_minor' => 100, 'stopped_at' => now()]);
        $invoice = app(FinanceService::class)->issue($session, $user->id);
        $checkout = app(GatewayService::class)->checkout($invoice, $user->id, 100, 'recovery-fixture');
        DB::table('gateway_checkouts')->where('id', $checkout->id)->update(['provider_reference' => $providerReference, 'status' => $captured ? 'captured' : 'authorized', 'authorization_expires_at' => now()->addDays(3)]);
        if ($captured) {
            app(FinanceService::class)->pay($invoice, $user->id, 100, 'explicit-recovery-test-fixture');
        }

        return [$user, $invoice, DB::table('gateway_checkouts')->find($checkout->id)];
    }

    private function failure(callable $action, int $status, string $message = ''): void
    {
        try {
            $action();
            $this->fail('Expected payment operation rejection.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
            if ($message !== '') {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_durable_intent_survives_provider_success_followed_by_business_transaction_rollback(): void
    {
        [$user, , $checkout] = $this->fixture();
        Http::fake(['*' => Http::response(['id' => 'pi_recovery', 'livemode' => false, 'status' => 'succeeded', 'amount_received' => 100, 'payment_intent' => ['id' => 'pi_recovery', 'client_secret' => 'nested_must_not_persist'], 'client_secret' => 'must_not_persist', 'payment_method' => 'pm_must_not_persist'])]);
        try {
            app(PaymentRecovery::class)->run('charging', $checkout, $user->id, 'capture', 'before-rollback', ['capture', 100, null, ''], fn () => DB::transaction(function () use ($checkout) {
                (new StripeSandboxProvider)->capture('pi_recovery', 100, 'caller-key');
                DB::table('gateway_checkouts')->where('id', $checkout->id)->update(['status' => 'captured']);
                throw new \RuntimeException('Deliberate business rollback after provider response.');
            }));
            $this->fail('Business rollback was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Deliberate business rollback after provider response.', $e->getMessage());
        }
        $intent = DB::table('payment_recovery_intents')->sole();
        $this->assertSame('uncertain', $intent->status);
        $this->assertSame('authorized', DB::table('gateway_checkouts')->find($checkout->id)->status);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertSame('pi_recovery', json_decode($intent->observation, true)['id']);
        $this->assertStringNotContainsString('must_not_persist', $intent->observation);
        $this->assertDatabaseHas('payment_recovery_events', ['intent_id' => $intent->id, 'status' => 'uncertain']);
    }

    public function test_timeout_retry_with_changed_client_key_preserves_provider_key_and_posts_one_capture(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        $keys = [];
        Http::fake(function ($request) use (&$keys) {
            $keys[] = $request->header('Idempotency-Key')[0];
            if (count($keys) === 1) {
                throw new ConnectionException('Controlled timeout, no external request.');
            }

            return Http::response(['id' => 'pi_recovery', 'livemode' => false, 'status' => 'succeeded', 'amount_received' => 100]);
        });
        $gateway = app(GatewayService::class);
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'original-client-key'), 503);
        $this->assertSame('uncertain', DB::table('payment_recovery_intents')->sole()->status);
        $gateway->operate($checkout->id, $user->id, 'capture', 'new-client-key');
        $gateway->operate($checkout->id, $user->id, 'capture', 'another-client-key');
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
        $intent = DB::table('payment_recovery_intents')->sole();
        $this->assertSame(hash('sha256', 'creabiz-test:recovery:'.$intent->id), $keys[0]);
        $this->assertSame('completed', $intent->status);
        $this->assertSame(2, $intent->attempts);
        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertTrue(app(FinanceService::class)->summary($invoice)['ledger_balanced']);
    }

    public function test_uncertain_refund_rejects_changed_payload_or_replacement_key_without_another_provider_request(): void
    {
        [$user, $invoice, $checkout] = $this->fixture(true);
        Http::fake(['*' => Http::failedConnection()]);
        $gateway = app(GatewayService::class);
        // Provider refund recovery must be initiated by the invoice Vendor
        // (or Admin), never by the Customer who paid the charge.
        $reviewer = $invoice->vendor_id;
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'refund', 'customer-forbidden', 50, null, 'Original'), 404);
        $this->failure(fn () => $gateway->operate($checkout->id, $reviewer, 'refund', 'refund-original', 50, null, 'Original'), 503);
        $this->failure(fn () => $gateway->operate($checkout->id, $reviewer, 'refund', 'refund-original', 51, null, 'Original'), 409, 'payload');
        $this->failure(fn () => $gateway->operate($checkout->id, $reviewer, 'refund', 'refund-replacement', 50, null, 'Original'), 409, 'unresolved');
        $this->assertDatabaseCount('payment_recovery_intents', 1);
        $this->assertDatabaseCount('finance_refunds', 0);
        Http::assertSentCount(1);
    }

    public function test_unexpired_crash_lease_blocks_retry_and_expired_lease_reuses_same_recovery_identity(): void
    {
        [$user, , $checkout] = $this->fixture();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('Controlled timeout.');
            }

            return Http::response(['id' => 'pi_recovery', 'livemode' => false, 'status' => 'succeeded', 'amount_received' => 100]);
        });
        $gateway = app(GatewayService::class);
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'first'), 503);
        $intent = DB::table('payment_recovery_intents')->sole();
        DB::table('payment_recovery_intents')->where('id', $intent->id)->update(['status' => 'executing', 'lease' => 'synthetic-crashed-worker-lease', 'lease_until' => now()->addMinutes(2)]);
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'second'), 409, 'executing');
        $this->assertSame(1, $calls);
        DB::table('payment_recovery_intents')->where('id', $intent->id)->update(['lease_until' => now()->subSecond()]);
        $gateway->operate($checkout->id, $user->id, 'capture', 'third');
        $this->assertSame(2, $calls);
        $this->assertSame($intent->id, DB::table('payment_recovery_intents')->sole()->id);
        $this->assertDatabaseCount('finance_payments', 1);
    }

    public function test_expired_provider_retry_window_and_scan_never_send_another_mutation(): void
    {
        [$user, , $checkout] = $this->fixture();
        Http::fake(['*' => Http::failedConnection()]);
        $gateway = app(GatewayService::class);
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'first'), 503);
        $this->travel(24)->hours();
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'changed-client-key'), 409, 'retry window');
        $this->assertSame(1, app(PaymentRecovery::class)->scan());
        $this->assertSame('needs_review', DB::table('payment_recovery_intents')->sole()->status);
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'another-key'), 409, 'retry window');
        $this->assertDatabaseCount('finance_payments', 0);
        Http::assertSentCount(1);
    }

    public function test_direct_capture_retry_cannot_complete_an_orphan_operation(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        Http::fake(['*' => Http::failedConnection()]);
        $gateway = app(GatewayService::class);
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'lost-capture'), 503);
        DB::table('gateway_checkouts')->where('id', $checkout->id)->update(['status' => 'captured']);
        DB::table('gateway_operations')->insert([
            'checkout_id' => $checkout->id, 'kind' => 'capture',
            'request_key' => hash('sha256', 'direct-orphan-capture'),
            'fingerprint' => hash('sha256', 'direct-orphan-capture'),
            'amount_minor' => 100, 'provider_reference' => 'pi_recovery:capture',
            'payment_id' => null, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'retry-capture'), 409);
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $checkout->id, 'status' => 'uncertain']);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_journals', $before);
        Http::assertSentCount(1);
    }

    public function test_direct_test_provider_fractional_capture_never_posts_a_receipt(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        Http::fake(['*' => Http::response(['id' => 'pi_recovery', 'livemode' => false,
            'status' => 'succeeded', 'amount_received' => 100.5])]);
        $before = DB::table('finance_journals')->count();
        $this->failure(fn () => app(GatewayService::class)->operate($checkout->id, $user->id, 'capture', 'fractional-capture'), 409);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $checkout->id, 'status' => 'uncertain']);
        Http::assertSentCount(1);
    }

    public function test_local_capture_operation_without_linked_receipt_cannot_release_recovery_hold(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        Http::fake(['*' => Http::failedConnection()]);
        $this->failure(fn () => app(GatewayService::class)->operate($checkout->id, $user->id, 'capture', 'lost-capture'), 503);
        $intent = DB::table('payment_recovery_intents')->sole();
        // A contradictory imported operation is not a committed financial post.
        DB::table('gateway_checkouts')->where('id', $checkout->id)->update(['status' => 'captured']);
        DB::table('gateway_operations')->insert([
            'checkout_id' => $checkout->id, 'kind' => 'capture',
            'request_key' => hash('sha256', 'orphan-recovery-operation'),
            'fingerprint' => hash('sha256', 'orphan-recovery-operation'),
            'amount_minor' => 100, 'provider_reference' => 'synthetic-orphan-capture',
            'payment_id' => null, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        $this->assertSame(1, app(PaymentRecovery::class)->scan());
        $this->assertDatabaseHas('payment_recovery_intents', ['id' => $intent->id, 'status' => 'needs_review']);
        $this->assertDatabaseMissing('payment_recovery_events', ['intent_id' => $intent->id, 'status' => 'completed']);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_journals', $before);
        Http::assertSentCount(1);
    }

    public function test_local_capture_recovery_distinguishes_reconciled_posting_from_unlinked_journal(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        [$other, $damagedInvoice, $damagedCheckout] = $this->fixture(providerReference: 'pi_damagedRecovery');
        Http::fake(['*' => Http::failedConnection()]);
        $gateway = app(GatewayService::class);
        foreach ([[$user, $invoice, $checkout], [$other, $damagedInvoice, $damagedCheckout]] as [$owner, $source, $paymentCheckout]) {
            $this->failure(fn () => $gateway->operate($paymentCheckout->id, $owner->id, 'capture', 'lost-local-capture'), 503);
            $receipt = app(FinanceService::class)->pay($source, $owner->id, 100, 'local-post-'.$source->id);
            DB::table('gateway_checkouts')->where('id', $paymentCheckout->id)->update(['status' => 'captured']);
            DB::table('gateway_operations')->insert([
                'checkout_id' => $paymentCheckout->id, 'kind' => 'capture',
                'request_key' => hash('sha256', 'local-capture-'.$source->id),
                'fingerprint' => hash('sha256', 'local-capture-'.$source->id),
                'amount_minor' => 100, 'provider_reference' => $paymentCheckout->provider_reference.':capture',
                'payment_id' => $receipt->id, 'created_at' => now(),
            ]);
        }
        // Append corrupt imported evidence without bypassing immutable guards.
        DB::table('finance_journals')->insert([
            'invoice_id' => $damagedInvoice->id, 'kind' => 'payment',
            'idempotency_key' => 'unlinked-local-recovery-journal',
            'fingerprint' => hash('sha256', 'unlinked-local-recovery-journal'),
            'currency' => 'AED', 'amount_minor' => 25, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        $this->assertSame(2, app(PaymentRecovery::class)->scan(2));
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $checkout->id, 'status' => 'completed']);
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $damagedCheckout->id, 'status' => 'needs_review']);
        $this->assertSame(1, app(PaymentRecovery::class)->scan(2));
        $this->assertDatabaseCount('finance_payments', 2);
        $this->assertDatabaseCount('finance_journals', $before);
        Http::assertSentCount(2);
    }

    public function test_local_capture_cannot_reuse_a_valid_posting_from_another_provider_identity(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        Http::fake(['*' => Http::failedConnection()]);
        $this->failure(fn () => app(GatewayService::class)->operate($checkout->id, $user->id, 'capture', 'lost-capture'), 503);
        $intent = DB::table('payment_recovery_intents')->sole();
        $payment = app(FinanceService::class)->pay($invoice, $user->id, 100, 'synthetic-import-payment');
        DB::table('gateway_checkouts')->where('id', $checkout->id)->update(['status' => 'captured']);
        DB::table('gateway_operations')->insert([
            'checkout_id' => $checkout->id, 'kind' => 'capture',
            'request_key' => hash('sha256', 'foreign-provider-capture'),
            'fingerprint' => hash('sha256', 'foreign-provider-capture'),
            'amount_minor' => 100, 'provider_reference' => 'pi_foreign:capture',
            'payment_id' => $payment->id, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        $this->assertSame(1, app(PaymentRecovery::class)->scan());
        $this->assertDatabaseHas('payment_recovery_intents', ['id' => $intent->id, 'status' => 'needs_review']);
        $this->assertDatabaseMissing('payment_recovery_events', ['intent_id' => $intent->id, 'status' => 'completed']);
        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertDatabaseCount('finance_journals', $before);
        Http::assertSentCount(1);
    }

    public function test_subscription_capture_recovery_requires_exact_provider_and_ledger_evidence(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $admin = User::factory()->create(['role' => 'admin']);
        $subscriptions = app(SubscriptionService::class);
        $gateway = app(SubscriptionGateway::class);
        $plan = $subscriptions->publish($admin, [
            'code' => 'capture-recovery', 'name' => 'Recovery test plan', 'audience' => 'customer',
            'currency' => 'AED', 'minor_units' => 2, 'price_minor' => 1000, 'tax_bps' => 0,
            'interval' => 'month', 'entitlements' => '{}',
        ]);
        $expected = [];
        foreach (['Exact', 'Foreign', 'MissingLedger'] as $sample) {
            $owner = User::factory()->create();
            $subscription = $subscriptions->subscribe($owner, $plan->id, 'enroll');
            $subscriptionId = $subscription['subscription']->id;
            $invoice = $subscription['invoices']->first();
            $checkout = $gateway->checkout($owner, $subscriptionId, $invoice->id, 'checkout');
            $reference = 'pi_'.$sample;
            DB::table('subscription_gateway_checkouts')->where('id', $checkout->id)->update([
                'status' => 'authorized', 'provider_reference' => $reference, 'authorization_expires_at' => now()->addHour(),
            ]);
            $this->failure(fn () => $gateway->operate($owner, $checkout->id, 'capture', 'capture', null), 503);
            $operationReference = ($sample === 'Foreign' ? 'pi_otherIntent' : $reference).':capture';
            $receipt = $sample === 'MissingLedger'
                ? DB::table('commercial_subscription_receipts')->insertGetId([
                    'invoice_id' => $invoice->id, 'provider_reference' => $operationReference,
                    'amount_minor' => 1000, 'currency' => 'AED', 'evidence' => 'STRIPE_TEST_CONTRACT',
                    'created_at' => now(),
                ])
                : $subscriptions->recordProviderReceipt($subscriptionId, $invoice->id, $operationReference, 1000, 'AED', 'STRIPE_TEST_CONTRACT', null)->id;
            DB::table('subscription_gateway_checkouts')->where('id', $checkout->id)->update(['status' => 'captured']);
            DB::table('subscription_gateway_operations')->insert([
                'checkout_id' => $checkout->id, 'kind' => 'capture',
                'request_key' => hash('sha256', $operationReference), 'fingerprint' => hash('sha256', $operationReference),
                'provider_operation_reference' => $operationReference, 'amount_minor' => 1000,
                'receipt_id' => $receipt, 'created_at' => now(),
            ]);
            $expected[$checkout->id] = $sample === 'Exact' ? 'completed' : 'needs_review';
        }

        $this->assertSame(3, app(PaymentRecovery::class)->scan(3));
        foreach ($expected as $checkoutId => $status) {
            $this->assertDatabaseHas('payment_recovery_intents', [
                'scope' => 'subscription', 'checkout_id' => $checkoutId, 'status' => $status,
            ]);
        }
        $this->assertDatabaseCount('commercial_subscription_receipts', 3);
        $this->assertSame(4, DB::table('commercial_subscription_ledger')->where('kind', 'payment')->count());
        Http::assertSentCount(3);
    }

    public function test_subscription_capture_webhook_only_completes_reconciled_integer_evidence(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $admin = User::factory()->create(['role' => 'admin']);
        $subscriptions = app(SubscriptionService::class);
        $gateway = app(SubscriptionGateway::class);
        $plan = $subscriptions->publish($admin, [
            'code' => 'webhook-recovery', 'name' => 'Recovery webhook plan', 'audience' => 'customer',
            'currency' => 'AED', 'minor_units' => 2, 'price_minor' => 1000, 'tax_bps' => 0,
            'interval' => 'month', 'entitlements' => '{}',
        ]);
        foreach (['Orphan', 'Valid'] as $sample) {
            $owner = User::factory()->create();
            $subscription = $subscriptions->subscribe($owner, $plan->id, 'enroll');
            $i = $subscription['invoices']->first();
            $checkout = $gateway->checkout($owner, $subscription['subscription']->id, $i->id, 'checkout');
            $reference = 'pi_webhook'.$sample;
            DB::table('subscription_gateway_checkouts')->where('id', $checkout->id)->update([
                'status' => 'authorized', 'provider_reference' => $reference, 'authorization_expires_at' => now()->addHour(),
            ]);
            $this->failure(fn () => $gateway->operate($owner, $checkout->id, 'capture', 'capture', null), 503);
            if ($sample === 'Orphan') {
                DB::table('commercial_subscription_receipts')->insert([
                    'invoice_id' => $i->id, 'provider_reference' => $reference.':capture', 'amount_minor' => 1000,
                    'currency' => 'AED', 'evidence' => 'STRIPE_TEST_CONTRACT', 'created_at' => now(),
                ]);
            }
            $webhook = function (int|float $amount, int|float $received) use ($gateway, $reference, $sample): array {
                $raw = json_encode(['id' => 'evt_subscription'.$sample, 'type' => 'payment_intent.succeeded',
                    'livemode' => false, 'data' => ['object' => ['id' => $reference,
                        'status' => 'succeeded', 'livemode' => false, 'amount' => $amount,
                        'amount_received' => $received, 'currency' => 'aed']]], JSON_THROW_ON_ERROR);
                $timestamp = time();
                $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$raw, 'whsec_'.str_repeat('r', 40));

                return $gateway->stripeWebhook($raw, $signature);
            };
            $this->failure(fn () => $webhook(1000.5, 1000), 409);
            $this->failure(fn () => $webhook(1000, 1000.5), 409);
            if ($sample === 'Orphan') {
                $this->failure(fn () => $webhook(1000, 1000), 409);
                DB::table('subscription_gateway_checkouts')->where('id', $checkout->id)->update(['status' => 'captured']);
                $this->failure(fn () => $gateway->operate($owner, $checkout->id, 'capture', 'retry', null), 409);
            } else {
                $this->assertTrue($webhook(1000, 1000)['accepted']);
                $this->assertTrue($webhook(1000, 1000)['duplicate']);
            }
            $this->assertDatabaseHas('payment_recovery_intents', [
                'scope' => 'subscription', 'checkout_id' => $checkout->id,
                'status' => $sample === 'Orphan' ? 'uncertain' : 'completed',
            ]);
        }
        $this->assertDatabaseCount('subscription_gateway_webhooks', 1);
        $this->assertDatabaseCount('commercial_subscription_receipts', 2);
        $this->assertSame(2, DB::table('commercial_subscription_ledger')->where('kind', 'payment')->count());
        Http::assertSentCount(2);
    }

    public function test_bounded_scheduled_recovery_reaches_newer_intents_after_a_failed_provider_read(): void
    {
        [$first, , $firstCheckout] = $this->fixture();
        [$second, , $secondCheckout] = $this->fixture(providerReference: 'pi_recoverySecond');
        Http::fake(['*' => Http::failedConnection()]);
        $gateway = app(GatewayService::class);
        $this->failure(fn () => $gateway->operate($firstCheckout->id, $first->id, 'capture', 'first'), 503);
        $this->failure(fn () => $gateway->operate($secondCheckout->id, $second->id, 'capture', 'second'), 503);

        $this->artisan('commercial:reconcile-payments', ['--limit' => 1, '--provider' => true])->assertFailed();
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $firstCheckout->id, 'status' => 'needs_review']);
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $secondCheckout->id, 'status' => 'uncertain']);
        $this->travel(1)->minutes();
        $this->artisan('commercial:reconcile-payments', ['--limit' => 1, '--provider' => true])->assertFailed();
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $secondCheckout->id, 'status' => 'needs_review']);

        $reads = Http::recorded(fn ($request) => $request->method() === 'GET')
            ->map(fn ($entry) => parse_url($entry[0]->url(), PHP_URL_PATH))->values()->all();
        $this->assertSame(['/v1/payment_intents/pi_recovery', '/v1/payment_intents/pi_recoverySecond'], $reads);
        $this->assertCount(2, Http::recorded(fn ($request) => $request->method() === 'POST'));
        $this->assertDatabaseCount('finance_payments', 0);
        $this->actingAs($first)->getJson('/api/commercial/payment-recovery')->assertOk()
            ->assertJsonMissingPath('data.0.last_local_scan_at')
            ->assertJsonMissingPath('data.0.last_provider_scan_at');
    }

    public function test_damaged_refund_observation_does_not_starve_other_local_recovery(): void
    {
        [, $invoice, $refundCheckout] = $this->fixture(true);
        [$customer, , $captureCheckout] = $this->fixture(providerReference: 'pi_recoverySecond');
        Http::fake(['*' => Http::failedConnection()]);
        $gateway = app(GatewayService::class);
        $this->failure(fn () => $gateway->operate($refundCheckout->id, $invoice->vendor_id, 'refund', 'damaged-refund', 50, null, 'Original'), 503);
        $this->failure(fn () => $gateway->operate($captureCheckout->id, $customer->id, 'capture', 'later-capture'), 503);
        $damaged = str_repeat('[', 20).'"re_synthetic"'.str_repeat(']', 20);
        DB::table('payment_recovery_intents')->where('checkout_id', $refundCheckout->id)->update(['observation' => $damaged]);

        $this->assertSame(2, app(PaymentRecovery::class)->scan(2));
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $refundCheckout->id, 'status' => 'needs_review']);
        $this->assertDatabaseHas('payment_recovery_intents', ['checkout_id' => $captureCheckout->id, 'status' => 'needs_review']);
        $this->assertDatabaseCount('finance_refunds', 0);
        $this->assertDatabaseCount('finance_payments', 1);
        Http::assertSentCount(2);
    }

    public function test_authenticated_replay_does_not_release_orphan_capture_or_fractional_provider_amount(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        Http::fake(['*' => Http::failedConnection()]);
        $gateway = app(GatewayService::class);
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'orphan-webhook'), 503);
        DB::table('gateway_checkouts')->where('id', $checkout->id)->update(['status' => 'captured']);
        DB::table('gateway_operations')->insert([
            'checkout_id' => $checkout->id, 'kind' => 'capture',
            'request_key' => hash('sha256', 'orphan-webhook-operation'),
            'fingerprint' => hash('sha256', 'orphan-webhook-operation'),
            'amount_minor' => 100, 'provider_reference' => 'pi_recovery:capture',
            'payment_id' => null, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        foreach ([[100.5, 100], [100, 100.5], [100, 100]] as [$amount, $received]) {
            $event = ['id' => 'evt_orphan_replay', 'type' => 'payment_intent.succeeded',
                'livemode' => false, 'data' => ['object' => ['id' => 'pi_recovery',
                    'status' => 'succeeded', 'livemode' => false, 'amount' => $amount,
                    'amount_received' => $received, 'currency' => 'aed']]];
            $raw = json_encode($event, JSON_THROW_ON_ERROR);
            $timestamp = time();
            $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$raw, 'whsec_'.str_repeat('r', 40));
            $this->failure(fn () => $gateway->stripeWebhook($raw, $signature), 409);
        }
        $this->assertDatabaseCount('gateway_webhook_events', 0);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseMissing('payment_recovery_intents', ['status' => 'completed']);
        Http::assertSentCount(1);
    }

    public function test_authenticated_capture_webhook_completes_uncertain_recovery_only_with_committed_ledger(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        Http::fake(['*' => Http::failedConnection()]);
        $gateway = app(GatewayService::class);
        $this->failure(fn () => $gateway->operate($checkout->id, $user->id, 'capture', 'lost-capture'), 503);
        $this->assertDatabaseCount('finance_payments', 0);
        DB::table('payment_recovery_intents')->update(['observation' => str_repeat('[', 20).'"damaged"'.str_repeat(']', 20)]);
        $event = ['id' => 'evt_recovery_final', 'type' => 'payment_intent.succeeded', 'livemode' => false, 'data' => ['object' => ['id' => 'pi_recovery', 'status' => 'succeeded', 'livemode' => false, 'amount' => 100, 'amount_received' => 100, 'currency' => 'aed']]];
        $raw = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$raw, 'whsec_'.str_repeat('r', 40));
        try {
            DB::transaction(function () use ($gateway, $raw, $signature) {
                $gateway->stripeWebhook($raw, $signature);
                throw new \RuntimeException('Rollback webhook ledger and recovery completion together.');
            });
            $this->fail('Expected controlled webhook rollback.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Rollback webhook ledger and recovery completion together.', $e->getMessage());
        }
        $this->assertSame('uncertain', DB::table('payment_recovery_intents')->sole()->status);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('gateway_webhook_events', 0);
        $gateway->stripeWebhook($raw, $signature);
        $gateway->stripeWebhook($raw, $signature);
        $this->assertSame('completed', DB::table('payment_recovery_intents')->sole()->status);
        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertDatabaseCount('gateway_webhook_events', 1);
        $this->assertTrue(app(FinanceService::class)->summary($invoice)['ledger_balanced']);
        $gateway->operate($checkout->id, $user->id, 'capture', 'client-retry-after-webhook');
        Http::assertSentCount(1);
    }

    public function test_recovery_http_is_tenant_scoped_hides_private_evidence_and_reconciles_by_get_only(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        $methods = [];
        Http::fake(function ($request) use (&$methods) {
            $methods[] = $request->method();
            if ($request->method() === 'POST') {
                throw new ConnectionException('Controlled capture timeout.');
            }

            return Http::response(['id' => 'pi_recovery', 'livemode' => false, 'status' => 'succeeded', 'amount' => 100, 'amount_received' => 100, 'currency' => 'aed']);
        });
        $this->failure(fn () => app(GatewayService::class)->operate($checkout->id, $user->id, 'capture', 'private-recovery'), 503);
        $intent = DB::table('payment_recovery_intents')->sole();
        DB::table('payment_recovery_intents')->where('id', $intent->id)->update(['observation' => json_encode(['private_sentinel' => 'must_not_expose'])]);
        $base = '/api/commercial/payment-recovery';
        $this->actingAs($user)->getJson($base)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.identity')->assertJsonMissingPath('data.0.fingerprint')
            ->assertJsonMissingPath('data.0.lease')->assertJsonMissingPath('data.0.observation');
        $this->getJson($base.'/'.$intent->id.'/events')->assertOk();
        foreach (['customer', 'vendor'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->getJson($base)->assertOk()->assertJsonCount(0, 'data');
            $this->getJson($base.'/'.$intent->id.'/events')->assertNotFound();
            $this->postJson($base.'/'.$intent->id.'/reconcile')->assertNotFound();
        }
        $this->actingAs(User::findOrFail($invoice->vendor_id))->getJson($base)->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson($base)->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($user)->postJson($base.'/'.$intent->id.'/reconcile')->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonMissingPath('observation')->assertJsonMissingPath('lease');
        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertSame(['POST', 'GET'], $methods, 'Reconciliation must add only one GET after the original timed-out mutation.');
        // Laravel records completed fakes, not the callback that threw the timeout.
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->url() === 'https://api.stripe.com/v1/payment_intents/pi_recovery');
    }

    public function test_revoked_customer_vendor_and_admin_cannot_read_or_reconcile_private_intents(): void
    {
        [$user, $invoice, $checkout] = $this->fixture();
        Http::fake(['*' => Http::failedConnection()]);
        $this->failure(fn () => app(GatewayService::class)->operate(
            $checkout->id, $user->id, 'capture', 'revoked-recovery-guard'
        ), 503);
        $intent = DB::table('payment_recovery_intents')->sole();
        $base = '/api/commercial/payment-recovery';
        $admin = User::factory()->create(['role' => 'admin']);
        $readers = [$user, User::findOrFail($invoice->vendor_id), $admin];
        $before = DB::table('payment_recovery_events')->count();

        foreach ($readers as $reader) {
            $record = DB::table('users')->where('id', $reader->id)
                ->first(['role', 'account_status', 'auth_epoch', 'password']);
            $original = [
                'role' => $record->role,
                'account_status' => $record->account_status,
                'auth_epoch' => $record->auth_epoch,
                'password' => $record->password,
            ];
            $this->actingAs($reader);
            $this->getJson($base)->assertOk()->assertJsonCount(1, 'data');

            foreach ([
                ['role' => $record->role === 'vendor' ? 'customer' : 'vendor'],
                ['account_status' => 'suspended'],
                ['auth_epoch' => (int) $record->auth_epoch + 1],
                ['password' => Hash::make('rotated-private-recovery-session')],
            ] as $change) {
                DB::table('users')->where('id', $reader->id)->update($change);
                $this->getJson($base)->assertConflict();
                $this->getJson($base.'/'.$intent->id.'/events')->assertConflict();
                $this->postJson($base.'/'.$intent->id.'/reconcile')->assertConflict();
                DB::table('users')->where('id', $reader->id)->update($original);
            }
        }
        $this->assertSame($before, DB::table('payment_recovery_events')->count());
        $this->assertSame('uncertain',
            DB::table('payment_recovery_intents')->where('id', $intent->id)->value('status'));
        $this->assertDatabaseCount('finance_payments', 0);
    }

    public function test_read_only_reconciliation_rejects_another_payment_identity_even_when_amount_and_currency_match(): void
    {
        [$user, , $checkout] = $this->fixture();
        Http::fake(function ($request) {
            if ($request->method() === 'POST') {
                throw new ConnectionException('Controlled capture timeout.');
            }

            return Http::response(['id' => 'pi_anothercheckout', 'livemode' => false, 'status' => 'succeeded', 'amount' => 100, 'amount_received' => 100, 'currency' => 'aed']);
        });
        $this->failure(fn () => app(GatewayService::class)->operate($checkout->id, $user->id, 'capture', 'mismatched-provider-identity'), 503);
        $intent = DB::table('payment_recovery_intents')->sole();
        $this->failure(fn () => app(PaymentRecovery::class)->reconcileProvider($intent->id), 409);
        $this->assertSame('uncertain', DB::table('payment_recovery_intents')->sole()->status);
        $this->assertSame('pi_recovery', DB::table('gateway_checkouts')->find($checkout->id)->provider_reference);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('gateway_webhook_events', 0);
    }

    public function test_uncertain_capture_holds_other_authorized_checkouts_and_replacement_checkout_on_same_invoice(): void
    {
        [$user, $invoice, $first] = $this->fixture();
        $gateway = app(GatewayService::class);
        $second = $gateway->checkout($invoice, $user->id, 100, 'second-existing-checkout');
        DB::table('gateway_checkouts')->where('id', $second->id)->update(['provider_reference' => 'pi_secondary', 'status' => 'authorized', 'authorization_expires_at' => now()->addHour()]);
        Http::fake(['*' => Http::failedConnection()]);
        $this->failure(fn () => $gateway->operate($first->id, $user->id, 'capture', 'uncertain-first-capture'), 503);
        $this->failure(fn () => $gateway->operate($second->id, $user->id, 'capture', 'second-capture-key'), 409, 'holds this invoice');
        $this->failure(fn () => $gateway->checkout($invoice, $user->id, 100, 'replacement-after-timeout'), 409, 'prior provider outcome');
        $this->assertDatabaseCount('gateway_checkouts', 2);
        $this->assertDatabaseCount('payment_recovery_intents', 1);
        $this->assertSame('uncertain', DB::table('payment_recovery_intents')->sole()->status);
        $this->assertDatabaseCount('finance_payments', 0);
        Http::assertSentCount(1);
    }

    public function test_malformed_capture_response_cannot_redirect_reconciliation_to_another_payment(): void
    {
        [$user, , $checkout] = $this->fixture();
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = [$request->method(), $request->url()];
            if ($request->method() === 'POST') {
                return Http::response(['id' => 'pi_other', 'livemode' => false, 'status' => 'succeeded', 'amount' => 100, 'amount_received' => 100, 'currency' => 'aed']);
            }
            if ($request->url() === 'https://api.stripe.com/v1/payment_intents/pi_recovery') {
                return Http::response(['id' => 'pi_recovery', 'livemode' => false, 'status' => 'requires_capture', 'amount' => 100, 'amount_received' => 0, 'amount_capturable' => 100, 'currency' => 'aed']);
            }

            return Http::response(['id' => 'pi_other', 'livemode' => false, 'status' => 'succeeded', 'amount' => 100, 'amount_received' => 100, 'currency' => 'aed']);
        });
        $this->failure(fn () => app(GatewayService::class)->operate($checkout->id, $user->id, 'capture', 'wrong-response-identity'), 409);
        $intent = DB::table('payment_recovery_intents')->sole();
        $this->assertSame('uncertain', $intent->status);
        $this->failure(fn () => app(PaymentRecovery::class)->reconcileProvider($intent->id), 409);
        $this->assertSame([
            ['POST', 'https://api.stripe.com/v1/payment_intents/pi_recovery/capture'],
            ['GET', 'https://api.stripe.com/v1/payment_intents/pi_recovery'],
        ], $requests, 'Malformed observations must not override the authoritative checkout identity.');
        Http::assertNotSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/payment_intents/pi_other');
        $this->assertSame('uncertain', DB::table('payment_recovery_intents')->sole()->status);
        $this->assertSame('pi_recovery', DB::table('gateway_checkouts')->find($checkout->id)->provider_reference);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('gateway_webhook_events', 0);
    }

    public function test_recovery_provider_read_rejects_fractional_amount_and_incomplete_refund_listing(): void
    {
        [, , $checkout] = $this->fixture(true);
        $provider = new StripeSandboxProvider;
        $damaged = str_repeat('[', 20).'"damaged"'.str_repeat(']', 20);
        $capture = (object) ['id' => 999, 'kind' => 'capture', 'observation' => $damaged,
            'amount_minor' => 100, 'currency' => 'AED'];
        $refund = (object) ['id' => 999, 'kind' => 'refund', 'observation' => $damaged,
            'amount_minor' => 25, 'currency' => 'AED'];
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/payment_intents/')) {
                return Http::response(['id' => 'pi_recovery', 'livemode' => false,
                    'status' => 'succeeded', 'amount' => 100.5, 'currency' => 'aed']);
            }

            return Http::response(['livemode' => false, 'has_more' => true, 'data' => [[
                'id' => 're_candidate', 'livemode' => false, 'status' => 'succeeded',
                'amount' => 25, 'currency' => 'aed', 'payment_intent' => 'pi_recovery',
                'metadata' => ['creabiz_recovery' => '999'],
            ]]]);
        });
        $this->failure(fn () => $provider->recoveryEvidence($capture, $checkout), 409);
        $this->failure(fn () => $provider->recoveryEvidence($refund, $checkout), 409);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_refund_recovery_rejects_malformed_metadata_without_coercing_provider_identity(): void
    {
        [, , $checkout] = $this->fixture(true);
        $intent = (object) ['id' => 1, 'kind' => 'refund', 'observation' => null,
            'amount_minor' => 25, 'currency' => 'AED'];
        Http::fake(['*' => Http::response(['has_more' => false, 'data' => [[
            'id' => 're_candidate', 'livemode' => false, 'status' => 'succeeded',
            'amount' => 25, 'currency' => 'aed', 'payment_intent' => 'pi_recovery',
            'metadata' => ['creabiz_recovery' => true],
        ]]])]);
        $this->failure(fn () => (new StripeSandboxProvider)->recoveryEvidence($intent, $checkout), 409);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_local_cancellation_receipt_cannot_release_hold_before_checkout_is_cancelled(): void
    {
        [$user, , $checkout] = $this->fixture();
        Http::fake(['*' => Http::failedConnection()]);
        $this->failure(fn () => app(GatewayService::class)->operate($checkout->id, $user->id, 'cancel', 'lost-cancel'), 503);
        $intent = DB::table('payment_recovery_intents')->sole();
        DB::table('gateway_operations')->insert([
            'checkout_id' => $checkout->id, 'kind' => 'cancel',
            'request_key' => hash('sha256', 'imported-cancellation'),
            'fingerprint' => hash('sha256', 'imported-cancellation'),
            'amount_minor' => $intent->amount_minor, 'provider_reference' => 'imported-cancellation',
            'created_at' => now(),
        ]);
        $recovery = app(PaymentRecovery::class);
        $recovery->scan(1);
        $this->assertDatabaseHas('payment_recovery_intents', ['id' => $intent->id, 'status' => 'needs_review']);
        $this->assertDatabaseHas('gateway_checkouts', ['id' => $checkout->id, 'status' => 'authorized']);
        $this->assertDatabaseCount('finance_payments', 0);
        Http::assertSentCount(1);
    }

    public function test_refund_lookup_requires_its_own_recovery_metadata_even_on_same_capture(): void
    {
        [$owner,$invoice,$checkout] = $this->fixture(true);
        $intent = (object) ['id' => 999, 'kind' => 'refund', 'observation' => json_encode(['id' => 're_wrong']), 'amount_minor' => 25, 'currency' => 'AED'];
        Http::fake(['api.stripe.com/v1/refunds/re_wrong' => Http::response(['id' => 're_wrong', 'livemode' => false, 'status' => 'succeeded', 'amount' => 25, 'currency' => 'aed', 'payment_intent' => 'pi_recovery', 'metadata' => ['creabiz_recovery' => '998']])]);
        try {
            (new StripeSandboxProvider)->recoveryEvidence($intent, $checkout);
            $this->fail('Another refund request was accepted.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        Http::assertSentCount(1);
        $this->assertDatabaseCount('finance_refunds', 0);
    }
}
