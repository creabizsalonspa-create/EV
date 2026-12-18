<?php

namespace App\Services\Ocpi;

use App\Models\OcpiProvider;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class CpoTokenReceiver
{
    public const TYPES = ['AD_HOC_USER', 'APP_USER', 'OTHER', 'RFID'];

    public function __construct(
        private CredentialExchange $credentials,
        private RecordNormalizer $normalizer,
    ) {}

    public function configured(OcpiProvider $provider): bool
    {
        $connection = config('ocpi.connections.'.$provider->connection_key);
        $contract = $connection['test_token_receiver_contract'] ?? null;

        return app()->environment(['local', 'testing'])
            && ($connection['environment'] ?? null) === 'sandbox'
            && ($connection['managed_credentials'] ?? false) === true
            && ($connection['party_role'] ?? null) === 'EMSP'
            && is_string($contract)
            && preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $contract)
            && $this->credentials->localConfiguration($provider)['roles'][0]['role'] === 'CPO';
    }

    public function exchange(OcpiProvider $provider, object $link, string $method, array $identity, array $body, array $headers): ?array
    {
        return DB::transaction(function () use ($provider, $link, $method, $identity, $body, $headers) {
            $owner = User::whereKey($provider->owner_id)->lockForUpdate()->first();
            $current = OcpiProvider::whereKey($provider->id)->lockForUpdate()->first();
            $active = DB::table('ocpi_credential_links')->where('provider_id', $provider->id)->lockForUpdate()->first();
            abort_unless($owner && $owner->role === 'vendor' && $owner->account_status === 'active'
                && $current && $current->owner_id === $provider->owner_id
                && $current->connection_key === $provider->connection_key
                && $current->authorized && $current->version === '2.2.1'
                && $current->authorization_revision === $provider->authorization_revision
                && $active && $active->state === 'active'
                && $this->credentials->sameLink($link, $active)
                && hash_equals($active->configuration_hash, $this->credentials->configurationHash($current)), 401);
            abort_unless($this->configured($current) && ContractAuthorizationGate::permits($current, $owner), 403);
            [$connection, $local] = $this->credentials->configuration($current);
            $role = $local['roles'][0];
            abort_unless($identity['country_code'] === $connection['party_country']
                && $identity['party_id'] === $connection['party_id'], 403);
            foreach ([
                'ocpi-from-country-code' => $identity['country_code'],
                'ocpi-from-party-id' => $identity['party_id'],
                'ocpi-to-country-code' => $role['country_code'],
                'ocpi-to-party-id' => $role['party_id'],
            ] as $header => $expected) {
                abort_unless(! isset($headers[$header]) || $headers[$header] === [$expected], 403);
            }
            $key = [
                'provider_id' => $current->id,
                'source_key' => $this->normalizer->hash([
                    $owner->id, $current->connection_key, $connection['test_token_receiver_contract'],
                    $identity['country_code'], $identity['party_id'], $role['country_code'], $role['party_id'],
                ]),
                'identity_key' => $this->normalizer->hash([strtoupper($identity['uid']), $identity['type']]),
            ];
            $query = DB::table('ocpi_cpo_received_tokens')->where($key);
            $stored = $query->first();
            abort_if(! $stored && $method !== 'PUT', 404);
            $scope = $this->normalizer->hash($key);
            $token = [];
            if ($stored) {
                $envelope = json_decode(Crypt::decryptString($stored->ciphertext), true, flags: JSON_THROW_ON_ERROR);
                $token = $envelope['token'] ?? null;
                abort_unless(($envelope['scope'] ?? null) === $scope
                    && is_array($token) && hash_equals($stored->payload_hash, $this->normalizer->hash($token))
                    && ($token['last_updated'] ?? null) === $stored->source_updated_at, 409);
            }
            if ($method === 'GET') {
                return $token;
            }
            abort_unless(array_key_exists('last_updated', $body), 400);
            $updated = $this->validated($method === 'PATCH' ? array_replace($token, $body) : $body, $identity);
            $hash = $this->normalizer->hash($updated);
            if ($stored && $updated['last_updated'] === $stored->source_updated_at) {
                abort_unless(hash_equals($stored->payload_hash, $hash), 409);

                return null;
            }
            abort_if($stored && $updated['last_updated'] < $stored->source_updated_at, 409);
            $data = [
                'source_updated_at' => $updated['last_updated'],
                'payload_hash' => $hash,
                'ciphertext' => Crypt::encryptString(json_encode(['scope' => $scope, 'token' => $updated], JSON_THROW_ON_ERROR)),
            ];
            if ($stored) {
                $query->update($data);
            } else {
                abort_if(DB::table('ocpi_cpo_received_tokens')->where('provider_id', $current->id)->count() >= 5000, 409);
                DB::table('ocpi_cpo_received_tokens')->insert($key + $data);
            }

            return null;
        }, 3);
    }

    private function validated(array $data, array $identity): array
    {
        $rules = [
            'country_code' => 'required|string|size:2',
            'party_id' => 'required|string|size:3',
            'uid' => 'required|string|max:36',
            'type' => 'required|in:'.implode(',', self::TYPES),
            'contract_id' => 'required|string|max:36',
            'visual_number' => 'sometimes|string|max:64',
            'issuer' => 'required|string|max:64',
            'group_id' => 'sometimes|string|max:36',
            'valid' => 'required|boolean',
            'whitelist' => 'required|in:ALWAYS,ALLOWED,ALLOWED_OFFLINE,NEVER',
            'language' => 'sometimes|regex:/^[a-z]{2}$/D',
            'default_profile_type' => 'sometimes|in:CHEAP,FAST,GREEN,REGULAR',
            'energy_contract' => 'sometimes|array:supplier_name,contract_id|required_array_keys:supplier_name',
            'energy_contract.supplier_name' => 'required_with:energy_contract|string|max:64',
            'energy_contract.contract_id' => 'sometimes|string|max:64',
            'last_updated' => 'required|string|max:27',
        ];
        $rootFields = array_filter(array_keys($rules), static fn (string $field) => ! str_contains($field, '.'));
        abort_if(array_diff(array_keys($data), $rootFields) !== [], 400);
        abort_if(Validator::make($data, $rules)->fails() || ! is_bool($data['valid']), 400);
        abort_unless($data['country_code'] === $identity['country_code']
            && $data['party_id'] === $identity['party_id']
            && strcasecmp($data['uid'], $identity['uid']) === 0
            && $data['type'] === $identity['type'], 403);
        $textFields = array_merge($data, array_values($data['energy_contract'] ?? []));
        foreach (array_filter($textFields, 'is_string') as $value) {
            abort_if(preg_match('/[\x00-\x1f\x7f]/', $value), 400);
        }

        $source = $data['last_updated'];
        abort_unless(preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?Z?$/D', $source, $parts)
            && ! str_starts_with($source, '0000'), 400);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u',
            $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0'), new DateTimeZone('UTC'));
        abort_unless($parsed && DateTimeImmutable::getLastErrors() === false && $parsed <= now()->addMinutes(5), 400);
        $data['last_updated'] = $parsed->format('Y-m-d\TH:i:s.u\Z');

        return $data;
    }
}
