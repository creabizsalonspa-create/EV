<?php

namespace App\Services\Charging;

use App\Models\Charging\RiderAccessToken;
use App\Models\User;
use App\Models\VendorOps\VendorCompany;
use App\Services\VendorOps\VendorAccess;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** Source identity is immutable; publication uses observed JSON compare-and-set. */
class RiderSourceProvisioner
{
    private function sourceAuthority(?array $expected = null): array
    {
        abort_unless(config('csms.rider_enabled') && config('csms.session_bridge_enabled') && app()->environment(['local', 'testing']), 503, 'Local rider source adapter is not configured.');
        $client = (string) config('csms.rider_client_id');
        $secret = (string) config('csms.rider_client_secret');
        $credential = RiderServiceCredential::fingerprint($client, $secret);
        abort_unless($credential !== null, 503, 'Rider service credential is unavailable.');
        RiderServiceCredential::requireActive($secret);
        $url = app(CsmsGraphqlTransport::class)->requireApproved();
        $authority = [
            $url, (string) config('csms.graphql_secret'),
            (string) config('csms.rider_source_api_url'),
            $secret,
            (string) config('csms.rider_callback_url'),
            $credential,
        ];
        abort_unless($expected === null || $authority === $expected, 409, 'Rider source changed during inspection.');

        return $authority;
    }

    private function graph(string $query, array $variables, ?array $authority = null): array
    {
        $url = $authority === null ? app(CsmsGraphqlTransport::class)->requireApproved() : $this->sourceAuthority($authority)[0];
        $key = $authority[1] ?? (string) config('csms.graphql_secret');
        abort_unless(strlen($key) >= 32, 503, 'Authenticated source is unavailable.');
        try {
            $r = Http::timeout(10)->withoutRedirecting()->withHeaders(['x-hasura-admin-secret' => $key])->post($url, compact('query', 'variables'));
            $body = $r->body();
        } catch (Throwable) {
            abort(503, 'Source outcome requires inspection.');
        }
        if ($authority !== null) {
            $this->sourceAuthority($authority);
        }
        abort_unless(app(CsmsGraphqlTransport::class)->requireApproved() === $url
            && hash_equals($key, (string) config('csms.graphql_secret')), 503, 'Rider source changed during inspection.');
        abort_unless($r->successful(), 503, 'Source outcome requires inspection.');
        $envelope = SourceJson::decode($body, 65536, 32);
        abort_unless($envelope instanceof \stdClass && ! property_exists($envelope, 'errors')
            && ($envelope->data ?? null) instanceof \stdClass, 503, 'Source outcome requires inspection.');

        if (str_starts_with($query, 'query(')) {
            abort_unless(RiderSourceIdentity::validLookupEnvelope($body), 409,
                'Malformed rider source identity collection.');
        } else {
            $field = str_contains($query, 'insert_Authorizations_one')
                ? 'insert_Authorizations_one' : 'update_Authorizations';
            abort_unless(($envelope->data->{$field} ?? null) instanceof \stdClass,
                409, 'Malformed rider source mutation receipt.');
        }

        return json_decode($body, true, 32, JSON_THROW_ON_ERROR)['data'];
    }

    private function tokenValue(RiderAccessToken $token): string
    {
        try {
            $value = Crypt::decryptString($token->token_ciphertext);
        } catch (DecryptException) {
            abort(503, 'Local rider token identity requires inspection.');
        }
        abort_unless(preg_match('/^[A-Z0-9]{6,20}$/D', $value)
            && hash_equals($token->token_digest, hash('sha256', $value))
            && hash_equals($token->suffix, substr($value, -4)), 503, 'Local rider token identity requires inspection.');

        return $value;
    }

