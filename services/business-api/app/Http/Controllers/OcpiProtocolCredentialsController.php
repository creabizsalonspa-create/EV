<?php

namespace App\Http\Controllers;

use App\Models\OcpiProvider;
use App\Models\User;
use App\Services\Ocpi\ContractAuthorizationGate;
use App\Services\Ocpi\CpoCatalogContract;
use App\Services\Ocpi\CredentialExchange;
use App\Services\Ocpi\IncomingEnrollment;
use App\Services\Ocpi\OcpiMessageHeaders;
use App\Services\Ocpi\PartnerClient;
use App\Services\Ocpi\SandboxRoaming;
use App\Services\Ocpi\StoredSourceTimestamp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** OCPI protocol authority is exclusively the active opaque partner token, never browser cookies. */
class OcpiProtocolCredentialsController extends Controller
{
    public function authenticate(Request $r, CredentialExchange $exchange, string $resource): array
    {
        abort_unless($r->isSecure() || app()->environment(['local', 'testing']), 401);
        $header = $r->header('Authorization', '');
        abort_unless(is_string($header) && strlen($header) <= 100 && preg_match('/^Token ([A-Za-z0-9+\/=]+)$/Di', $header, $m), 401);
        $raw = base64_decode($m[1], true);
        abort_unless(is_string($raw) && preg_match('/^[\x21-\x7e]{1,64}$/D', $raw) && base64_encode($raw) === $m[1], 401);
        $link = DB::table('ocpi_credential_links')->where('local_token_digest', hash('sha256', $raw))->first();
        abort_unless($link, 401);
        // A registering peer may verify our versions URL with token B before
        // acknowledging token C. That provisional token grants only bounded
        // read-only discovery, never credentials reads/updates or any modules.
        $provisional = $link->state === 'dispatching' && $r->isMethod('GET') && in_array($resource, ['versions', 'details'], true)
            && $this->provisionalDiscovery($link, $raw);
        $enrolling = $link->state === 'awaiting_registration' && $link->bootstrap_expires_at && CarbonImmutable::parse($link->bootstrap_expires_at)->isFuture() && (($r->isMethod('GET') && in_array($resource, ['versions', 'details'], true)) || ($r->isMethod('POST') && $resource === 'credentials'));
        abort_unless($link->state === 'active' || $provisional || $enrolling, 401);
        // All module requests share this authentication boundary. A digest
        // without matching encrypted token material cannot grant data access.
        // An authenticated DELETE is the sole reduction-only exception: it
        // discloses no token and clears the corrupt generation under lock.
        if ($link->state === 'active' && ! $this->revoking($r, $resource)) {
            abort_unless(hash_equals($raw, $this->activeToken($link)), 401);
            try {
                app(PartnerClient::class)->remoteCredential($link);
            } catch (Throwable) {
                abort(401);
            }
        }
        $p = OcpiProvider::findOrFail($link->provider_id);
        abort_unless($p->authorized && $p->owner_id === $link->owner_id && User::whereKey($p->owner_id)->where('role', 'vendor')->exists() && ($resource !== 'catalog' || User::whereKey($p->owner_id)->where('account_status', 'active')->exists()) && hash_equals($link->configuration_hash, $exchange->configurationHash($p)), 401);

        // Enrollment discovery must not advertise capability using a
        // bootstrap prepared for retired contractual evidence.
        if ($enrolling && $r->isMethod('GET')) {
            try {
                app(IncomingEnrollment::class)->assertPreparedReview($p, $link);
            } catch (Throwable) {
                abort(401);
            }
        }

        return [$p, $link];
    }

