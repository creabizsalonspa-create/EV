<?php

namespace App\Services\Charging;

use JsonException;
use stdClass;

/** A transport acknowledgement is not evidence of physical command execution. */
final class CommandTransportReceipt
{
    public static function decode(string $raw): ?array
    {
        if (strlen($raw) > 32768) {
            return null;
        }
        try {
            $rows = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($rows) || count($rows) !== 1 || ! $rows[0] instanceof stdClass
            || ! is_bool($rows[0]->success ?? null)) {
            return null;
        }
        // The JSON parser collapses duplicate member names. Reject duplicates
        // (including escaped aliases) before a reply may release an uncertain hold.
        $objects = [];
        for ($i = 0, $length = strlen($raw); $i < $length; $i++) {
            if ($raw[$i] === '{') {
                $objects[] = [];
            } elseif ($raw[$i] === '}') {
                array_pop($objects);
            } elseif ($raw[$i] === '"') {
                $start = $i++;
                while ($i < $length && $raw[$i] !== '"') {
                    $i += $raw[$i] === '\\' ? 2 : 1;
                }
                $next = $i + 1 + strspn($raw, " \t\r\n", $i + 1);
                if ($next < $length && $raw[$next] === ':') {
                    $name = "\0".json_decode(substr($raw, $start, $i - $start + 1), true, 2, JSON_THROW_ON_ERROR);
                    $index = count($objects) - 1;
                    if (isset($objects[$index][$name])) {
                        return null;
                    }
                    $objects[$index][$name] = true;
                }
            }
        }

        return json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    }
}
