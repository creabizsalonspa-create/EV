<?php

namespace Tests\Feature;

use App\Services\Commercial\Payouts\PayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PayoutRecipientVerificationRaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_recipient_verification_rechecks_current_vendor_and_consent_after_provider_read(): void
    {
        config(['payouts.enabled' => true, 'payments.stripe_test_secret' => 'sk_test_contractonly']);
        Http::preventStrayRequests();
        $f = (require base_path('tests/Fixtures/vendor-payout.php'))('stripe_test');
        $service = app(PayoutService::class);
        $id = $f['account']->id;
        $vendor = $f['vendor']->id;
        $admin = $f['maker']->id;
        $originalConsent = config('payouts.consent_version');
        $before = DB::table('commercial_payout_events')->count();

        DB::table('users')->where('id', $vendor)->update(['account_status' => 'suspended']);
        try {
            $service->verify($id, $admin);
            $this->fail('Inactive vendor recipient verification was accepted.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        Http::assertNothingSent();
        DB::table('users')->where('id', $vendor)->update(['account_status' => 'active']);

        // Register one stub. Repeated Http::fake calls merge Laravel
        // callbacks and could accidentally exercise the first case twice.
        $change = null;
        $bankReads = 0;
        Http::fake(function ($request) use ($service, $id, $vendor, &$change, &$bankReads) {
            $this->assertSame('GET', $request->method());
            if (str_ends_with($request->url(), '/accounts/acct_Payout')) {
                return Http::response(['id' => 'acct_Payout', 'object' => 'account',
                    'type' => 'custom', 'payouts_enabled' => true, 'details_submitted' => true,
                    'metadata' => ['creabiz_vendor_id' => (string) $vendor]]);
            }
            $this->assertStringEndsWith('/accounts/acct_Payout/external_accounts/ba_Payout', $request->url());
            $bankReads++;
            if ($change === 'vendor') {
                DB::table('users')->where('id', $vendor)->update(['account_status' => 'suspended']);
            } elseif ($change === 'consent') {
                config(['payouts.consent_version' => 'changed-during-verification']);
            } elseif ($change === 'revocation') {
                $service->revoke($id, $vendor);
            }

            return Http::response(['id' => 'ba_Payout', 'object' => 'bank_account',
                'currency' => 'aed', 'status' => 'verified']);
        });

        foreach (['vendor', 'consent'] as $case) {
            $change = $case;
            $readsBefore = $bankReads;
            try {
                $service->verify($id, $admin);
                $this->fail('Stale provider verification activated the recipient.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
            $this->assertSame($readsBefore + 1, $bankReads);
            if ($case === 'vendor') {
                $this->assertDatabaseHas('users', ['id' => $vendor, 'account_status' => 'suspended']);
                $this->assertSame($originalConsent, config('payouts.consent_version'));
            } else {
                $this->assertDatabaseHas('users', ['id' => $vendor, 'account_status' => 'active']);
                $this->assertSame('changed-during-verification', config('payouts.consent_version'));
            }
            $this->assertDatabaseHas('commercial_payout_accounts', [
                'id' => $id, 'status' => 'pending_verification', 'verified_by' => null,
            ]);
            $this->assertDatabaseCount('commercial_payout_events', $before);
            DB::table('users')->where('id', $vendor)->update(['account_status' => 'active']);
            config(['payouts.consent_version' => $originalConsent]);
        }
        $change = null;
        $this->assertSame('active', $service->verify($id, $admin)->status);
        $this->assertSame(3, $bankReads);
        $this->assertDatabaseHas('commercial_payout_accounts', [
            'id' => $id, 'status' => 'active', 'verified_by' => $admin,
        ]);
        $this->assertDatabaseCount('commercial_payout_events', $before + 1);
        $change = 'revocation';
        try {
            $service->verify($id, $admin);
            $this->fail('Verification accepted an account revoked during the provider read.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertDatabaseHas('commercial_payout_accounts', ['id' => $id, 'status' => 'revoked']);
        $this->assertDatabaseCount('commercial_payout_events', $before + 2);
        Http::assertSentCount(8);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $this->assertDatabaseCount('commercial_payouts', 0);
        $this->assertDatabaseCount('commercial_payout_attempts', 0);
    }
}