    /** A provisional token grants discovery only while its exact durable
     * exchange is in flight. A future clock, changed payload or ambiguous
     * operation cannot extend or recreate this narrow authority. */
    private function provisionalDiscovery(object $link, string $raw): bool
    {
        try {
            if (! hash_equals($raw, $this->activeToken($link))) {
                return false;
            }
            $claims = DB::table('ocpi_credential_operations')
                ->where('provider_id', $link->provider_id)->where('generation', $link->generation)
                ->where('state', 'dispatching')->whereIn('action', ['register', 'rotate'])->limit(2)->get();
            if ($claims->count() !== 1) {
                return false;
            }
            $claim = $claims->first();
            $attempt = StoredSourceTimestamp::parse($claim->attempted_at);
            $now = CarbonImmutable::now('UTC');
            if ($claim->completed_at !== null || $attempt === null
                || $attempt > $now || $attempt < $now->subSeconds(60)) {
                return false;
            }
            // The in-flight claim must retain the original approved action
            // and encrypted reason, not only its peer-facing payload.
            $reason = Crypt::decryptString($claim->reason);
            if (! is_string($claim->payload_hash) || ! hash_equals($claim->payload_hash,
                hash('sha256', json_encode([$claim->action, $reason], JSON_THROW_ON_ERROR)))) {
                return false;
            }
            $capsule = Crypt::decryptString($claim->source_payload_ciphertext);
            if (! is_string($claim->source_payload_hash) || ! hash_equals($claim->source_payload_hash, hash('sha256', $capsule))) {
                return false;
            }
            $payload = json_decode($capsule, true, flags: JSON_THROW_ON_ERROR);

            return ($payload['method'] ?? null) === ($claim->action === 'register' ? 'POST' : 'PUT')
                && is_string($payload['body']['token'] ?? null)
                && hash_equals($raw, $payload['body']['token']);
        } catch (Throwable) {
            return false;
        }
    }

    private function revoking(Request $request, string $resource): bool
    {
        return $resource === 'credentials' && $request->isMethod('DELETE');
    }

    private function activeToken(object $link): string
    {
        try {
            $token = Crypt::decryptString($link->local_token_ciphertext);
        } catch (Throwable) {
            abort(401);
        }
        abort_unless(preg_match('/^[\x21-\x7e]{1,64}$/D', $token)
            && hash_equals($link->local_token_digest, hash('sha256', $token)), 401);

        return $token;
    }

    private function reply(mixed $data, int $code = 1000, int $http = 200)
    {
        $ids = OcpiMessageHeaders::response(request());

        return response()->json(['status_code' => $code, 'timestamp' => now()->toISOString(), 'data' => $data], $http)->header('Cache-Control', 'private, no-store')->header('X-Request-ID', $ids['X-Request-ID'])->header('X-Correlation-ID', $ids['X-Correlation-ID']);
    }

