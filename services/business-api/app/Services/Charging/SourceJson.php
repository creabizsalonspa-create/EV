<?php

namespace App\Services\Charging;

use JsonException;

/** Reject ambiguous source receipts before their members can establish authority. */
final class SourceJson
{
    public static function decode(string $raw, int $limit, int $depth): mixed
    {
        if (strlen($raw) > $limit) {
            return null;
        }
        try {
            $decoded = json_decode($raw, false, $depth, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        // The JSON parser collapses duplicate member names, including escaped aliases.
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

        return $decoded;
    }
}
