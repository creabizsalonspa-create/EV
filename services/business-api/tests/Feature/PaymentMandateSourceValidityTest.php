<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\PaymentMandates;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PaymentMandateSourceValidityTest extends TestCase
{
    use RefreshDatabase;

    public function test_retry_cannot_lease_an_enrollment_before_consent_is_effective(): void
    {
        Http::preventStrayRequests();
        $this->freezeTime();
        config(['payments.provider' => 'stripe_test', 'payments.hosted_return_url' => 'https://example.test/return']);
        $user = User::factory()->create(['role' => 'customer'])->refresh();
        $version = config('payments.mandate_consent_version');
        $key = 'future-consent';
        $account = DB::table('payment_customer_accounts')->insertGetId([
            'user_id' => $user->id, 'reference' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('payment_enrollments')->insertGetId([
            'account_id' => $account, 'user_id' => $user->id, 'reference' => (string) Str::uuid(),
            'request_key' => hash('sha256', $user->id.':'.$key), 'consent_version' => $version,
            'consented_at' => now()->addMinute(), 'consent_expires_at' => now()->addDay(),
            'expires_at' => now()->addMinutes(30), 'status' => 'prepared',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            app(PaymentMandates::class)->begin($user, $key, $version);
            $this->fail('A future consent cannot authorize a retry.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertStringContainsString('Enrollment expired', $exception->getMessage());
        }
        $this->assertDatabaseHas('payment_enrollments', ['id' => $id, 'status' => 'prepared', 'lease' => null]);
        $this->assertDatabaseCount('payment_mandates', 0);
        Http::assertNothingSent();
    }

    public function test_malformed_imported_consent_and_expiry_cannot_authorize_off_session_use(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-04 04:00:00', 'UTC'));
        $service = app(PaymentMandates::class);
        $valid = [
            'status' => 'active', 'detach_status' => 'not_requested',
            'consent_version' => config('payments.mandate_consent_version'),
            'consented_at' => '2026-12-04 04:00:00',
            'consent_expires_at' => '2027-12-04 04:00:00',
            'exp_month' => 12, 'exp_year' => 2026,
        ];
        $this->assertTrue($service->usable((object) $valid));
        $this->assertTrue($service->usable((object) array_replace($valid, [
            'consented_at' => '2026-12-04 04:00:00.000000',
            'consent_expires_at' => '2026-12-04 04:00:00.000001',
        ])));
        foreach (array_keys($valid) as $field) {
            $partial = $valid;
            unset($partial[$field]);
            $this->assertFalse($service->usable((object) $partial));
        }
        foreach ([
            ['revoked_at' => '2026-12-04 04:00:00'], ['revoked_at' => ''],
            ['exp_month' => 13], ['exp_month' => 0], ['exp_month' => true],
            ['exp_month' => 12.0], ['exp_month' => '+12'], ['exp_month' => '12 '],
            ['exp_year' => 10000], ['exp_year' => '+2026'],
            ['consented_at' => '2026-12-04 04:00:00.000001'],
            ['consented_at' => 'tomorrow'], ['consent_expires_at' => 'next year'],
            ['consent_expires_at' => '2027-02-30 00:00:00'],
            ['consent_expires_at' => '2026-12-04 04:00:00'],
            ['detach_status' => 'pending'], ['detach_status' => 'detached'],
            ['consent_version' => 'superseded'],
        ] as $invalid) {
            $this->assertFalse($service->usable((object) array_replace($valid, $invalid)));
        }
        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC'));
        $this->assertFalse($service->usable((object) $valid));
        $this->assertTrue($service->usable((object) array_replace($valid, ['exp_month' => '1', 'exp_year' => '2027'])));

        $this->assertDatabaseCount('payment_mandates', 0);
        $this->assertDatabaseCount('subscription_collections', 0);
        Http::assertNothingSent();
    }
}
