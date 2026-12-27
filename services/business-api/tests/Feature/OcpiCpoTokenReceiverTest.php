<?php

namespace Tests\Feature;

use App\Models\OcpiProvider;
use App\Models\User;
use App\Services\Ocpi\CredentialExchange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OcpiCpoTokenReceiverTest extends TestCase
{
    use RefreshDatabase;

    private const PROTOCOL = '/api/roaming-protocol/2.2.1';

    private const TOKEN = self::PROTOCOL.'/cpo/tokens/NL/ABC/TEST-123';

    private function peer(string $key): array
    {
        config([
            'ocpi.local_credentials' => [
                'url' => 'https://platform.example/api/roaming-protocol/versions',
                'roles' => [[
                    'role' => 'CPO', 'country_code' => 'AE', 'party_id' => 'EVX',
                    'business_details' => ['name' => 'Synthetic CPO'],
                ]],
            ],
            'ocpi.connections.'.$key => [
                'managed_credentials' => true, 'origin' => 'https://peer.example',
                'authorization_token' => base64_encode('SYNTHETIC-BOOTSTRAP'),
                'party_country' => 'NL', 'party_id' => 'ABC', 'party_role' => 'EMSP',
                'environment' => 'sandbox', 'test_token_receiver_contract' => 'synthetic-contract-'.$key,
            ],
        ]);
        $vendor = User::factory()->create(['role' => 'vendor', 'account_status' => 'active']);
        $provider = OcpiProvider::create([
            'owner_id' => $vendor->id, 'connection_key' => $key, 'name' => 'Synthetic eMSP',
            'authorized' => true, 'version' => '2.2.1', 'endpoints' => [],
        ]);
        $token = Str::random(32);
        DB::table('ocpi_credential_links')->insert([
            'provider_id' => $provider->id, 'owner_id' => $vendor->id, 'generation' => 1, 'state' => 'active',
            'configuration_hash' => app(CredentialExchange::class)->configurationHash($provider),
            'bootstrap_hash' => hash('sha256', base64_encode('SYNTHETIC-BOOTSTRAP')),
            'local_token_digest' => hash('sha256', $token), 'local_token_ciphertext' => Crypt::encryptString($token),
            'remote_token_ciphertext' => Crypt::encryptString('SYNTHETIC-REMOTE-TOKEN'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$provider, ['Authorization' => 'Token '.base64_encode($token)]];
    }

    private function token(array $changes = []): array
    {
        return $changes + [
            'country_code' => 'NL', 'party_id' => 'ABC', 'uid' => 'TEST-123',
            'type' => 'RFID', 'contract_id' => 'TEST-PRIVATE-REFERENCE', 'issuer' => 'Synthetic issuer',
            'valid' => true, 'whitelist' => 'NEVER', 'last_updated' => now()->subMinute()->toISOString(),
            'language' => 'nl', 'energy_contract' => ['supplier_name' => 'Synthetic energy supplier'],
        ];
    }

    public function test_receiver_negotiation_and_durable_token_lifecycle(): void
    {
        Http::fake();
        [, $headers] = $this->peer('alpha');
        $this->getJson(self::PROTOCOL, $headers)->assertOk()->assertJsonFragment([
            'identifier' => 'tokens', 'role' => 'RECEIVER',
            'url' => 'https://platform.example/api/roaming-protocol/2.2.1/cpo/tokens',
        ]);
        $this->getJson(self::TOKEN, $headers)->assertNotFound();
        $this->patchJson(self::TOKEN, ['valid' => false, 'last_updated' => now()->toISOString()], $headers)->assertNotFound();

        $body = $this->token();
        $this->putJson(self::TOKEN, $body, $headers)->assertOk()->assertJsonPath('status_code', 1000)->assertJsonPath('data', null);
        $before = DB::table('ocpi_cpo_received_tokens')->first();
        $this->assertStringNotContainsString('TEST-PRIVATE-REFERENCE', $before->ciphertext);
        $this->putJson(self::TOKEN, $body, $headers)->assertOk();
        $this->assertSame($before->ciphertext, DB::table('ocpi_cpo_received_tokens')->value('ciphertext'));
        $this->putJson(self::TOKEN, ['valid' => false] + $body, $headers)->assertConflict();
        $this->patchJson(self::TOKEN, ['valid' => false], $headers)->assertBadRequest();

        $patch = ['valid' => false, 'last_updated' => now()->toISOString()];
        $this->patchJson(self::TOKEN, $patch, $headers)->assertOk();
        $this->getJson(str_replace('TEST-123', 'test-123', self::TOKEN), $headers)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.valid', false)->assertJsonPath('data.contract_id', 'TEST-PRIVATE-REFERENCE')
            ->assertJsonPath('data.energy_contract.supplier_name', 'Synthetic energy supplier');
        $this->putJson(self::TOKEN, $body, $headers)->assertConflict();

        $appUrl = self::TOKEN.'?type=APP_USER';
        $this->putJson($appUrl, ['type' => 'APP_USER'] + $body, $headers)->assertOk();
        $this->getJson($appUrl, $headers)->assertOk()->assertJsonPath('data.valid', true);
        $this->getJson(self::TOKEN, $headers)->assertOk()->assertJsonPath('data.valid', false);
        $this->deleteJson(self::TOKEN, [], $headers)->assertMethodNotAllowed();
        $this->assertDatabaseCount('ocpi_cpo_received_tokens', 2);
        $this->assertDatabaseCount('charging_sessions', 0);
        Http::assertNothingSent();
    }

    public function test_receiver_rejects_foreign_scope_and_fences_retired_authority(): void
    {
        [$provider, $headers] = $this->peer('alpha');
        [, $other] = $this->peer('beta');
        $this->putJson(self::TOKEN, $this->token(), $headers)->assertOk();
        $this->getJson(self::TOKEN, $other)->assertNotFound();
        $this->getJson(self::TOKEN)->assertUnauthorized();
        $this->getJson(str_replace('/NL/ABC/', '/NL/XYZ/', self::TOKEN), $headers)->assertForbidden();
        $this->getJson(self::TOKEN, $headers + ['OCPI-from-party-id' => 'XYZ'])->assertForbidden();
        $this->getJson(self::TOKEN.'?type=RFID&type=APP_USER', $headers)->assertBadRequest();
        $this->putJson(self::TOKEN, $this->token(['uid' => 'TEST-OTHER']), $headers)->assertForbidden();
        $this->putJson(self::TOKEN, $this->token(['valid' => '1']), $headers)->assertBadRequest();
        $this->putJson(self::TOKEN, $this->token(['last_updated' => '2026-02-31T00:00:00Z']), $headers)->assertBadRequest();

        config(['ocpi.contract_review_authorization_required' => true]);
        $this->getJson(self::TOKEN, $headers)->assertForbidden();
        config(['ocpi.contract_review_authorization_required' => false, 'ocpi.connections.alpha.environment' => 'production']);
        $this->getJson(self::PROTOCOL, $headers)->assertOk()->assertJsonCount(1, 'data.endpoints')
            ->assertJsonPath('data.endpoints.0.identifier', 'credentials');
        $this->getJson(self::TOKEN, $headers)->assertForbidden();
        config(['ocpi.connections.alpha.environment' => 'sandbox']);
        $provider->update(['authorized' => false]);
        $this->getJson(self::TOKEN, $headers)->assertUnauthorized();
        $this->assertDatabaseCount('ocpi_cpo_received_tokens', 1);
        $this->assertDatabaseCount('charging_sessions', 0);
    }
}
