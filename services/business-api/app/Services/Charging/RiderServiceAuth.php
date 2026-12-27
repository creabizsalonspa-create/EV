<?php

namespace App\Services\Charging;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/** OAuth client-credentials access tokens are opaque authenticated ciphertext. */
class RiderServiceAuth
{
    public const AUDIENCE = 'creabiz-rider-authorize';

    public function transport(Request $r): void
    {
        abort_unless(config('csms.rider_enabled') && config('csms.session_bridge_enabled') && ! app()->environment('production'), 503);
        abort_unless($r->isSecure() || (config('csms.ingress_allow_local_http') && app()->environment(['local', 'testing']) && IpUtils::checkIp($r->ip(), ['127.0.0.0/8', '172.16.0.0/12', '10.0.0.0/8', '192.168.0.0/16', '::1'])), 503);
        abort_if(strlen($r->getContent()) > 4096, 413);
    }

    public function issue(Request $r): string
    {
        $this->transport($r);
        $v = $r->validate(['grant_type' => 'required|in:client_credentials', 'client_id' => 'required|string|max:80', 'client_secret' => 'required|string|max:256', 'audience' => 'required|in:'.self::AUDIENCE]);
        $secret = (string) config('csms.rider_client_secret');
        $client = (string) config('csms.rider_client_id');
        $fingerprint = RiderServiceCredential::fingerprint($client, $secret);
        abort_unless($fingerprint !== null, 503);
        abort_unless(hash_equals($client, $v['client_id']) && hash_equals($secret, $v['client_secret']), 401);
        RiderServiceCredential::requireActive($secret);
        $issued = time();

        return Crypt::encryptString(json_encode(['version' => 2, 'audience' => self::AUDIENCE,
            'tenant_id' => 1, 'issued_at' => $issued, 'expires_at' => $issued + 120,
            'nonce' => (string) Str::uuid(), 'credential_fingerprint' => $fingerprint], JSON_THROW_ON_ERROR));
    }

    public function verify(Request $r): void
    {
        $this->transport($r);
        $token = $r->bearerToken();
        abort_unless(is_string($token) && strlen($token) <= 2048, 401);
        try {
            $claims = json_decode(Crypt::decryptString($token), true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            abort(401);
        }
        $fingerprint = RiderServiceCredential::fingerprint((string) config('csms.rider_client_id'),
            (string) config('csms.rider_client_secret'));
        abort_unless($fingerprint !== null, 503);
        abort_unless(is_array($claims) && RiderServiceCredential::valid($claims, $fingerprint, time()), 401);
        RiderServiceCredential::requireActive((string) config('csms.rider_client_secret'));
    }
}
