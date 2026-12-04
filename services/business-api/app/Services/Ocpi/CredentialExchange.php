<?php

namespace App\Services\Ocpi;

use App\Models\OcpiProvider;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** One-shot OCPI2.2.1 credentials exchange. Tokens never enter application responses or logs. */
class CredentialExchange
{
    public function configuration(OcpiProvider $p): array
    {
        $c = config('ocpi.connections.'.$p->connection_key);
        abort_unless(is_array($c) && ($c['managed_credentials'] ?? false) === true, 409, 'Managed OCPI credentials are not configured.');
        abort_unless(preg_match('/^[A-Z]{2}$/D', $c['party_country'] ?? '') && preg_match('/^[A-Z0-9]{3}$/D', $c['party_id'] ?? '') && in_array($c['party_role'] ?? null, ['CPO', 'EMSP'], true), 409, 'Approved peer identity is required.');
        app(PartnerClient::class)->connection($p, true);

        return [$c, $this->localConfiguration($p)];
    }

    public function localConfiguration(OcpiProvider $provider): array
    {
        $profile = config('ocpi.connections.'.$provider->connection_key.'.local_credential_profile');
        if ($profile !== null) {
            abort_unless(is_string($profile) && preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $profile), 409);
        }
        $local = $profile === null ? config('ocpi.local_credentials') : config('ocpi.local_credential_profiles.'.$profile);
        abort_unless(is_array($local), 409, 'Approved local OCPI identity is not configured.');
        $this->validateLocal($local);

