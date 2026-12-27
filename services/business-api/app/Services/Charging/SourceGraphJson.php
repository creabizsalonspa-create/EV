<?php

namespace App\Services\Charging;

use JsonException;
use RuntimeException;

/** Preserve authenticated energy lexemes without coercing identity fields. */
final class SourceGraphJson
{
    public static function decode(string $body): array
    {
        if (strlen($body) > 2097152) {
            throw new RuntimeException('Authenticated source projection exceeds its byte limit.');
        }
        $typed = SourceJson::decode($body, 2097152, 32);
        if (! $typed instanceof \stdClass || property_exists($typed, 'errors')
            || ! ($typed->data ?? null) instanceof \stdClass) {
            throw new RuntimeException('Malformed authenticated source JSON projection.');
        }
        // Validate the actual wire containers before associative decoding can
        // reinterpret a numeric-key object as an ordered list of evidence.
        foreach (['ChargingStations', 'Authorizations', 'Transactions', 'Connectors', 'OCPPMessages', 'MeterValues'] as $field) {
            if (! property_exists($typed->data, $field)) {
                continue;
            }
            $rows = $typed->data->{$field};
            if (! is_array($rows)) {
                throw new RuntimeException('Malformed authenticated source collection.');
            }
            foreach ($rows as $row) {
                if (! $row instanceof \stdClass) {
                    throw new RuntimeException('Malformed authenticated source row.');
                }
                if ($field === 'MeterValues') {
                    if (! is_array($row->sampledValue ?? null)) {
                        throw new RuntimeException('Malformed authenticated source samples.');
                    }
                    foreach ($row->sampledValue as $sample) {
                        if (! $sample instanceof \stdClass) {
                            throw new RuntimeException('Malformed authenticated source sample.');
                        }
                    }
                }
            }
        }
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            // Match complete quoted strings first, so embedded JSON/escaped
            // quotes cannot be mistaken for a numeric token. Keep the original
            // decimal lexeme; never format a decoded binary float back to text.
            $exactBody = preg_replace_callback(
                '/"(?:[^"\\\\]|\\\\.)*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/s',
                static fn (array $token) => $token[0][0] !== '"' && strpbrk($token[0], '.eE') !== false
                    ? json_encode($token[0], JSON_THROW_ON_ERROR) : $token[0],
                $body,
            );
            $exact = json_decode($exactBody ?? '', true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new RuntimeException('Malformed authenticated source JSON projection.');
        }
        if (! is_array($decoded)) {
            throw new RuntimeException('Malformed authenticated source JSON projection.');
        }
        // Only declared PostgreSQL numeric columns and energy-register value
        // fields carry exact decimal evidence. IDs, booleans, multipliers and
        // unrelated diagnostic values retain their original strict types.
        if (is_array($decoded['data']['Transactions'] ?? null)) {
            foreach ($decoded['data']['Transactions'] as $index => &$transaction) {
                if (! is_array($transaction)) {
                    continue;
                }
                foreach (['meterStart', 'totalKwh'] as $column) {
                    if (is_float($transaction[$column] ?? null)) {
                        $transaction[$column] = $exact['data']['Transactions'][$index][$column];
                    }
                }
            }
            unset($transaction);
        }

        if (is_array($decoded['data']['MeterValues'] ?? null)) {
            foreach ($decoded['data']['MeterValues'] as $rowIndex => &$meter) {
                if (! is_array($meter) || ! is_array($meter['sampledValue'] ?? null)) {
                    continue;
                }
                foreach ($meter['sampledValue'] as $sampleIndex => &$sample) {
                    if (is_array($sample) && ($sample['measurand'] ?? null) === 'Energy.Active.Import.Register'
                        && is_float($sample['value'] ?? null)) {
                        $sample['value'] = $exact['data']['MeterValues'][$rowIndex]['sampledValue'][$sampleIndex]['value'];
                    }
                }
                unset($sample);
            }
            unset($meter);
        }

        return $decoded;
    }
}
