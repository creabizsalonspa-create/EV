<?php

namespace App\Services\Charging;

/** Build only explicitly supported OCPP command payloads; no network or state changes. */
final class RemoteCommandWire
{
    public static function build(string $protocol, string $action, int $id, array $intent, int $connector, int $evse): ?array
    {
        if (! in_array($protocol, ['1.6', '2.0.1'], true)
            || ! in_array($action, ['start', 'stop'], true)
            || $id < 1 || $id > 2147483647) {
            return null;
        }
        if ($action === 'stop') {
            $transaction = $intent['transaction_id'] ?? null;
            if ($protocol === '1.6') {
                return OcppTransactionId::valid16($transaction)
                    ? ['action' => 'remoteStopTransaction', 'payload' => ['transactionId' => (int) $transaction]]
                    : null;
            }

            return is_string($transaction) && preg_match('/^[\x21-\x7e]{1,36}$/D', $transaction)
                ? ['action' => 'requestStopTransaction', 'payload' => ['transactionId' => $transaction]]
                : null;
        }
        // The legacy vendor simulator start has no session token. A
        // session-scoped start must never substitute that shared identity.
        $token = array_key_exists('id_token', $intent) ? $intent['id_token']
            : (array_key_exists('session_id', $intent) ? null : 'EV-SIMULATOR');
        $max = $protocol === '1.6' ? 20 : 36;
        if (! is_string($token) || ! preg_match('/^[\x21-\x7e]{1,'.$max.'}$/D', $token)
            || $connector < 1 || $connector > 2147483647
            || ($protocol === '2.0.1' && ($evse < 1 || $evse > 2147483647))) {
            return null;
        }

        return $protocol === '1.6'
            ? ['action' => 'remoteStartTransaction', 'payload' => ['idTag' => $token, 'connectorId' => $connector]]
            : ['action' => 'requestStartTransaction', 'payload' => ['idToken' => ['idToken' => $token, 'type' => 'Central'],
                'remoteStartId' => $id, 'evseId' => $evse]];
    }
}
