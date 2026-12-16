<?php

namespace App\Services\Charging;

use stdClass;

/** A transport acknowledgement is not evidence of physical command execution. */
final class CommandTransportReceipt
{
    public static function decode(string $raw): ?array
    {
        $rows = SourceJson::decode($raw, 32768, 16);
        if (! is_array($rows) || count($rows) !== 1 || ! $rows[0] instanceof stdClass
            || ! is_bool($rows[0]->success ?? null)) {
            return null;
        }

        return json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    }
}
