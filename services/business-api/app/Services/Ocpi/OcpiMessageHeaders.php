<?php

namespace App\Services\Ocpi;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Preserve only unambiguous, safe peer-visible OCPI request tracing. */
final class OcpiMessageHeaders
{
    private static function id(array $values): string
    {
        // A repeated header may arrive as separate values or a proxy-combined
        // field. Never reflect one of several possible peer identities.
        $value = count($values) === 1 ? reset($values) : null;

        return is_string($value) && preg_match('/^[!-~]{1,128}$/D', $value)
            && ! str_contains($value, ',') ? $value : (string) Str::uuid();
    }

    public static function response(Request $request): array
    {
        return [
            'X-Request-ID' => self::id($request->headers->all('X-Request-ID')),
            'X-Correlation-ID' => self::id($request->headers->all('X-Correlation-ID')),
        ];
    }
}
