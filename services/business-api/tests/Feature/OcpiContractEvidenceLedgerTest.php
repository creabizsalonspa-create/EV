<?php

namespace Tests\Feature;

use App\Models\OcpiProvider;
use App\Models\User;
use App\Services\Ocpi\OcpiException;
use App\Services\Ocpi\PartnerClient;
use App\Services\Ocpi\RecordSynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class OcpiContractEvidenceLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $connectionKey = 'contract-evidence-test'): array
    {
        Http::preventStrayRequests();
        $owner = User::factory()->create(['role' => 'vendor', 'account_status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'account_status' => 'active']);
        $provider = OcpiProvider::create(['owner_id' => $owner->id, 'name' => 'Synthetic review',
            'connection_key' => $connectionKey, 'authorized' => false]);

        return [$owner, $admin, $provider, '/api/ocpi/providers/'.$provider->id.'/contract-review'];
    }

    private function review(): array
    {
        return ['decision' => 'review', 'reference_id' => 'SYNTHETIC-REF-001',
            'evidence_sha256' => str_repeat('a', 64), 'valid_until' => now('UTC')->addYear()->toDateString(),
            'expected_revision' => 0, 'idempotency_key' => 'synthetic-review-key-001',
            'reason' => 'Synthetic internal document review evidence only.'];
    }

    public function test_review_and_revocation_are_append_only_and_do_not_change_operational_authority(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        $this->actingAs($admin)->getJson($path)->assertOk()->assertJsonPath('state', 'missing');
        $this->postJson($path, $this->review())->assertCreated()
            ->assertJsonPath('state', 'internally_reviewed')->assertJsonPath('revision', 1)
            ->assertJsonPath('review_valid_for_current_owner', true)
            ->assertJsonPath('operational_enforcement_available', false)
            ->assertJsonPath('external_partner_acceptance_verified', false)
            ->assertJsonPath('payment_authority', false);
        $this->postJson($path, $this->review())->assertOk()->assertJsonPath('idempotent_replay', true);
        $this->postJson($path, array_replace($this->review(), ['reason' => 'Different synthetic evidence note.']))->assertConflict();
        $this->assertDatabaseCount('ocpi_partner_contract_reviews', 1);
        $stored = DB::table('ocpi_partner_contract_reviews')->first();
        $this->assertNotSame($this->review()['reason'], $stored->reason_ciphertext);
        $this->assertSame($this->review()['reason'], Crypt::decryptString($stored->reason_ciphertext));
        $this->getJson($path.'/history')->assertOk()->assertJsonPath('history.data.0.reference_id', 'SYNTHETIC-REF-001');
        $this->actingAs($owner)->getJson($path.'/history')->assertOk()
            ->assertJsonMissingPath('history.data.0.reference_id')
            ->assertJsonMissingPath('history.data.0.reason')->assertJsonMissingPath('history.data.0.evidence_sha256');
        $this->postJson($path, $this->review())->assertForbidden();
        $this->actingAs($admin)->postJson($path, ['decision' => 'revoke', 'expected_revision' => 1,
            'idempotency_key' => 'synthetic-revoke-key-001',
            'reason' => 'Synthetic internal evidence withdrawn.'])->assertCreated()
            ->assertJsonPath('state', 'revoked')->assertJsonPath('revision', 2);
        $this->assertDatabaseCount('ocpi_partner_contract_reviews', 2);
        $this->assertFalse($provider->fresh()->authorized);
        Http::assertNothingSent();
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public function test_connection_reassignment_hides_former_review_history_and_rejects_old_key(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        $this->actingAs($admin)->postJson($path, $this->review())->assertCreated();
        DB::table('ocpi_providers')->where('id', $provider->id)->update(['connection_key' => 'replacement-contract-fixture']);
        $this->actingAs($owner)->getJson($path)->assertOk()->assertJsonPath('state', 'missing');
        $this->getJson($path.'/history')->assertOk()->assertJsonPath('history.total', 0);
        $this->actingAs($admin)->postJson($path, $this->review())->assertConflict();
        $this->postJson($path, array_replace($this->review(), ['expected_revision' => 1,
            'idempotency_key' => 'synthetic-new-review-001']))->assertCreated();
        $this->getJson(str_replace('/api/ocpi/', '/api/v1/ocpi/', $path).'/history')->assertOk()
            ->assertJsonPath('history.total', 1)->assertJsonPath('history.data.0.revision', 2);
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->getJson($path)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_opt_in_administrative_authorization_requires_current_evidence_and_preserves_revocation(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        config(['ocpi.contract_review_authorization_required' => true,
            'ocpi.connections.contract-evidence-test' => ['origin' => 'https://partner.example',
                'authorization_token' => 'synthetic-token'],
            'ocpi.connections.contract-pending-other' => ['origin' => 'https://partner.example',
                'authorization_token' => 'synthetic-token']]);
        $authorization = '/api/ocpi/providers/'.$provider->id.'/authorization';
        $this->actingAs($admin)->postJson('/api/ocpi/providers', ['owner_id' => $owner->id,
            'name' => 'Cannot bypass pending review', 'connection_key' => 'contract-pending-other',
            'authorized' => true])->assertConflict();
        $this->patchJson($authorization, ['authorized' => true])->assertConflict();
        $this->assertFalse($provider->fresh()->authorized);
        $this->postJson($path, $this->review())->assertCreated()
            ->assertJsonPath('administrative_authorization_review_required', true)
            ->assertJsonPath('operational_enforcement_available', false);
        $this->patchJson($authorization, ['authorized' => true])->assertOk()->assertJsonPath('authorized', true);
        $revoke = ['decision' => 'revoke', 'expected_revision' => 1,
            'idempotency_key' => 'synthetic-revoke-gate-001', 'reason' => 'Withdraw synthetic review after deauthorization.'];
        $this->postJson($path, $revoke)->assertConflict();
        $this->patchJson($authorization, ['authorized' => false])->assertOk();
        $this->postJson($path, $revoke)->assertCreated();
        $this->patchJson($authorization, ['authorized' => true])->assertConflict();
        $this->assertFalse($provider->fresh()->authorized);
        $this->assertDatabaseCount('ocpi_partner_contract_reviews', 2);
        Http::assertNothingSent();
    }

    public function test_expired_or_corrupt_evidence_denies_new_authorization(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        config(['ocpi.contract_review_authorization_required' => true,
            'ocpi.connections.contract-evidence-test' => ['origin' => 'https://partner.example',
                'authorization_token' => 'synthetic-token']]);
        $this->actingAs($admin)->postJson($path, $this->review())->assertCreated();
        $authorization = '/api/v1/ocpi/providers/'.$provider->id.'/authorization';
        $row = DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id);
        $row->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
        $this->patchJson($authorization, ['authorized' => true])->assertConflict();
        $row->update(['valid_until' => $this->review()['valid_until'], 'evidence_sha256' => str_repeat('x', 64)]);
        $this->getJson($path)->assertOk()->assertJsonPath('review_valid_for_current_owner', false);
        $this->patchJson($authorization, ['authorized' => true])->assertConflict();
        $row->update(['evidence_sha256' => $this->review()['evidence_sha256']]);
        $this->patchJson($authorization, ['authorized' => true])->assertOk();
        Http::assertNothingSent();
    }

    public function test_contract_history_and_idempotent_replay_reject_changed_audit_evidence(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        $review = $this->review();
        $this->actingAs($admin)->postJson($path, $review)->assertCreated();
        $row = DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id);
        $original = $row->first();
        foreach ([
            'reference_id' => 'UNAPPROVED-REPLACEMENT',
            'reason_ciphertext' => Crypt::encryptString('Replacement synthetic audit note.'),
        ] as $field => $replacement) {
            $row->update([$field => $replacement]);
            $this->actingAs($admin)->getJson($path.'/history')->assertConflict()
                ->assertDontSee('UNAPPROVED-REPLACEMENT')->assertDontSee('Replacement synthetic audit note.');
            $this->postJson($path, $review)->assertConflict();
            $this->actingAs($owner)->getJson($path.'/history')->assertConflict()
                ->assertDontSee('UNAPPROVED-REPLACEMENT')->assertDontSee('Replacement synthetic audit note.');
            $row->update([$field => $original->$field]);
        }
        $this->actingAs($admin)->postJson($path, $review)->assertOk()->assertJsonPath('idempotent_replay', true);
        $this->getJson($path.'/history')->assertOk()->assertJsonPath('history.data.0.reference_id', $review['reference_id']);
        $this->actingAs($owner)->getJson($path.'/history')->assertOk()
            ->assertJsonMissingPath('history.data.0.reason')->assertJsonMissingPath('history.data.0.evidence_sha256');
        $this->assertDatabaseCount('ocpi_partner_contract_reviews', 1);
        Http::assertNothingSent();
    }

    public function test_valid_looking_modified_contract_evidence_cannot_grant_new_authority(): void
    {
        [, $admin, $provider, $path] = $this->fixture();
        config(['ocpi.contract_review_authorization_required' => true,
            'ocpi.connections.contract-evidence-test' => ['origin' => 'https://partner.example',
                'authorization_token' => 'synthetic-token']]);
        $this->actingAs($admin)->postJson($path, $this->review())->assertCreated();
        $authorization = '/api/ocpi/providers/'.$provider->id.'/authorization';
        $row = DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id);
        $original = $row->first();
        foreach ([
            'reference_id' => 'UNAPPROVED-REPLACEMENT',
            'evidence_sha256' => str_repeat('b', 64),
            'valid_until' => now('UTC')->addMonths(18)->toDateString(),
            'reason_ciphertext' => Crypt::encryptString('Different synthetic private review note.'),
            'payload_hash' => str_repeat('c', 64),
            'revision' => 2,
        ] as $field => $replacement) {
            $row->update([$field => $replacement]);
            $this->getJson($path)->assertOk()->assertJsonPath('review_valid_for_current_owner', false)
                ->assertJsonMissingPath('reason')->assertJsonMissingPath('evidence_sha256');
            $this->patchJson($authorization, ['authorized' => true])->assertConflict();
            $this->assertFalse($provider->fresh()->authorized);
            $row->update([$field => $original->$field]);
        }
        $this->getJson($path)->assertOk()->assertJsonPath('review_valid_for_current_owner', true);
        $this->patchJson($authorization, ['authorized' => true])->assertOk();
        $this->assertDatabaseCount('ocpi_partner_contract_reviews', 1);
        $this->assertDatabaseCount('ocpi_roaming_commands', 0);
        $this->assertDatabaseCount('finance_payments', 0);
        Http::assertNothingSent();
    }

    public function test_negotiation_fails_closed_before_dispatch_and_after_review_changes(): void
    {
        foreach (['missing', 'expiry', 'replacement', 'policy-toggle', 'final-expiry', 'stable'] as $scenario) {
            [$owner, $admin, $provider, $path] = $this->fixture('negotiation-'.$scenario);
            $provider->forceFill(['authorized' => true])->save();
            config(['ocpi.contract_review_authorization_required' => true,
                'ocpi.connections.negotiation-'.$scenario => [
                    'origin' => 'https://partner.example', 'authorization_token' => 'synthetic-token',
                ]]);
            $this->actingAs($admin);
            if ($scenario !== 'missing') {
                $this->postJson($path, $this->review())->assertCreated();
            }
            $requests = 0;
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(function ($request) use ($provider, $scenario, &$requests) {
                $requests++;
                if ($requests === 1) {
                    if ($scenario === 'expiry') {
                        DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
                            ->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
                    } elseif ($scenario === 'replacement') {
                        DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
                            ->update(['evidence_sha256' => str_repeat('b', 64)]);
                    } elseif ($scenario === 'policy-toggle') {
                        config(['ocpi.contract_review_authorization_required' => false]);
                    }

                    return Http::response(['status_code' => 1000, 'timestamp' => '2026-11-28T08:00:00Z',
                        'data' => [['version' => '2.2.1', 'url' => 'https://partner.example/ocpi/2.2.1']]]);
                }
                if ($scenario === 'final-expiry') {
                    DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
                        ->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
                }

                return Http::response(['status_code' => 1000, 'timestamp' => '2026-11-28T08:00:00Z',
                    'data' => ['version' => '2.2.1', 'endpoints' => [
                        ['identifier' => 'locations', 'role' => 'SENDER', 'url' => 'https://partner.example/locations'],
                    ]]]);
            });
            $client = app(PartnerClient::class);
            if ($scenario === 'stable') {
                $this->assertArrayHasKey('locations', $client->negotiate($provider->fresh()));
                $this->assertSame(2, $requests);
                $this->assertSame('2.2.1', $provider->fresh()->version);
            } else {
                try {
                    $client->negotiate($provider->fresh());
                    $this->fail('Retired contractual evidence must not publish negotiated modules.');
                } catch (OcpiException $error) {
                    $this->assertSame($scenario === 'missing' ? 0 : ($scenario === 'final-expiry' ? 2 : 1), $requests);
                    $this->assertNull($provider->fresh()->version);
                    $this->assertNull($provider->fresh()->endpoints);
                }
            }
        }
    }

    public function test_contract_review_fences_registration_rotation_and_preserves_unregistration(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        $provider->forceFill(['authorized' => true])->save();
        config(['ocpi.contract_review_authorization_required' => true,
            'ocpi.connections.contract-evidence-test' => [
                'managed_credentials' => true, 'origin' => 'https://partner.example',
                'authorization_token' => base64_encode('SYNTHETIC-BOOTSTRAP'),
                'party_country' => 'NL', 'party_id' => 'ABC', 'party_role' => 'CPO',
            ],
            'ocpi.local_credentials' => ['url' => 'https://platform.example/api/roaming-protocol/versions',
                'roles' => [['role' => 'EMSP', 'country_code' => 'AE', 'party_id' => 'EVX',
                    'business_details' => ['name' => 'Synthetic eMSP']]]]]);
        $this->actingAs($admin);
        $url = '/api/ocpi/providers/'.$provider->id.'/credentials';
        $intent = ['action' => 'register', 'reason' => 'Synthetic internal credential approval.',
            'idempotency_key' => 'contract-register-001'];
        $this->postJson($url, $intent)->assertConflict();
        Http::assertNothingSent();
        $this->postJson($path, $this->review())->assertCreated();

        $mutate = true;
        $methods = [];
        Http::fake(function ($request) use ($provider, &$mutate, &$methods) {
            $methods[] = $request->method();
            $envelope = fn ($data) => ['status_code' => 1000, 'timestamp' => now()->toISOString(), 'data' => $data];
            if (str_ends_with($request->url(), '/ocpi/versions')) {
                if ($mutate) {
                    DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
                        ->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
                }

                return Http::response($envelope([['version' => '2.2.1', 'url' => 'https://partner.example/ocpi/2.2.1']]));
            }
            if (str_ends_with($request->url(), '/ocpi/2.2.1')) {
                return Http::response($envelope(['version' => '2.2.1', 'endpoints' => [
                    ['identifier' => 'credentials', 'role' => 'RECEIVER', 'url' => 'https://partner.example/ocpi/2.2.1/credentials'],
                ]]));
            }

            return Http::response($envelope($request->method() === 'DELETE' ? null : [
                'token' => 'SYNTHETIC-PEER-TOKEN', 'url' => 'https://partner.example/ocpi/versions',
                'roles' => [['role' => 'CPO', 'country_code' => 'NL', 'party_id' => 'ABC',
                    'business_details' => ['name' => 'Synthetic peer']]],
            ]));
        });
        $this->postJson($url, $intent)->assertConflict();
        $this->assertSame(['GET'], $methods);
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
        $this->assertDatabaseCount('ocpi_credential_links', 0);

        DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
            ->update(['valid_until' => $this->review()['valid_until']]);
        $mutate = false;
        $this->postJson($url, $intent)->assertOk()->assertJsonPath('state', 'acknowledged');
        $this->assertSame(['GET', 'GET', 'GET', 'POST'], $methods);

        DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
            ->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
        $this->postJson($url, array_replace($intent, ['action' => 'rotate',
            'idempotency_key' => 'contract-rotate-001']))->assertConflict();
        $this->assertCount(4, $methods);
        $this->postJson($url, array_replace($intent, ['action' => 'unregister',
            'idempotency_key' => 'contract-unregister-001']))->assertOk()->assertJsonPath('state', 'acknowledged');
        $this->assertSame(['GET', 'GET', 'GET', 'POST', 'GET', 'GET', 'DELETE'], $methods);
        $this->assertDatabaseCount('ocpi_credential_operations', 2);
        $this->assertDatabaseHas('ocpi_credential_links', ['provider_id' => $provider->id, 'state' => 'unregistered']);
    }

    public function test_incoming_enrollment_binds_original_review_across_requests_and_peer_discovery(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        $provider->forceFill(['authorized' => true])->save();
        config(['ocpi.contract_review_authorization_required' => true,
            'ocpi.connections.contract-evidence-test' => [
                'managed_credentials' => true, 'registration_direction' => 'incoming',
                'origin' => 'https://partner.example', 'inbound_authorization_token' => base64_encode('INCOMING-REVIEW-A'),
                'party_country' => 'NL', 'party_id' => 'ABC', 'party_role' => 'CPO',
            ],
            'ocpi.local_credentials' => ['url' => 'https://platform.example/api/roaming-protocol/versions',
                'roles' => [['role' => 'EMSP', 'country_code' => 'AE', 'party_id' => 'EVX',
                    'business_details' => ['name' => 'Synthetic eMSP']]]]]);
        $url = '/api/ocpi/providers/'.$provider->id.'/credentials';
        $intent = ['action' => 'prepare_incoming', 'reason' => 'Synthetic incoming approval for contract review.',
            'idempotency_key' => 'incoming-review-001'];
        $this->actingAs($admin)->postJson($url, $intent)->assertConflict();
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
        $this->getJson($url)->assertOk()->assertJsonPath('available_actions', [])
            ->assertJsonPath('new_credentials_contract_eligible', false);
        $this->postJson($path, $this->review())->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('available_actions', ['prepare_incoming'])
            ->assertJsonPath('new_credentials_contract_eligible', true);
        $this->postJson($url, $intent)->assertOk()->assertJsonPath('state', 'awaiting_peer');
        $peer = ['token' => 'INCOMING-PEER-B', 'url' => 'https://partner.example/ocpi/versions',
            'roles' => [['role' => 'CPO', 'country_code' => 'NL', 'party_id' => 'ABC',
                'business_details' => ['name' => 'Synthetic peer']]]];
        $protocol = '/api/roaming-protocol/2.2.1/credentials';
        $headers = ['Authorization' => 'Token '.base64_encode('INCOMING-REVIEW-A')];
        $reviews = DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id);
        // Replacing even a valid digest invalidates the prepared receipt.
        $reviews->update(['evidence_sha256' => str_repeat('b', 64)]);
        $this->getJson('/api/roaming-protocol/versions', $headers)->assertUnauthorized();
        $this->postJson($protocol, $peer, $headers)->assertStatus(400);
        Http::assertNothingSent();
        $this->assertDatabaseMissing('ocpi_credential_operations', ['action' => 'peer_register']);
        $reviews->update(['evidence_sha256' => str_repeat('a', 64)]);
        $expireDuringProof = true;
        $requests = 0;
        Http::fake(function ($request) use ($reviews, &$expireDuringProof, &$requests) {
            $requests++;
            $envelope = fn ($data) => ['status_code' => 1000, 'timestamp' => now()->toISOString(), 'data' => $data];
            if (str_ends_with($request->url(), '/ocpi/versions')) {
                if ($expireDuringProof) {
                    $reviews->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
                }

                return Http::response($envelope([['version' => '2.2.1', 'url' => 'https://partner.example/ocpi/2.2.1']]));
            }

            return Http::response($envelope(['version' => '2.2.1', 'endpoints' => [
                ['identifier' => 'credentials', 'role' => 'RECEIVER', 'url' => 'https://partner.example/ocpi/2.2.1/credentials'],
            ]]));
        });
        $this->postJson($protocol, $peer, $headers)->assertStatus(400);
        $this->assertSame(1, $requests);
        $this->assertDatabaseHas('ocpi_credential_links', ['provider_id' => $provider->id, 'state' => 'awaiting_registration']);
        $this->assertDatabaseMissing('ocpi_credential_operations', ['action' => 'peer_register']);
        $reviews->update(['valid_until' => $this->review()['valid_until']]);
        $expireDuringProof = false;
        $registered = $this->postJson($protocol, $peer, $headers)->assertCreated();
        $this->assertSame(3, $requests);
        $this->assertDatabaseHas('ocpi_credential_links', ['provider_id' => $provider->id, 'state' => 'active']);
        $this->assertDatabaseHas('ocpi_credential_operations', ['action' => 'peer_register', 'state' => 'acknowledged']);
        $activeHeaders = ['Authorization' => 'Token '.base64_encode($registered->json('data.token'))];
        $peer['token'] = 'INCOMING-PEER-C';
        $reviews->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
        $this->getJson($url)->assertOk()->assertJsonPath('available_actions', ['unregister'])
            ->assertJsonPath('new_credentials_contract_eligible', false);
        $this->putJson($protocol, $peer, $activeHeaders)->assertStatus(400);
        $this->assertSame(3, $requests);
        $reviews->update(['valid_until' => $this->review()['valid_until']]);
        $expireDuringProof = true;
        $this->putJson($protocol, $peer, $activeHeaders)->assertStatus(400);
        $this->assertSame(4, $requests);
        $this->assertDatabaseMissing('ocpi_credential_operations', ['action' => 'peer_rotate']);
        $reviews->update(['valid_until' => $this->review()['valid_until']]);
        $expireDuringProof = false;
        $rotated = $this->putJson($protocol, $peer, $activeHeaders)->assertOk();
        $this->assertSame(6, $requests);
        $this->assertDatabaseHas('ocpi_credential_operations', ['action' => 'peer_rotate', 'state' => 'acknowledged']);
        $reviews->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
        $this->deleteJson($protocol, [], ['Authorization' => 'Token '.base64_encode($rotated->json('data.token'))])->assertOk();
        $this->assertSame(6, $requests);
        $this->assertDatabaseHas('ocpi_credential_links', ['provider_id' => $provider->id, 'state' => 'revoked']);
    }

    public function test_capability_evidence_distinguishes_negotiation_from_review_bound_readiness(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        config(['ocpi.contract_review_authorization_required' => true,
            'ocpi.connections.contract-evidence-test' => ['origin' => 'https://partner.example',
                'authorization_token' => 'synthetic-token']]);
        $provider->forceFill(['authorized' => true, 'version' => '2.2.1', 'endpoints' => [
            'locations' => 'https://partner.example/locations',
            'tariffs' => 'https://partner.example/tariffs',
            'sessions' => 'https://partner.example/sessions',
            'cdrs' => 'https://partner.example/cdrs',
        ]])->save();
        $url = '/api/ocpi/providers/'.$provider->id.'/credentials';
        $this->actingAs($admin);
        $assertReadiness = function (bool $review, bool $required) use ($url) {
            $reply = $this->getJson($url)->assertOk()
                ->assertJsonPath('capability_matrix.contract_review_required', $required)
                ->assertJsonPath('capability_matrix.contract_review_permits_new_work', $review)
                ->assertJsonPath('capability_matrix.live_roaming_verified', false)
                ->assertJsonPath('capability_matrix.payment_authority', false)
                ->assertJsonPath('capability_matrix.local_token_sender_configured', false)
                ->assertJsonPath('capability_matrix.local_token_sender_credential_ready', false);
            foreach (['locations', 'tariffs', 'sessions', 'cdrs'] as $index => $module) {
                $reply->assertJsonPath('capability_matrix.modules.'.$index.'.module', $module)
                    ->assertJsonPath('capability_matrix.modules.'.$index.'.partner_sender_negotiated', true)
                    ->assertJsonPath('capability_matrix.modules.'.$index.'.partner_read_request_ready', $review || $index >= 2);
            }
        };
        $assertReadiness(false, true);
        $this->postJson($path, $this->review())->assertCreated();
        $assertReadiness(true, true);
        DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
            ->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
        $assertReadiness(false, true);
        config(['ocpi.contract_review_authorization_required' => false]);
        $assertReadiness(true, false);
        Http::assertNothingSent();
    }

    public function test_catalog_sync_requires_current_review_without_blocking_historical_reads(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        config(['ocpi.contract_review_authorization_required' => true,
            'ocpi.connections.contract-evidence-test' => ['origin' => 'https://partner.example',
                'authorization_token' => 'synthetic-token']]);
        $provider->forceFill(['authorized' => true, 'version' => '2.2.1', 'endpoints' => [
            'locations' => 'https://partner.example/locations',
            'tariffs' => 'https://partner.example/tariffs',
            'sessions' => 'https://partner.example/sessions',
            'cdrs' => 'https://partner.example/cdrs',
        ]])->save();
        $client = app(PartnerClient::class);
        $synchronizer = app(RecordSynchronizer::class);
        $this->actingAs($admin);
        $reads = [];
        $expire = false;
        Http::fake(function ($request) use ($provider, &$reads, &$expire) {
            $reads[] = $request->url();
            if ($expire) {
                DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
                    ->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
            }

            return Http::response(['status_code' => 1000, 'timestamp' => now()->toISOString(), 'data' => []]);
        });
        foreach (['locations', 'tariffs'] as $module) {
            try {
                $client->synchronize($provider->fresh(), $module, $synchronizer);
                $this->fail('Missing contract review must not synchronize catalog.');
            } catch (OcpiException) {
                $this->assertSame([], $reads);
            }
        }
        $this->assertNull($provider->fresh()->last_synced_at);
        $this->assertSame([], $client->pull($provider->fresh(), 'sessions'));
        $this->assertSame([], $client->pull($provider->fresh(), 'cdrs'));
        $this->assertCount(2, $reads);
        $this->postJson($path, $this->review())->assertCreated();
        $expire = true;
        try {
            $client->synchronize($provider->fresh(), 'locations', $synchronizer);
            $this->fail('Expired review during source response must not publish catalog.');
        } catch (OcpiException) {
            $this->assertCount(3, $reads);
        }
        $this->assertNull($provider->fresh()->last_synced_at);
        $this->assertDatabaseCount('ocpi_records', 0);
        DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
            ->update(['valid_until' => $this->review()['valid_until']]);
        $expire = false;
        $counts = $client->synchronize($provider->fresh(), 'tariffs', $synchronizer);
        $this->assertSame(0, $counts['created']);
        $this->assertNotNull($provider->fresh()->last_synced_at);
        $this->assertCount(4, $reads);
    }

    public function test_public_discovery_excludes_modified_contract_reviews_before_pagination(): void
    {
        [, $admin, $provider, $path] = $this->fixture();
        config(['ocpi.contract_review_authorization_required' => true]);
        $this->actingAs($admin)->postJson($path, $this->review())->assertCreated();
        $provider->forceFill(['authorized' => true])->save();
        $this->assertTrue(OcpiProvider::publiclyDiscoverable()->whereKey($provider->id)->exists());
        $row = DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id);
        $original = $row->first();
        foreach ([
            'reference_id' => 'UNAPPROVED-REPLACEMENT',
            'evidence_sha256' => str_repeat('b', 64),
            'reason_ciphertext' => Crypt::encryptString('Different synthetic internal review note.'),
        ] as $field => $replacement) {
            $row->update([$field => $replacement]);
            $this->assertFalse(OcpiProvider::publiclyDiscoverable()->whereKey($provider->id)->exists());
            $this->assertSame(0, OcpiProvider::publiclyDiscoverable()->whereKey($provider->id)->paginate(25)->total());
            $row->update([$field => $original->$field]);
        }
        $this->assertSame(1, OcpiProvider::publiclyDiscoverable()->whereKey($provider->id)->paginate(25)->total());
        Http::assertNothingSent();
    }

    public function test_public_discovery_cannot_inherit_a_verified_review_snapshot_after_evidence_changes(): void
    {
        [, $admin, $provider, $path] = $this->fixture();
        config(['ocpi.contract_review_authorization_required' => true]);
        $this->actingAs($admin)->postJson($path, $this->review())->assertCreated();
        $provider->forceFill(['authorized' => true])->save();
        $row = DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id);
        $original = $row->first();
        foreach ([
            'reference_id' => 'UNAPPROVED-REPLACEMENT',
            'evidence_sha256' => str_repeat('b', 64),
            'reason_ciphertext' => Crypt::encryptString('Different synthetic internal review note.'),
        ] as $field => $replacement) {
            $verifiedQuery = OcpiProvider::publiclyDiscoverable()->whereKey($provider->id);
            $row->update([$field => $replacement]);
            $this->assertFalse($verifiedQuery->exists());
            $row->update([$field => $original->{$field}]);
        }
        $oldQuery = OcpiProvider::publiclyDiscoverable()->whereKey($provider->id);
        $this->postJson($path, array_replace($this->review(), [
            'reference_id' => 'SYNTHETIC-REF-002', 'expected_revision' => 1,
            'idempotency_key' => 'synthetic-review-key-002',
        ]))->assertCreated();
        $this->assertFalse($oldQuery->exists());
        $this->assertSame(1, OcpiProvider::publiclyDiscoverable()->whereKey($provider->id)->paginate(25)->total());
        Http::assertNothingSent();
    }

    public function test_expired_review_and_suspended_owner_cannot_be_reported_as_current(): void
    {
        [$owner, $admin, $provider, $path] = $this->fixture();
        $this->actingAs($admin)->postJson($path, $this->review())->assertCreated();
        DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
            ->update(['valid_until' => now('UTC')->subDay()->toDateString()]);
        $this->getJson($path)->assertOk()->assertJsonPath('review_valid_for_current_owner', false);
        DB::table('users')->where('id', $owner->id)->update(['account_status' => 'suspended']);
        $this->postJson($path, array_replace($this->review(), ['expected_revision' => 1,
            'idempotency_key' => 'synthetic-second-review-001']))->assertConflict();
        $this->assertDatabaseCount('ocpi_partner_contract_reviews', 1);
        Http::assertNothingSent();
    }
}
