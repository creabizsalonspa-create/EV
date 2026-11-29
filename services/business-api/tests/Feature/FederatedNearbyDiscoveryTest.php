<?php

namespace Tests\Feature;

use App\Models\OcpiProvider;
use App\Models\OcpiRecord;
use App\Models\Station;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class FederatedNearbyDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        config([
            'discovery.ocm_enabled' => true,
            'discovery.ocm_terms_accepted' => true,
            'discovery.ocm_api_key' => 'fixture-federated-private-key',
        ]);
    }

    private function input(): array
    {
        return ['latitude' => 25.2, 'longitude' => 55.3, 'radius_km' => 10, 'country' => 'AE', 'consent' => true];
    }

    private function fixture(): User
    {
        $actor = User::factory()->create(['role' => 'customer']);
        $owner = User::factory()->create(['role' => 'vendor']);
        Station::create([
            'vendor_id' => $owner->id, 'name' => 'Published nearby fixture',
            'source' => 'discovery', 'country' => 'AE', 'currency' => 'AED',
            'timezone' => 'Asia/Dubai', 'latitude' => 25.2, 'longitude' => 55.3,
            'connector_type' => 'CCS2', 'power_kw' => 50,
        ]);
        $provider = OcpiProvider::create([
            'owner_id' => $owner->id, 'name' => 'Partner fixture',
            'connection_key' => 'federated-fixture-private', 'authorized' => true, 'version' => '2.2.1',
        ]);
        OcpiRecord::create([
            'ocpi_provider_id' => $provider->id, 'module' => 'locations',
            'country_code' => 'AE', 'party_id' => 'TST', 'external_id' => 'nearby',
            'payload' => ['secret' => 'NEVER-RETURN-FEDERATED-PRIVATE'],
            'content_hash' => str_repeat('a', 64),
            'normalized' => ['name' => 'Partner nearby fixture', 'publish' => true, 'country' => 'ARE',
                'latitude' => '25.2', 'longitude' => '55.3'],
            'source_updated_at' => now(), 'received_at' => now(),
        ]);

        return $actor;
    }

    public function test_shared_query_keeps_published_and_licensed_evidence_separate_on_both_mounts(): void
    {
        $this->actingAs($this->fixture());
        Http::fake(['api.openchargemap.io/*' => Http::response([], 200, ['Content-Type' => 'application/json'])]);
        foreach (['/api/discovery/federated-nearby', '/api/v1/discovery/federated-nearby'] as $url) {
            $response = $this->postJson($url, $this->input())->assertOk()
                ->assertJsonPath('published.total', 2)->assertJsonCount(2, 'published.data')
                ->assertJsonPath('licensed.state', 'observed')
                ->assertJsonPath('licensed.sample.count', 0)
                ->assertJsonPath('licensed.sample.availability', 'unknown')
                ->assertJsonPath('complete_geographic_coverage', false)
                ->assertJsonPath('live_status_verified', false)
                ->assertJsonPath('combined_total', null)
                ->assertJsonMissingPath('published.next_page_url')
                ->assertDontSee('NEVER-RETURN-FEDERATED-PRIVATE')
                ->assertHeader('Referrer-Policy', 'no-referrer');
            $this->assertEqualsCanonicalizing(['catalog', 'partner'], array_column($response->json('published.data'), 'kind'));
        }
        Http::assertSentCount(1);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_payments', 0);
    }

    public function test_all_public_geographic_searches_exclude_non_boolean_publication_flags(): void
    {
        $actor = $this->fixture();
        $record = OcpiRecord::where('module', 'locations')->firstOrFail();
        foreach ([1, '1', 'true', null, false, ['true']] as $index => $value) {
            $copy = $record->replicate();
            $copy->external_id = 'invalid-publish-'.$index;
            $copy->normalized = array_replace($record->normalized, ['publish' => $value]);
            $copy->save();
        }
        Http::fake(['api.openchargemap.io/*' => Http::response([], 200, ['Content-Type' => 'application/json'])]);
        $this->actingAs($actor)->postJson('/api/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('published.total', 2)->assertJsonCount(2, 'published.data');
        $this->getJson('/api/discovery/search?scope=partner')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.record_id', $record->id);
        $this->getJson('/api/roaming/locations?latitude=25.2&longitude=55.3&radius_km=10')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $record->id);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ocpi_records', 7);
    }

    public function test_missing_consent_unsupported_filters_and_invalid_input_never_dispatch(): void
    {
        $url = '/api/discovery/federated-nearby';
        $this->postJson($url, $this->input())->assertUnauthorized();
        $this->actingAs($this->fixture());
        foreach ([
            ['consent' => false], ['consent' => null], ['radius_km' => 201],
            ['latitude' => 91], ['country' => 'XX'], ['page' => 2], ['max_rate_per_kwh' => 1],
        ] as $change) {
            $this->postJson($url, array_replace($this->input(), $change))->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_provider_unavailable_is_not_empty_coverage_and_does_not_erase_local_results(): void
    {
        $this->actingAs($this->fixture());
        config(['discovery.ocm_terms_accepted' => false]);
        $this->postJson('/api/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('published.total', 2)->assertJsonPath('licensed.state', 'unavailable')
            ->assertJsonPath('licensed.reason', 'not_configured')->assertJsonPath('licensed.sample', null);
        Http::assertNothingSent();
    }

    public function test_partner_revocation_during_source_fetch_is_reflected_in_published_page(): void
    {
        $this->actingAs($this->fixture());
        Http::fake(['api.openchargemap.io/*' => function () {
            OcpiProvider::where('connection_key', 'federated-fixture-private')->update(['authorized' => false]);

            return Http::response([[
                'ID' => 12345,
                'DataProvider' => ['Title' => 'Fixture licensor', 'License' => 'CC BY-SA 4.0', 'IsOpenDataLicensed' => true],
                'SubmissionStatusTypeID' => 200,
                'AddressInfo' => ['Title' => 'Licensed nearby fixture', 'Latitude' => 25.2, 'Longitude' => 55.3, 'Country' => ['ISOCode' => 'AE']],
                'Connections' => [['ConnectionType' => ['Title' => 'Type 2'], 'PowerKW' => 22]],
            ]], 200, ['Content-Type' => 'application/json']);
        }]);
        $this->postJson('/api/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('published.total', 1)
            ->assertJsonPath('published.data.0.kind', 'catalog')
            ->assertJsonPath('licensed.sample.count', 1)
            ->assertJsonPath('licensed.sample.results.0.id', 'ocm:12345')
            ->assertJsonPath('licensed.sample.results.0.attribution', 'Open Charge Map / Fixture licensor')
            ->assertJsonPath('licensed.sample.results.0.availability', 'unknown')
            ->assertJsonPath('licensed.sample.results.0.remote_control', false)
            ->assertJsonPath('licensed.sample.results.0.reservable', false)
            ->assertJsonPath('licensed.sample.results.0.billing_eligible', false);
        Http::assertSentCount(1);
    }

    public function test_contract_expiry_during_licensed_fetch_redacts_published_and_saved_partner_evidence(): void
    {
        $actor = $this->fixture();
        $provider = OcpiProvider::where('connection_key', 'federated-fixture-private')->firstOrFail();
        $record = OcpiRecord::where('ocpi_provider_id', $provider->id)->firstOrFail();
        config(['ocpi.contract_review_authorization_required' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/ocpi/providers/'.$provider->id.'/contract-review', [
            'decision' => 'review', 'reference_id' => 'FEDERATED-REVIEW-001',
            'evidence_sha256' => str_repeat('a', 64), 'valid_until' => now('UTC')->addYear()->toDateString(),
            'expected_revision' => 0, 'idempotency_key' => 'federated-review-fixture-001',
            'reason' => 'Synthetic internal review of published partner evidence.',
        ])->assertCreated();
        $this->actingAs($actor)->putJson('/api/roaming/favorites/'.$record->id)->assertOk();
        $this->getJson('/api/discovery/search?saved_only=1')->assertOk()->assertJsonPath('total', 1);
        Http::fake(['api.openchargemap.io/*' => function () use ($provider) {
            DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
                ->update(['valid_until' => now('UTC')->subDay()->toDateString()]);

            return Http::response([], 200, ['Content-Type' => 'application/json']);
        }]);
        $this->postJson('/api/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('published.total', 1)->assertJsonPath('published.data.0.kind', 'catalog')
            ->assertJsonPath('licensed.state', 'observed')->assertJsonPath('licensed.sample.count', 0)
            ->assertDontSee('Partner nearby fixture')->assertDontSee('federated-fixture-private');
        $this->assertTrue($provider->fresh()->authorized);
        $this->getJson('/api/discovery/search?saved_only=1')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/roaming/locations')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/roaming/favorites')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.location_available', false)
            ->assertJsonPath('data.0.location', null)->assertJsonPath('data.0.provider_label', null);
        $this->putJson('/api/roaming/favorites/'.$record->id)->assertNotFound();
        $this->assertDatabaseCount('partner_location_favorites', 1);
        $this->deleteJson('/api/roaming/favorites/'.$record->id)->assertOk();
        $this->assertDatabaseCount('partner_location_favorites', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_payments', 0);
        Http::assertSentCount(1);
    }

    public function test_license_revocation_during_source_fetch_does_not_release_reports(): void
    {
        $this->actingAs($this->fixture());
        Http::fake(['api.openchargemap.io/*' => function () {
            config(['discovery.ocm_terms_accepted' => false]);

            return Http::response([], 200, ['Content-Type' => 'application/json']);
        }]);
        $this->postJson('/api/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('published.total', 2)->assertJsonPath('licensed.state', 'unavailable')
            ->assertJsonPath('licensed.reason', 'not_configured')->assertJsonPath('licensed.sample', null);
        Http::assertSentCount(1);
    }

    public function test_rotated_provider_credential_does_not_release_old_sample(): void
    {
        $this->actingAs($this->fixture());
        Http::fake(['api.openchargemap.io/*' => function () {
            config(['discovery.ocm_api_key' => 'fixture-rotated-private-key']);

            return Http::response([], 200, ['Content-Type' => 'application/json']);
        }]);
        $this->postJson('/api/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('published.total', 2)->assertJsonPath('licensed.state', 'unavailable')
            ->assertJsonPath('licensed.reason', 'not_configured')->assertJsonPath('licensed.sample', null)
            ->assertDontSee('fixture-rotated-private-key')->assertDontSee('fixture-federated-private-key');
        Http::assertSentCount(1);

        $this->postJson('/api/v1/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('licensed.state', 'observed')->assertJsonPath('licensed.sample.count', 0);
        Http::assertSentCount(2);
    }

    public function test_federated_and_standalone_search_share_the_same_per_ip_limit(): void
    {
        $this->actingAs($this->fixture());
        Http::fake(['api.openchargemap.io/*' => Http::response([], 200, ['Content-Type' => 'application/json'])]);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.25']);
        foreach (range(1, 12) as $index) {
            $path = match ($index % 4) {
                0 => '/api/discovery/federated-nearby',
                1 => '/api/v1/discovery/federated-nearby',
                2 => '/api/discovery/open-charge-map/search',
                3 => '/api/v1/discovery/open-charge-map/search',
            };
            $this->postJson($path, $this->input())->assertOk();
        }
        $this->postJson('/api/v1/discovery/federated-nearby', $this->input())->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.26'])
            ->postJson('/api/discovery/federated-nearby', $this->input())->assertOk();
        Http::assertSentCount(1);
    }

    public function test_retired_source_failure_does_not_release_obsolete_retry_advice(): void
    {
        $this->actingAs($this->fixture());
        Http::fake(['api.openchargemap.io/*' => function () {
            config(['discovery.ocm_api_key' => 'fixture-replacement-private-key']);

            return Http::response([], 429, ['Retry-After' => '120', 'Content-Type' => 'application/json']);
        }]);
        $this->postJson('/api/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('published.total', 2)
            ->assertJsonPath('licensed.state', 'unavailable')
            ->assertJsonPath('licensed.reason', 'not_configured')
            ->assertJsonPath('licensed.sample', null)
            ->assertJsonMissingPath('licensed.retry_after_seconds')
            ->assertHeaderMissing('Retry-After')
            ->assertDontSee('fixture-replacement-private-key');
        Http::assertSentCount(1);
    }

    public function test_current_source_failure_preserves_bounded_retry_advice(): void
    {
        $this->actingAs($this->fixture());
        Http::fake(['api.openchargemap.io/*' => Http::response([], 429, ['Retry-After' => '120'])]);
        $this->postJson('/api/v1/discovery/federated-nearby', $this->input())->assertOk()
            ->assertJsonPath('published.total', 2)
            ->assertJsonPath('licensed.state', 'unavailable')
            ->assertJsonPath('licensed.reason', 'provider_busy')
            ->assertJsonPath('licensed.sample', null)
            ->assertJsonPath('licensed.retry_after_seconds', 120);
        Http::assertSentCount(1);
    }

    public function test_account_change_during_provider_response_discards_both_sources(): void
    {
        $actor = $this->fixture();
        $this->actingAs($actor);
        Http::fake(['api.openchargemap.io/*' => function () use ($actor) {
            DB::table('users')->where('id', $actor->id)->increment('auth_epoch');

            return Http::response([], 200, ['Content-Type' => 'application/json']);
        }]);
        $this->postJson('/api/discovery/federated-nearby', $this->input())->assertConflict()
            ->assertJsonMissingPath('published')->assertJsonMissingPath('licensed');
        Http::assertSentCount(1);
    }
}
