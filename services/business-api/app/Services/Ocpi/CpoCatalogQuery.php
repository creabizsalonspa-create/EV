<?php

namespace App\Services\Ocpi;

use InvalidArgumentException;

/** Preserve exactly one scalar wire value for each approved CPO list parameter. */
final class CpoCatalogQuery
{
    private const PARAMETERS = ['date_from', 'date_to', 'offset', 'limit'];

    public static function parse(string $query, array $allowed = self::PARAMETERS): array
    {
        if ($query === '') {
            return [];
        }
        if (strlen($query) > 2048 || str_contains($query, ';') || preg_match('/%(?![A-Fa-f0-9]{2})/', $query)) {
            throw new InvalidArgumentException('Invalid catalog query.');
        }
        $parameters = [];
        foreach (explode('&', $query) as $pair) {
            if (! str_contains($pair, '=')) {
                throw new InvalidArgumentException('Invalid catalog query parameter.');
            }
            [$key, $value] = explode('=', $pair, 2);
            $key = urldecode($key);
            $value = urldecode($value);
            if (! in_array($key, $allowed, true) || array_key_exists($key, $parameters)
                || $value === '' || strlen($value) > 80 || preg_match('/[\x00-\x20\x7f]/', $value)) {
                throw new InvalidArgumentException('Invalid catalog query parameter.');
            }
            $parameters[$key] = $value;
        }

        return $parameters;
    }
}
