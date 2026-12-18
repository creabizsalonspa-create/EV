<?php

namespace App\Http\Controllers;

use App\Services\Ocpi\CpoTokenReceiver;
use App\Services\Ocpi\CredentialExchange;
use App\Services\Ocpi\OcpiMessageHeaders;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class OcpiCpoTokenController extends Controller
{
    public function __invoke(
        Request $request,
        CredentialExchange $credentials,
        CpoTokenReceiver $receiver,
        string $country,
        string $party,
        string $uid,
    ) {
        $headers = OcpiMessageHeaders::response($request) + ['Cache-Control' => 'private, no-store'];
        try {
            [$provider, $link] = app(OcpiProtocolCredentialsController::class)->authenticate($request, $credentials, 'cpo_tokens');
            $wireQuery = (string) $request->server->get('QUERY_STRING', '');
            abort_unless($wireQuery === '' || preg_match('/^type=([A-Z_]+)$/D', $wireQuery, $query), 400);
            $type = $query[1] ?? 'RFID';
            abort_unless(in_array($type, CpoTokenReceiver::TYPES, true), 400);
            $body = [];
            if (! $request->isMethod('GET')) {
                abort_unless($request->isJson(), 415);
                abort_unless(strlen($request->getContent()) <= 16384, 413);
                try {
                    $body = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    abort(400);
                }
                abort_unless(is_array($body) && ! array_is_list($body), 400);
            }
            $data = $receiver->exchange($provider, $link, $request->method(), [
                'country_code' => $country,
                'party_id' => $party,
                'uid' => $uid,
                'type' => $type,
            ], $body, $request->headers->all());
            $status = 200;
            $code = 1000;
        } catch (Throwable $exception) {
            $data = null;
            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 409;
            $code = in_array($status, [401, 403], true) ? 2004 : 2001;
        }

        return response()->json([
            'status_code' => $code,
            'timestamp' => now()->utc()->toISOString(),
            'data' => $data,
        ], $status, $headers);
    }
}
