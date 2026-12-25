<?php

namespace Tests\Feature;

use App\Services\Commercial\Disputes\StripeTestDisputes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StripeDisputeTransportScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_unapproved_dispute_resources_and_write_shapes_never_reach_provider(): void
    {
        config(['payments.stripe_test_secret' => 'sk_test_contractonly']);
        Http::preventStrayRequests();
        $provider = app(StripeTestDisputes::class);
        $key = hash('sha256', 'scope');
        foreach ([
            ['https://example.invalid/v1/disputes/dp_Test', [], null],
            ['/disputes/dp_Test?expand[]=charge', [], null],
            ['/disputes/../refunds', [], null],
            ['/refunds', ['amount' => 100], $key],
            ['/charges/ch_Test', ['evidence' => ['product_description' => 'Test'], 'submit' => 'true'], $key],
            ['/disputes/dp_Test', ['limit' => 100], null],
            ['/disputes/dp_Test', ['evidence' => [], 'submit' => 'true'], $key],
            ['/disputes/dp_Test', ['evidence' => ['product_description' => 'Test'], 'submit' => 'true'], 'unsafe'],
        ] as [$path, $data, $requestKey]) {
            try {
                $provider->request($path, $data, $requestKey);
                $this->fail('Unapproved provider transport request was accepted.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
        Http::assertNothingSent();
    }

    public function test_provider_response_must_match_the_exact_requested_resource(): void
    {
        config(['payments.stripe_test_secret' => 'sk_test_contractonly']);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.stripe.com/v1/charges/ch_Valid' => Http::response(['id' => 'ch_Valid', 'livemode' => false]),
            'https://api.stripe.com/v1/disputes/dp_Valid' => Http::response(['id' => 'dp_Valid', 'livemode' => false]),
            'https://api.stripe.com/v1/disputes/dp_Wrong' => Http::response(['id' => 'dp_Other', 'livemode' => false]),
        ]);
        $provider = app(StripeTestDisputes::class);
        $this->assertSame('ch_Valid', $provider->request('/charges/ch_Valid')['id']);
        $this->assertSame('dp_Valid', $provider->request('/disputes/dp_Valid', [
            'evidence' => ['product_description' => 'Test'], 'submit' => 'false',
        ], hash('sha256', 'valid'))['id']);
        try {
            $provider->request('/disputes/dp_Wrong');
            $this->fail('Mismatched resource response was accepted.');
        } catch (HttpException $error) {
            $this->assertSame(502, $error->getStatusCode());
        }
        Http::assertSentCount(3);
        $this->assertDatabaseCount('external_disputes', 0);
        $this->assertDatabaseCount('external_dispute_evidence', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }
}