    public function handle(Request $r, CredentialExchange $exchange, string $resource = 'versions')
    {
        try {
            [$p, $link] = $this->authenticate($r, $exchange, $resource);
            $localToken = $link->state === 'active' && ! $this->revoking($r, $resource)
                ? $this->activeToken($link) : '';
            $local = $exchange->localPayload($localToken, $p);
            if ($r->isMethod('POST') && $resource === 'credentials') {
                if ($link->state !== 'awaiting_registration') {
                    return $this->reply(null, 2000, 405);
                }
                abort_unless(strlen($r->getContent()) <= 65536, 413);

                return $this->reply(app(IncomingEnrollment::class)->accept($p, $link, $r->json()->all()), 1000, 201);
            }
            $base = substr($local['url'], 0, -strlen('versions'));
            if ($r->isMethod('GET')) {
                $sandbox = [];
                if ($resource === 'details' && app(SandboxRoaming::class)->configuredTokenSender($p)) {
                    $sandbox[] = ['identifier' => 'tokens', 'role' => 'SENDER', 'url' => $base.'2.2.1/tokens'];
                }
                $senders = app(CpoCatalogContract::class)->approved($p)
                    ? array_map(fn ($module) => ['identifier' => $module, 'role' => 'SENDER', 'url' => $base.'2.2.1/cpo/'.$module], app(CpoCatalogContract::class)->modules($p))
                    : [];
                $data = match ($resource) {
                    'versions' => [['version' => '2.2.1', 'url' => $base.'2.2.1']],
                    'details' => ['version' => '2.2.1', 'endpoints' => array_merge([['identifier' => 'credentials', 'role' => 'RECEIVER', 'url' => $base.'2.2.1/credentials']], array_map(fn ($module) => ['identifier' => $module, 'role' => 'RECEIVER', 'url' => $base.'2.2.1/'.$module], $exchange->receiverModules($p)), $sandbox, $senders)],
                    'credentials' => $local,
                };

                return $this->reply($data);
            }
            abort_unless($resource === 'credentials' && in_array($r->method(), ['PUT', 'DELETE'], true) && strlen($r->getContent()) <= 65536, 405);
            $body = $r->isMethod('DELETE') ? null : $r->json()->all();
            $peer = $body === null ? null : $exchange->validatePeer($p, $body);
            $reviewAuthority = $peer ? ContractAuthorizationGate::credentialAuthority($p, 'peer_rotate') : null;
            if ($peer) {
                $exchange->assertFreshRemoteToken($link, $peer['token']);
                abort_unless(! hash_equals($localToken, $peer['token']), 409,
                    'Peer rotation requires independently issued credential material.');
                $guard = function () use ($p, $reviewAuthority) {
                    ContractAuthorizationGate::assertCredentialAuthority(
                        OcpiProvider::findOrFail($p->id), 'peer_rotate', $reviewAuthority
                    );
                };
                $exchange->endpoint($p, base64_encode($peer['token']), $link, $guard);
            }
            $data = DB::transaction(function () use ($p, $link, $exchange, $peer, $body, $reviewAuthority) {
                $owner = User::whereKey($p->owner_id)->lockForUpdate()->first(['id', 'role', 'account_status']);
                abort_unless($owner?->role === 'vendor' && ($peer === null || $owner->account_status === 'active'), 401);
                $current = OcpiProvider::whereKey($p->id)->lockForUpdate()->firstOrFail();
                $active = DB::table('ocpi_credential_links')->where('id', $link->id)->lockForUpdate()->firstOrFail();
                abort_unless($current->authorized && $current->owner_id === $p->owner_id && $current->connection_key === $p->connection_key
                    && $current->authorization_revision === $p->authorization_revision && $active->owner_id === $owner->id
                    && $active->state === 'active' && $exchange->sameLink($link, $active)
                    && hash_equals($link->configuration_hash, $active->configuration_hash)
                    && hash_equals($active->configuration_hash, $exchange->configurationHash($current)), 401);
                if ($peer) {
                    $exchange->assertFreshRemoteToken($active, $peer['token']);
                    abort_unless(! hash_equals($this->activeToken($active), $peer['token']), 409,
                        'Peer rotation requires independently issued credential material.');
                    ContractAuthorizationGate::assertCredentialAuthority($current, 'peer_rotate', $reviewAuthority);
                    abort_unless($active->generation < 2147483647 && $current->authorization_revision < PHP_INT_MAX, 409);
                }
                $generation = min(2147483647, $active->generation + 1);
                $token = bin2hex(random_bytes(32));
                DB::table('ocpi_credential_links')->where('id', $active->id)->update(['state' => $peer ? 'active' : 'revoked', 'generation' => $generation, 'local_token_digest' => $peer ? hash('sha256', $token) : null, 'local_token_ciphertext' => $peer ? Crypt::encryptString($token) : null, 'remote_token_ciphertext' => $peer ? Crypt::encryptString($peer['token']) : null, 'exchanged_at' => now(), 'updated_at' => now()]);
                $current->update(['authorized' => $peer ? true : false, 'version' => null, 'endpoints' => null, 'negotiated_at' => null, 'authorization_revision' => $current->authorization_revision < PHP_INT_MAX ? $current->authorization_revision + 1 : PHP_INT_MAX]);
                $capsule = json_encode($body, JSON_THROW_ON_ERROR);
                DB::table('ocpi_credential_operations')->insert(['provider_id' => $p->id, 'actor_id' => null, 'generation' => $generation, 'action' => $peer ? 'peer_rotate' : 'peer_revoke', 'idempotency_key' => (string) Str::uuid(), 'payload_hash' => hash('sha256', $capsule), 'reason' => Crypt::encryptString('Authenticated peer credentials lifecycle operation'), 'source_payload_ciphertext' => Crypt::encryptString($capsule), 'source_payload_hash' => hash('sha256', $capsule), 'state' => 'acknowledged', 'attempted_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

                return $peer ? $exchange->localPayload($token, $current) : null;
            });

            return $this->reply($data);
        } catch (Throwable $e) {
            $http = $e instanceof HttpExceptionInterface && $e->getStatusCode() === 401 ? 401 : 400;

            return $this->reply(null, $http === 401 ? 2004 : 2000, $http);
        }
    }
}
