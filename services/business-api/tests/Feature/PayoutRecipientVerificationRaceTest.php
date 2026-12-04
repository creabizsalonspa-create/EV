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

        foreach (['vendor', 'consent'] as $change) {
            Http::fake(function ($request) use ($vendor, $change) {
                if (str_ends_with($request->url(), '/accounts/acct_Payout')) {
                    return Http::response(['id' => 'acct_Payout', 'object' => 'account',
                        'type' => 'custom', 'payouts_enabled' => true, 'details_submitted' => true,
                        'metadata' => ['creabiz_vendor_id' => (string) $vendor]]);
                }
                if ($change === 'vendor') {
                    DB::table('users')->where('id', $vendor)->update(['account_status' => 'suspended']);
                } else {
                    config(['payouts.consent_version' => 'changed-during-verification']);
                }

                return Http::response(['id' => 'ba_Payout', 'object' => 'bank_account',
                    'currency' => 'aed', 'status' => 'verified']);
            });
            try {
                $service->verify($id, $admin);
                $this->fail('Stale provider verification activated the recipient.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
            $this->assertDatabaseHas('commercial_payout_accounts', [
                'id' => $id, 'status' => 'pending_verification', 'verified_by' => null,
            ]);
            $this->assertDatabaseCount('commercial_payout_events', $before);
            DB::table('users')->where('id', $vendor)->update(['account_status' => 'active']);
            config(['payouts.consent_version' => $originalConsent]);
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $this->assertDatabaseCount('commercial_payouts', 0);
        $this->assertDatabaseCount('commercial_payout_attempts', 0);
    }
}