    private function lookup(string $raw, array $authority): ?array
    {
        $rows = $this->graph('query($tag:citext!){Authorizations(where:{tenantId:{_eq:1},idToken:{_eq:$tag}},limit:2){id idToken idTokenType status realTimeAuth realTimeAuthUrl realTimeAuthTimeout additionalInfo cacheExpiryDateTime concurrentTransaction isPrepaid}}', ['tag' => $raw], $authority)['Authorizations'] ?? null;
        abort_unless(is_array($rows) && array_is_list($rows) && count($rows) <= 1, 409, 'Malformed or ambiguous source identity requires reconciliation.');
        if ($rows !== []) {
            $row = $rows[0];
            abort_unless(is_array($row) && is_int($row['id'] ?? null) && $row['id'] > 0 &&
                is_string($row['idToken'] ?? null) && is_string($row['idTokenType'] ?? null),
                409, 'Malformed source identity requires reconciliation.');
        }

        return $rows[0] ?? null;
    }

    private function owned(array $row, RiderAccessToken $token, string $raw): void
    {
        abort_unless(RiderSourceIdentity::matches($token->source_authorization_id, $row), 409, 'Previously verified rider source identity changed.');
        $marker = ['additionalIdToken' => $token->source_registration_nonce, 'type' => 'CREABIZ_RIDER'];
        $info = $row['additionalInfo'] ?? null;
        abort_unless(is_int($row['id'] ?? null) && $row['id'] > 0 && strtoupper($row['idToken'] ?? '') === $raw && ($row['idTokenType'] ?? null) === $token->token_type && is_array($info) && array_is_list($info) && count($info) >= 1 && count($info) <= 2 && $this->marker($info[0] ?? null, $marker), 409, 'Source authorization is not owned by this registry.');
        if (count($info) === 2) {
            abort_unless(is_array($info[1]) && count($info[1]) === 2 && ($info[1]['type'] ?? null) === 'CREABIZ_LEASE' && is_string($info[1]['additionalIdToken'] ?? null) && Str::isUuid($info[1]['additionalIdToken']), 409, 'Source publication marker changed.');
        }
    }