        return $local;
    }

    private function validateLocal(array $local): void
    {
        $u = parse_url($local['url'] ?? '');
        abort_unless($u && ($u['scheme'] ?? null) === 'https' && isset($u['host']) && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/D', $u['host']) && ! preg_match('/(?:^|\.)(?:localhost|local|internal|invalid)$/D', $u['host']) && ! isset($u['user']) && ! isset($u['pass']) && ! isset($u['query']) && ! isset($u['fragment']) && ($u['port'] ?? 443) === 443 && ($u['path'] ?? '') === '/api/roaming-protocol/versions' && is_array($local['roles'] ?? null) && array_is_list($local['roles']) && count($local['roles']) === 1, 409, 'Approved public OCPI versions URL and one local role are required.');
        $r = $local['roles'][0];
        abort_unless(is_array($r) && preg_match('/^[A-Z]{2}$/D', $r['country_code'] ?? '') && preg_match('/^[A-Z0-9]{3}$/D', $r['party_id'] ?? '') && in_array($r['role'] ?? null, ['CPO', 'EMSP'], true) && is_string($r['business_details']['name'] ?? null) && strlen($r['business_details']['name']) >= 1 && strlen($r['business_details']['name']) <= 100, 409, 'Configured local OCPI business identity is required.');
    }

    public function configurationHash(OcpiProvider $p): string
    {
        [$c, $local] = $this->configuration($p);

        // Preserve every existing outbound fingerprint across the additive enrollment upgrade.
        $identity = [$p->connection_key, rtrim($c['origin'], '/'), $c['versions_path'] ?? '/ocpi/versions', $c['party_country'], $c['party_id'], $c['party_role'], hash('sha256', (string) ($c['authorization_token'] ?? ''))];
        if (($c['registration_direction'] ?? 'outbound') === 'incoming') {
            $identity[] = ['incoming', hash('sha256', (string) ($c['inbound_authorization_token'] ?? ''))];
        }
        $receivers = $this->receiverModules($p);
        if ($receivers !== []) {
            $identity[] = ['receiver_modules', $receivers];
        }
        if (($c['cpo_catalog'] ?? null) !== null) {
            $identity[] = ['cpo_catalog', app(CpoCatalogContract::class)->approved($p)];
        }
        if (($c['test_commands'] ?? false) === true) {
            abort_unless(is_string($c['test_command_contract'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $c['test_command_contract']), 409);
            $identity[] = ['sandbox_commands', $c['test_command_contract']];
        }
        if (($c['test_reservations'] ?? false) === true) {
            abort_unless(($c['test_commands'] ?? false) === true && is_string($c['test_reservation_contract'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $c['test_reservation_contract']), 409);
            $identity[] = ['sandbox_reservations', $c['test_reservation_contract']];
        }
        $identity[] = $local;

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    /** Explicit, server-approved CPO -> EMSP data reception; no command or billing authority. */
    public function receiverModules(OcpiProvider $p): array
    {
        [$c, $local] = $this->configuration($p);
        $modules = $c['incoming_modules'] ?? [];
        abort_unless(is_array($modules) && array_is_list($modules) && count($modules) <= 4 && count(array_unique($modules, SORT_REGULAR)) === count($modules), 409);
        foreach ($modules as $module) {
            abort_unless(is_string($module) && in_array($module, ['locations', 'tariffs', 'sessions', 'cdrs'], true), 409);
        }
        if ($modules !== []) {
            abort_unless($c['party_role'] === 'CPO' && $local['roles'][0]['role'] === 'EMSP', 409);
        }
        sort($modules, SORT_STRING);

        return $modules;
    }

    public function localPayload(string $token, OcpiProvider $provider): array
    {
        $local = $this->localConfiguration($provider);
        $r = $local['roles'][0];

        return ['token' => $token, 'url' => $local['url'], 'roles' => [['role' => $r['role'], 'country_code' => $r['country_code'], 'party_id' => $r['party_id'], 'business_details' => ['name' => $r['business_details']['name']]]]];
    }

    public function validatePeer(OcpiProvider $p, array $body): array
    {
        [$c] = $this->configuration($p);
        abort_unless(is_string($body['token'] ?? null) && preg_match('/^[\x21-\x7e]{1,64}$/D', $body['token']) && is_string($body['url'] ?? null) && is_array($body['roles'] ?? null) && array_is_list($body['roles']) && count($body['roles']) === 1, 409, 'Peer credentials or identity are invalid.');
        $url = app(PartnerClient::class)->guardedUrl($p, $body['url']);
        $role = $body['roles'][0];
        abort_unless(is_array($role) && $url === rtrim($c['origin'], '/').($c['versions_path'] ?? '/ocpi/versions') && ($role['country_code'] ?? null) === $c['party_country'] && ($role['party_id'] ?? null) === $c['party_id'] && ($role['role'] ?? null) === $c['party_role'], 409, 'Peer credentials escaped the approved source identity.');

        return ['token' => $body['token']];
    }

    /** Rotation must replace the remote credential as well as our local
     * credential. A reused remote token cannot prove a fresh generation. */
    public function assertFreshRemoteToken(object $link, string $candidate): void
    {
        try {
            $previous = Crypt::decryptString($link->remote_token_ciphertext);
        } catch (Throwable) {
            abort(409, 'Existing credential material requires reconciliation.');
        }
        abort_unless(is_string($previous) && $previous !== ''
            && ! hash_equals($previous, $candidate), 409,
            'Rotation requires a fresh peer credential.');
    }

    /** A credentials response timestamp is OCPI UTC evidence, never relative time. */
    private function validPeerTimestamp(mixed $value): bool
    {
        if (! is_string($value)
            || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z?$/D', $value)
            || str_starts_with($value, '0000-')) {
            return false;
        }
        $format = '!Y-m-d\TH:i:s'
            .(str_contains($value, '.') ? '.u' : '')
            .(str_ends_with($value, 'Z') ? '\Z' : '');
        $date = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'));

        return $date !== false && \DateTimeImmutable::getLastErrors() === false;
    }

    /** Verify credential peer replies against this exact one-shot request. */
    private function verifyCredentialTrace(Response $response, array $sent): void
    {
        $peer = $response->toPsrResponse();
        $request = $peer->hasHeader('X-Request-ID');
        $correlation = $peer->hasHeader('X-Correlation-ID');
        if (! $request && ! $correlation && app()->environment(['local', 'testing'])) {
            // Headerless legacy fixtures are compatible only outside production.
            return;
        }
        if (! $request || ! $correlation
            || ! hash_equals($sent['X-Request-ID'], $peer->getHeaderLine('X-Request-ID'))
            || ! hash_equals($sent['X-Correlation-ID'], $peer->getHeaderLine('X-Correlation-ID'))) {
            throw new OcpiException('Unverified partner credentials transport trace.');
        }
    }

    private function wire(OcpiProvider $p, string $url, string $encodedToken, string $method = 'GET', ?array $body = null, ?object $peerLink = null): array
    {
        $current = OcpiProvider::findOrFail($p->id);
        abort_unless($current->authorized && $current->owner_id === $p->owner_id && $current->connection_key === $p->connection_key && $current->authorization_revision === $p->authorization_revision, 409, 'Partner authority changed before transport.');
        if ($peerLink) {
            $currentLink = DB::table('ocpi_credential_links')->where('id', $peerLink->id)->first();
            abort_unless(User::whereKey($p->owner_id)->where('role', 'vendor')->where('account_status', 'active')->exists()
                && $currentLink && $currentLink->owner_id === $p->owner_id
                && $this->sameLink($peerLink, $currentLink)
                && ($currentLink->state === 'active' || ($currentLink->state === 'awaiting_registration'
                    && $currentLink->bootstrap_expires_at && CarbonImmutable::parse($currentLink->bootstrap_expires_at)->isFuture()))
                && hash_equals($peerLink->configuration_hash, $currentLink->configuration_hash)
                && hash_equals($peerLink->configuration_hash, $this->configurationHash($current)), 401);
        }
        $url = app(PartnerClient::class)->guardedUrl($p, $url);
        try {
            $trace = ['X-Request-ID' => (string) Str::uuid(), 'X-Correlation-ID' => (string) Str::uuid()];
            $response = Http::connectTimeout(5)->timeout(20)->withoutRedirecting()->withOptions(['stream' => true])->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Token '.$encodedToken] + $trace)->send($method, $url, $body === null ? [] : ['json' => $body]);
            $stream = $response->toPsrResponse()->getBody();
            if (! $response->successful()) {
                $stream->close();
                throw new OcpiException('Partner credential HTTP request failed.');
            }
            $text = BoundedPartnerBody::read($stream, 65536);
            $this->verifyCredentialTrace($response, $trace);
            // Credentials and version discovery are single-response resources.
            // Do not consume an incomplete advertisement or partial receipt.
            if ($response->toPsrResponse()->hasHeader('Link')) {
                throw new OcpiException('Unexpected continuation on credentials resource.');
            }
            $reply = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
            abort_unless(is_array($reply) && ($reply['status_code'] ?? null) === 1000 && $this->validPeerTimestamp($reply['timestamp'] ?? null) && ($method === 'DELETE' || array_key_exists('data', $reply)), 503);

            return $reply;
        } catch (Throwable) {
            throw new OcpiException('Partner credentials request failed; private transport details are withheld.');
        }
    }

    public function endpoint(OcpiProvider $p, string $token, ?object $peerLink = null, ?Closure $guard = null): string
    {
        [$c] = $this->configuration($p);
        if ($guard !== null) {
            $guard();
        }
        $versions = $this->wire($p, $c['versions_path'] ?? '/ocpi/versions', $token, peerLink: $peerLink)['data'];
        if ($guard !== null) {
            $guard();
        }
        abort_unless(is_array($versions) && array_is_list($versions) && count($versions) <= 20, 409, 'Invalid peer versions.');
        $v = array_values(array_filter($versions, fn ($x) => is_array($x) && ($x['version'] ?? null) === '2.2.1'));
        abort_unless(count($v) === 1 && is_string($v[0]['url'] ?? null), 409, 'A unique OCPI2.2.1 advertisement is required.');
        $details = $this->wire($p, $v[0]['url'], $token, peerLink: $peerLink)['data'];
        if ($guard !== null) {
            $guard();
        }
        abort_unless(is_array($details) && ($details['version'] ?? null) === '2.2.1'
            && is_array($details['endpoints'] ?? null) && array_is_list($details['endpoints'])
            && count($details['endpoints']) <= 30, 409);
        $endpoints = array_values(array_filter($details['endpoints'], fn ($e) => is_array($e) && ($e['identifier'] ?? null) === 'credentials' && ($e['role'] ?? null) === 'RECEIVER'));
        abort_unless(count($endpoints) === 1 && is_string($endpoints[0]['url'] ?? null), 409, 'Unique peer credentials receiver is required.');

        return app(PartnerClient::class)->guardedUrl($p, $endpoints[0]['url']);
    }

    /** Compare the source generation and all credential authority bytes, never only its state label. */
    public function sameLink(?object $expected, ?object $current): bool
    {
        if ($expected === null || $current === null) {
            return $expected === $current;
        }
        foreach (['id', 'provider_id', 'owner_id', 'generation', 'state', 'configuration_hash',
            'bootstrap_hash', 'bootstrap_expires_at', 'local_token_digest', 'local_token_ciphertext', 'remote_token_ciphertext'] as $field) {
            if ($expected->$field !== $current->$field) {
                return false;
            }
        }

        return true;
    }

    private function assertClaim(object $row, array $expected, bool $operation = false): void
    {
        foreach ($expected as $field => $value) {
            $matches = $field === 'attempted_at'
                ? StoredSourceTimestamp::matches($row->$field, $value)
                : $value === $row->$field;
            abort_unless($matches, 409, 'Credential claim changed; manual source reconciliation is required.');
        }
        if ($operation) {
            $attempt = StoredSourceTimestamp::parse($row->attempted_at);
            abort_unless($attempt !== null && $attempt <= now('UTC') && $row->completed_at === null, 409);
        }
    }

    public function exchange(OcpiProvider $p, int $actor, array $v, ?User $requestActor = null): array
    {
        $approval = clone ($requestActor ?? User::findOrFail($actor));
        abort_unless($approval->id === $actor, 403);
        app(AdminCredentialApproval::class)->current($approval);
        $hash = hash('sha256', json_encode([$v['action'], $v['reason']], JSON_THROW_ON_ERROR));
        $old = DB::table('ocpi_credential_operations')->where('provider_id', $p->id)->where('idempotency_key', $v['idempotency_key'])->first();
        if ($old) {
            abort_unless(hash_equals($old->payload_hash, $hash), 409, 'Operation identity is bound to its original payload.');

            return $this->operation($old);
        }
        $reviewAuthority = ContractAuthorizationGate::credentialAuthority($p, $v['action']);
        [$c] = $this->configuration($p);
        $configuration = $this->configurationHash($p);
        $client = app(PartnerClient::class);
        abort_unless($p->authorized && ($v['action'] === 'unregister' || $p->authorization_revision < PHP_INT_MAX) && User::whereKey($p->owner_id)->where('role', 'vendor')->when($v['action'] !== 'unregister', fn ($q) => $q->where('account_status', 'active'))->exists(), 409);
        $link = DB::table('ocpi_credential_links')->where('provider_id', $p->id)->first();
        abort_unless($v['action'] !== 'register' || ($c['registration_direction'] ?? 'outbound') === 'outbound', 409, 'This connection requires incoming partner enrollment.');
        $bootstrap = (string) ($c['authorization_token'] ?? '');
        $rawBootstrap = base64_decode($bootstrap, true);
        if ($v['action'] === 'register') {
            abort_unless(is_string($rawBootstrap) && preg_match('/^[\x21-\x7e]{1,64}$/D', $rawBootstrap) && base64_encode($rawBootstrap) === $bootstrap, 409, 'Managed bootstrap credentials must be OCPI Base64 encoded.');
        }
        if ($v['action'] === 'register') {
            abort_unless(! $link || in_array($link->state, ['revoked', 'unregistered'], true), 409, 'An unresolved or active credentials exchange already exists.');
            abort_unless(! $link || ! hash_equals($link->bootstrap_hash, hash('sha256', $bootstrap)), 409, 'A fresh operator-provisioned bootstrap credential is required.');
            $token = $bootstrap;
        } else {
            abort_unless($link && $link->state === 'active', 409, 'Current active managed credentials are required.');
            if ($v['action'] === 'rotate') {
                // A generation must have both intact credentials before
                // granting new authority. Unregister remains reduction-only.
                try {
                    $local = Crypt::decryptString($link->local_token_ciphertext);
                    $intact = is_string($link->local_token_digest)
                        && preg_match('/^[\x21-\x7e]{1,64}$/D', $local)
                        && hash_equals($link->local_token_digest, hash('sha256', $local));
                } catch (Throwable) {
                    $intact = false;
                }
                abort_unless($intact && $link->generation >= 1 && $link->generation < 2147483647,
                    409, 'Current credential generation requires reconciliation.');
            }
            $token = $client->connection($p)['authorization_token'];
        }
        // Read-only discovery also transmits a credential. Do not issue a
        // second request after a changed approval, peer or source generation.
        $guard = function () use ($p, $approval, $configuration, $link, $v, $reviewAuthority) {
            app(AdminCredentialApproval::class)->current($approval);
            $current = OcpiProvider::findOrFail($p->id);
            $this->unchanged($p, $current, $configuration, $v['action'] === 'unregister');
            ContractAuthorizationGate::assertCredentialAuthority($current, $v['action'], $reviewAuthority);
            $latest = DB::table('ocpi_credential_links')->where('provider_id', $p->id)->first();
            abort_unless($this->sameLink($link, $latest), 409, 'Credential state changed during discovery.');
        };
        $endpoint = $this->endpoint($p, $token, guard: $guard);
        $localToken = bin2hex(random_bytes(32));
        $payload = $v['action'] === 'unregister' ? null : $this->localPayload($localToken, $p);
        $version = $v['action'] === 'unregister' && ($link->generation ?? 0) === 2147483647 ? 2147483647 : (int) ($link->generation ?? 0) + 1;
        abort_unless($version <= 2147483647, 409, 'Credential generation exhausted.');
        $capsule = json_encode(['endpoint' => $endpoint, 'method' => ['register' => 'POST', 'rotate' => 'PUT', 'unregister' => 'DELETE'][$v['action']], 'body' => $payload], JSON_THROW_ON_ERROR);
        $expectedOperation = [
            'provider_id' => $p->id, 'actor_id' => $actor, 'generation' => $version,
            'action' => $v['action'], 'idempotency_key' => $v['idempotency_key'], 'payload_hash' => $hash,
            'reason' => Crypt::encryptString($v['reason']), 'source_payload_ciphertext' => Crypt::encryptString($capsule),
            'source_payload_hash' => hash('sha256', $capsule), 'state' => 'dispatching',
            'attempted_at' => now('UTC')->format('Y-m-d H:i:s'),
        ];
        $expectedLink = [
            'provider_id' => $p->id, 'owner_id' => $p->owner_id, 'generation' => $version,
            'state' => 'dispatching', 'configuration_hash' => $configuration,
            'bootstrap_hash' => $v['action'] === 'register' ? hash('sha256', $bootstrap) : $link->bootstrap_hash,
            'local_token_digest' => $payload ? hash('sha256', $localToken) : null,
            'local_token_ciphertext' => Crypt::encryptString($localToken),
            'remote_token_ciphertext' => $link->remote_token_ciphertext ?? null,
        ];
        $opId = DB::transaction(function () use ($p, $v, $configuration, $link, $expectedOperation, $expectedLink, $approval, $reviewAuthority) {
            app(AdminCredentialApproval::class)->current($approval, true);
            $current = OcpiProvider::whereKey($p->id)->lockForUpdate()->firstOrFail();
            $this->unchanged($p, $current, $configuration, $v['action'] === 'unregister');
            ContractAuthorizationGate::assertCredentialAuthority($current, $v['action'], $reviewAuthority);
            $existing = DB::table('ocpi_credential_links')->where('provider_id', $p->id)->lockForUpdate()->first();
            abort_unless($this->sameLink($link, $existing), 409, 'Credential state changed before dispatch.');
            abort_if(DB::table('ocpi_credential_operations')->where('provider_id', $p->id)->where('idempotency_key', $v['idempotency_key'])->exists(), 409);
            $id = DB::table('ocpi_credential_operations')->insertGetId($expectedOperation + [
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ocpi_credential_links')->updateOrInsert(['provider_id' => $p->id], $expectedLink + [
                'created_at' => $link->created_at ?? now(), 'updated_at' => now(),
            ]);

            return $id;
        }, 3);
        try {
            DB::transaction(function () use ($p, $configuration, $opId, $token, $endpoint, $payload, $v, $localToken, $approval, $expectedOperation, $expectedLink, $reviewAuthority) {
                app(AdminCredentialApproval::class)->current($approval, true);
                $current = OcpiProvider::whereKey($p->id)->lockForUpdate()->firstOrFail();
                $this->unchanged($p, $current, $configuration, $v['action'] === 'unregister');
                ContractAuthorizationGate::assertCredentialAuthority($current, $v['action'], $reviewAuthority);
                $op = DB::table('ocpi_credential_operations')->where('id', $opId)->lockForUpdate()->firstOrFail();
                $link = DB::table('ocpi_credential_links')->where('provider_id', $p->id)->lockForUpdate()->firstOrFail();
                $this->assertClaim($op, $expectedOperation, true);
                $this->assertClaim($link, $expectedLink);
                // bounded one-shot transport under the provider authority lock;
                // no transaction retry can replay a device/partner mutation.
                $serialized = Crypt::decryptString($op->source_payload_ciphertext);
                abort_unless(hash_equals($op->source_payload_hash, hash('sha256', $serialized)), 409);
                $owned = json_decode($serialized, true, flags: JSON_THROW_ON_ERROR);
                abort_unless($owned === ['endpoint' => $endpoint, 'method' => ['register' => 'POST', 'rotate' => 'PUT', 'unregister' => 'DELETE'][$v['action']], 'body' => $payload], 409);
                $reply = $this->wire($p, $owned['endpoint'], $token, $owned['method'], $owned['body']);
                $peer = $v['action'] === 'unregister' ? null : $this->validatePeer($p, is_array($reply['data'] ?? null) ? $reply['data'] : []);
                if ($peer !== null) {
                    // Neither the credential authorizing this exchange nor
                    // the newly generated local secret may be reflected back
                    // as the independently issued peer credential.
                    abort_unless(! hash_equals($token, base64_encode($peer['token']))
                        && ! hash_equals($localToken, $peer['token']), 409,
                        'Peer must issue independent credential material.');
                    if ($v['action'] === 'rotate') {
                        $this->assertFreshRemoteToken($link, $peer['token']);
                    }
                }
                // No acknowledged receipt can activate a changed claim, even
                // when a syntactically valid partner response has arrived.
                app(AdminCredentialApproval::class)->current($approval, true);
                $current = OcpiProvider::whereKey($p->id)->lockForUpdate()->firstOrFail();
                $this->unchanged($p, $current, $configuration, $v['action'] === 'unregister');
                ContractAuthorizationGate::assertCredentialAuthority($current, $v['action'], $reviewAuthority);
                $op = DB::table('ocpi_credential_operations')->where('id', $opId)->lockForUpdate()->firstOrFail();
                $link = DB::table('ocpi_credential_links')->where('provider_id', $p->id)->lockForUpdate()->firstOrFail();
                $this->assertClaim($op, $expectedOperation, true);
                $this->assertClaim($link, $expectedLink);
                DB::table('ocpi_credential_links')->where('id', $link->id)->update(['state' => $peer ? 'active' : 'unregistered', 'local_token_digest' => $peer ? hash('sha256', $localToken) : null, 'local_token_ciphertext' => $peer ? Crypt::encryptString($localToken) : null, 'remote_token_ciphertext' => $peer ? Crypt::encryptString($peer['token']) : null, 'exchanged_at' => now(), 'updated_at' => now()]);
                $current->update(['version' => null, 'endpoints' => null, 'negotiated_at' => null, 'authorization_revision' => $current->authorization_revision < PHP_INT_MAX ? $current->authorization_revision + 1 : PHP_INT_MAX]);
                DB::table('ocpi_credential_operations')->where('id', $opId)->update(['state' => 'acknowledged', 'completed_at' => now(), 'updated_at' => now()]);
                DB::table('audit_events')->insert(['actor_id' => $op->actor_id, 'action' => 'ocpi.credentials_'.$v['action'], 'subject' => (string) $p->id, 'created_at' => now()]);
            });
        } catch (Throwable) {
            DB::transaction(function () use ($opId, $p, $version) {
                OcpiProvider::whereKey($p->id)->lockForUpdate()->firstOrFail();
                DB::table('ocpi_credential_operations')->where('id', $opId)->where('provider_id', $p->id)->where('state', 'dispatching')->update(['state' => 'outcome_unknown', 'updated_at' => now()]);
                DB::table('ocpi_credential_links')->where('provider_id', $p->id)->where('generation', $version)->where('state', 'dispatching')->update(['state' => 'outcome_unknown', 'local_token_digest' => null, 'updated_at' => now()]);
            });
        }

        return $this->operation(DB::table('ocpi_credential_operations')->where('id', $opId)->first());
    }

    private function unchanged(OcpiProvider $original, OcpiProvider $current, string $configuration, bool $unregister = false): void
    {
        abort_unless($current->authorized && $current->owner_id === $original->owner_id && $current->connection_key === $original->connection_key && $current->authorization_revision === $original->authorization_revision && ($unregister || $current->authorization_revision < PHP_INT_MAX) && User::whereKey($current->owner_id)->where('role', 'vendor')->when(! $unregister, fn ($q) => $q->where('account_status', 'active'))->exists() && hash_equals($configuration, $this->configurationHash($current)), 409, 'Partner authority changed; exchange was fenced.');
    }

    public function operation(object $row): array
    {
        return array_intersect_key((array) $row, array_flip(['id', 'generation', 'action', 'state', 'attempted_at', 'completed_at', 'created_at']));
    }
}