    private function expiryMatches(mixed $value, CarbonImmutable $expected): bool
    {
        if (! is_string($value) || ! preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value, $parts)) {
            return false;
        }
        $normalized = $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0').($parts[3] === 'Z' ? '+00:00' : $parts[3]);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s.uP', $normalized);
        $errors = DateTimeImmutable::getLastErrors();

        return $parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && CarbonImmutable::instance($parsed)->equalTo($expected) && $expected->isFuture();
    }

    private function marker(mixed $value, array $expected): bool
    {
        return is_array($value) && count($value) === 2 && is_string($value['additionalIdToken'] ?? null) && ($value['type'] ?? null) === $expected['type'] && hash_equals($expected['additionalIdToken'], $value['additionalIdToken']);
    }

    /** The source mutation and receipt must describe the same local credential. */
    private function requireSameToken(RiderAccessToken $current, RiderAccessToken $expected): void
    {
        foreach (['id', 'user_id', 'token_type', 'token_ciphertext', 'token_digest', 'suffix',
            'source_registration_nonce', 'source_authorization_id', 'payload_hash', 'idempotency_key'] as $field) {
            abort_unless($current->getAttribute($field) === $expected->getAttribute($field), 409,
                'Local rider token identity changed during source inspection.');
        }
        abort_unless($current->expires_at->equalTo($expected->expires_at), 409,
            'Local rider token expiry changed during source inspection.');
    }

    /** Short local authorization checkpoint; no source HTTP call holds these locks. */
    private function currentPublication(User $actor, VendorCompany $company, ?RiderAccessToken $token = null, ?string $lease = null): void
    {
        DB::transaction(function () use ($actor, $company, $token, $lease) {
            app(RiderActor::class)->check($actor);
            $company = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($actor->role, ['vendor', 'admin'], true) && ($actor->role === 'admin' || $actor->id === $company->owner_id), 404);
            app(VendorAccess::class)->operational($company);
            if ($token === null) {
                return;
            }
            $current = RiderAccessToken::whereKey($token->id)->lockForUpdate()->firstOrFail();
            $this->requireSameToken($current, $token);
            abort_unless($current->provision_lease === $lease && $current->provision_lease_until?->isFuture()
                && $current->revoked_at === null && $current->expires_at->isFuture() && $current->expires_at->equalTo($token->expires_at)
                && $current->source_authorization_id === $token->source_authorization_id
                && DB::table('rider_charging_grants')->where('token_id', $current->id)->where('company_id', $company->id)->where('state', 'approved')->whereNull('revoked_at')->where('expires_at', '>', now())->exists(), 409, 'Approval changed during source publication.');
        }, 3);
    }

    private function verifiedAdapter(array $authority): string
    {
        abort_unless(config('csms.rider_enabled') && config('csms.session_bridge_enabled') && ! app()->environment('production') && strlen((string) config('csms.rider_client_secret')) >= 32, 503, 'Local rider source adapter is not configured.');
        $this->sourceAuthority($authority);
        $callback = $authority[4];
        abort_unless($callback === 'http://ev-business-api:8000/api/internal/rider-authorize', 503, 'Use the fixed local business callback for this simulator adapter.');
        $nonce = (string) Str::uuid();
        try {
            $cap = Http::timeout(10)->withoutRedirecting()->get(rtrim($authority[2], '/').'/creabiz/rider-auth/capabilities', ['nonce' => $nonce]);
            $receipt = SourceJson::decode($cap->body(), 32768, 16);
            $proof = $receipt instanceof \stdClass ? ($receipt->proof ?? null) : null;
        } catch (Throwable) {
            abort(503, 'Source rider authorizer is not verified.');
        }
        $this->sourceAuthority($authority);
        abort_unless($cap->successful() && $receipt instanceof \stdClass && ($receipt->ready ?? null) === true && ($receipt->adapter_version ?? null) === 'creabiz-rider-v1' && ($receipt->tenant_id ?? null) === 1 && ($receipt->offline_fallback ?? null) === false && ($receipt->cache_seconds ?? null) === 0 && is_string($proof) && hash_equals(hash_hmac('sha256', "creabiz-rider-v1\n".$nonce, $authority[3]), $proof), 503, 'Source rider authorizer is not verified.');

        return $callback;
    }

    /** Called only in a short transaction, with User -> company -> token ordering. */
    private function inactiveToken(User $actor, VendorCompany $company, int $tokenId, ?string $lease = null): RiderAccessToken
    {
        app(RiderActor::class)->check($actor);
        $company = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
        abort_unless(in_array($actor->role, ['vendor', 'admin'], true) && ($actor->role === 'admin' || $actor->id === $company->owner_id), 404);
        app(VendorAccess::class)->operational($company);
        $token = RiderAccessToken::whereKey($tokenId)->lockForUpdate()->firstOrFail();
        abort_unless(DB::table('rider_charging_grants')->where('token_id', $token->id)->where('company_id', $company->id)->exists(), 404);
        // A single-company withdrawal must never disable another company's active card.
        abort_unless($token->revoked_at !== null || $token->expires_at->lte(now()), 409, 'Only globally revoked or expired tokens can retire their source registration.');
        if ($lease !== null) {
            abort_unless($token->provision_lease === $lease && $token->provision_lease_until?->isFuture(), 409, 'Source retirement lease changed or expired.');
        }

        return $token;
    }

    /**
     * Recover abandoned local claims without contacting the source.
     * A late response must never finalize an expired or cleared lease.
     */
    public function recoverInterruptedInspections(): int
    {
        $cutoff = now();
        $pending = RiderAccessToken::query()
            ->whereIn('provisioning_state', ['inspecting', 'retiring', 'requires_inspection'])
            ->whereNotNull('provision_lease')
            ->whereNotNull('provision_lease_until')
            ->where('provision_lease_until', '<=', $cutoff);
        $claims = (clone $pending)->orderBy('provision_lease_until')->orderBy('id')
            ->limit(100)->get(['id', 'provision_lease']);
        $count = 0;
        foreach ($claims as $claim) {
            $count += DB::transaction(function () use ($claim, $cutoff) {
                $current = RiderAccessToken::whereKey($claim->id)->lockForUpdate()->first();
                if (! $current || $current->provision_lease !== $claim->provision_lease
                    || $current->provision_lease_until === null || $current->provision_lease_until->gt($cutoff)
                    || ! in_array($current->provisioning_state, ['inspecting', 'retiring', 'requires_inspection'], true)) {
                    return 0;
                }
                $previous = $current->provisioning_state;
                $current->update(['provisioning_state' => 'requires_inspection',
                    'provisioned_at' => null, 'provision_lease' => null, 'provision_lease_until' => null]);
                if ($previous !== 'requires_inspection') {
                    app(RiderTokenRegistry::class)->event($current->id, null, null,
                        $previous === 'retiring' ? 'source.retirement_interrupted' : 'source.publication_interrupted');
                }

                return 1;
            }, 3);
        }

        return $count;
    }

    public function retire(User $actor, VendorCompany $company, int $tokenId): array
    {
        abort_unless(config('csms.rider_enabled') && config('csms.session_bridge_enabled') && ! app()->environment('production'), 503, 'Local rider source adapter is not configured.');
        DB::transaction(fn () => $this->inactiveToken($actor, $company, $tokenId), 3);
        $authority = $this->sourceAuthority();
        $this->verifiedAdapter($authority);
        $this->sourceAuthority($authority);
        $lease = (string) Str::uuid();
        $token = DB::transaction(function () use ($actor, $company, $tokenId, $lease) {
            $token = $this->inactiveToken($actor, $company, $tokenId);
            abort_if($token->provision_lease_until?->isFuture(), 409, 'Source inspection is already in progress.');
            $token->update(['provision_lease' => $lease, 'provision_lease_until' => now()->addSeconds(60), 'provisioning_state' => 'retiring', 'provisioned_at' => null]);
            app(RiderTokenRegistry::class)->event($token->id, null, $actor->id, 'source.retirement_requested');

            return $token;
        }, 3);
        try {
            $raw = $this->tokenValue($token);
            $source = $this->lookup($raw, $authority);
            abort_unless(RiderSourceIdentity::matches($token->source_authorization_id, $source, true), 409, 'Previously verified rider source identity changed.');
            if ($source !== null) {
                $this->owned($source, $token, $raw);
                if (($source['status'] ?? null) !== 'Blocked') {
                    DB::transaction(function () use ($actor, $company, $tokenId, $lease, $token) {
                        $this->requireSameToken($this->inactiveToken($actor, $company, $tokenId, $lease), $token);
                    }, 3);
                    $marker = [['additionalIdToken' => $token->source_registration_nonce, 'type' => 'CREABIZ_RIDER'], ['additionalIdToken' => $lease, 'type' => 'CREABIZ_LEASE']];
                    $set = ['status' => 'Blocked', 'additionalInfo' => $marker, 'updatedAt' => now()->toISOString()];
                    $sourceId = $source['id'];
                    $result = $this->graph('mutation($id:Int!,$old:jsonb!,$set:Authorizations_set_input!){update_Authorizations(where:{id:{_eq:$id},tenantId:{_eq:1},additionalInfo:{_eq:$old}},_set:$set){affected_rows}}', ['id' => $source['id'], 'old' => $source['additionalInfo'], 'set' => $set], $authority);
                    abort_unless(($result['update_Authorizations']['affected_rows'] ?? null) === 1, 409, 'Source identity changed during retirement.');
                    $source = $this->lookup($raw, $authority);
                    abort_unless($source !== null, 409, 'Source retirement is not yet observable.');
                    $this->owned($source, $token, $raw);
                    abort_unless($source['id'] === $sourceId, 409, 'Source retirement identity changed.');
                    abort_unless(($source['status'] ?? null) === 'Blocked' && count($source['additionalInfo']) === 2 && $this->marker($source['additionalInfo'][1], $marker[1]), 409, 'Source retirement requires inspection.');
                }
            }

            return DB::transaction(function () use ($actor, $company, $tokenId, $lease, $source, $authority, $token) {
                $this->sourceAuthority($authority);
                $current = $this->inactiveToken($actor, $company, $tokenId, $lease);
                $this->requireSameToken($current, $token);
                $current->update(['provisioning_state' => 'retired', 'provisioned_at' => null, 'provision_lease' => null, 'provision_lease_until' => null]);
                app(RiderTokenRegistry::class)->event($current->id, null, $actor->id, $source === null ? 'source.retired_absent' : 'source.retired');

                return ['source_retirement_observed' => true, 'observed_at' => now()->toISOString(), 'source_record_absent' => $source === null, 'active_sessions_stopped' => false, 'hardware_verified' => false, 'evidence' => 'SIMULATED_SOURCE_SNAPSHOT'];
            }, 3);
        } catch (Throwable $error) {
            DB::transaction(function () use ($token, $lease, $actor) {
                $changed = RiderAccessToken::whereKey($token->id)->where('provision_lease', $lease)->update(['provisioning_state' => 'requires_inspection', 'provisioned_at' => null]);
                if ($changed) {
                    app(RiderTokenRegistry::class)->event($token->id, null, $actor->id, 'source.retirement_requires_inspection');
                }
            }, 3);
            throw $error;
        }
    }

    public function publish(User $actor, VendorCompany $company, int $tokenId): array
    {
        abort_unless(config('csms.rider_enabled') && config('csms.session_bridge_enabled') && ! app()->environment('production') && strlen((string) config('csms.rider_client_secret')) >= 32, 503, 'Local rider source adapter is not configured.');
        $this->currentPublication($actor, $company);
        $authority = $this->sourceAuthority();
        $callback = $this->verifiedAdapter($authority);
        $this->sourceAuthority($authority);
        $lease = (string) Str::uuid();
        $token = DB::transaction(function () use ($actor, $company, $tokenId, $lease) {
            app(RiderActor::class)->check($actor);
            $company = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->role === 'admin' || $actor->id === $company->owner_id, 404);
            app(VendorAccess::class)->operational($company);
            $token = RiderAccessToken::whereKey($tokenId)->lockForUpdate()->firstOrFail();
            abort_unless($token->revoked_at === null && $token->expires_at->isFuture(), 409, 'Token is expired or revoked.');
            abort_unless(DB::table('rider_charging_grants')->where('token_id', $token->id)->where('company_id', $company->id)->where('state', 'approved')->whereNull('revoked_at')->where('expires_at', '>', now())->exists(), 404);
            abort_if($token->provision_lease_until?->isFuture(), 409, 'Source inspection is already in progress.');
            $token->update(['provision_lease' => $lease, 'provision_lease_until' => now()->addSeconds(60), 'provisioning_state' => 'inspecting', 'provisioned_at' => null]);

            return $token;
        }, 3);
        try {
            $raw = $this->tokenValue($token);
            $marker = ['additionalIdToken' => $token->source_registration_nonce, 'type' => 'CREABIZ_RIDER'];
            $this->currentPublication($actor, $company, $token, $lease);
            $source = $this->lookup($raw, $authority);
            abort_unless(RiderSourceIdentity::matches($token->source_authorization_id, $source), 409, 'Previously verified rider source is missing or replaced; retain the original identity for review.');
            if ($source === null) {
                $object = ['tenantId' => 1, 'idToken' => $raw, 'idTokenType' => $token->token_type, 'status' => 'Blocked', 'additionalInfo' => [$marker], 'realTimeAuth' => 'Never', 'realTimeAuthUrl' => $callback, 'realTimeAuthTimeout' => 0, 'concurrentTransaction' => false, 'isPrepaid' => false, 'cacheExpiryDateTime' => $token->expires_at->toISOString(), 'createdAt' => now()->toISOString(), 'updatedAt' => now()->toISOString()];
                $this->currentPublication($actor, $company, $token, $lease);
                $created = $this->graph('mutation($object:Authorizations_insert_input!){insert_Authorizations_one(object:$object){id}}', compact('object'), $authority)['insert_Authorizations_one']['id'] ?? null;
                abort_unless(is_int($created) && $created > 0 && $created <= 2147483647, 409, 'Malformed source creation identity.');
                $source = $this->lookup($raw, $authority);
                abort_unless($source !== null && $source['id'] === $created, 409, 'Source creation identity changed.');
            }
            abort_unless($source !== null, 503, 'Source creation is not yet observable.');
            $this->owned($source, $token, $raw);
            // A stale/timed-out writer cannot overwrite a newer publication: the
            // exact observed JSON marker must still match before source mutation.
            $next = [$marker, ['additionalIdToken' => $lease, 'type' => 'CREABIZ_LEASE']];
            $changes = ['status' => 'Accepted', 'realTimeAuth' => 'Never', 'realTimeAuthUrl' => $callback, 'realTimeAuthTimeout' => 0, 'realTimeAuthLastAttempt' => null, 'additionalInfo' => $next, 'cacheExpiryDateTime' => $token->expires_at->toISOString(), 'concurrentTransaction' => false, 'isPrepaid' => false, 'updatedAt' => now()->toISOString()];
            $this->currentPublication($actor, $company, $token, $lease);
            $result = $this->graph('mutation($id:Int!,$old:jsonb!,$set:Authorizations_set_input!){update_Authorizations(where:{id:{_eq:$id},tenantId:{_eq:1},additionalInfo:{_eq:$old}},_set:$set){affected_rows}}', ['id' => $source['id'], 'old' => $source['additionalInfo'], 'set' => $changes], $authority);
            abort_unless(($result['update_Authorizations']['affected_rows'] ?? null) === 1, 409, 'Source identity changed during publication.');
            $verified = $this->lookup($raw, $authority);
            abort_unless($verified !== null, 503);
            $this->owned($verified, $token, $raw);
            abort_unless($verified['id'] === $source['id'], 409, 'Source publication identity changed.');
            abort_unless(count($verified['additionalInfo']) === 2 && $this->marker($verified['additionalInfo'][1], $next[1]) && $verified['status'] === 'Accepted' && $verified['realTimeAuth'] === 'Never' && $verified['realTimeAuthUrl'] === $callback && $verified['realTimeAuthTimeout'] !== null && is_numeric($verified['realTimeAuthTimeout']) && (float) $verified['realTimeAuthTimeout'] === 0.0 && $verified['concurrentTransaction'] === false && $verified['isPrepaid'] === false && $this->expiryMatches($verified['cacheExpiryDateTime'] ?? null, $token->expires_at), 409, 'Source policy differs from the requested safe policy.');

            return DB::transaction(function () use ($actor, $company, $token, $lease, $verified, $authority) {
                $this->sourceAuthority($authority);
                app(RiderActor::class)->check($actor);
                $company = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
                app(VendorAccess::class)->operational($company);
                abort_unless($actor->role === 'admin' || $actor->id === $company->owner_id, 404);
                $current = RiderAccessToken::whereKey($token->id)->lockForUpdate()->firstOrFail();
                $this->requireSameToken($current, $token);
                abort_unless($current->provision_lease === $lease && $current->provision_lease_until?->isFuture() && $current->revoked_at === null && $current->expires_at->isFuture() && $current->expires_at->equalTo($token->expires_at) && $current->source_authorization_id === $token->source_authorization_id && DB::table('rider_charging_grants')->where('token_id', $current->id)->where('company_id', $company->id)->where('state', 'approved')->whereNull('revoked_at')->where('expires_at', '>', now())->exists(), 409, 'Approval changed during source publication.');
                $current->update(['source_authorization_id' => $verified['id'], 'provisioned_at' => now(), 'provisioning_state' => 'active', 'provision_lease' => null, 'provision_lease_until' => null]);
                app(RiderTokenRegistry::class)->event($current->id, null, $actor->id, 'source.provisioned');

                return ['source_provisioned' => true, 'hardware_verified' => false, 'evidence' => 'SIMULATED_SOURCE'];
            }, 3);
        } catch (Throwable $error) {
            DB::transaction(function () use ($token, $lease, $actor) {
                $changed = RiderAccessToken::whereKey($token->id)->where('provision_lease', $lease)
                    ->update(['provisioning_state' => 'requires_inspection', 'provisioned_at' => null]);
                if ($changed) {
                    app(RiderTokenRegistry::class)->event($token->id, null, $actor->id, 'source.publication_requires_inspection');
                }
            }, 3);
            throw $error;
        }
    }
}
