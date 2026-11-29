<?php

namespace App\Services\Ocpi;

/** A negotiated date scope is as binding as a caller-supplied date scope. */
final class PartnerSourceWindow
{
    /** Keep exact wire query values while deriving canonical comparison bounds. */
    public static function negotiated(array $query): array
    {
        $bounds = [];
        foreach (['date_from', 'date_to'] as $field) {
            if (array_key_exists($field, $query)) {
                [$name, $value] = $query[$field];
                if ($name !== $field) {
                    throw new OcpiException('Ambiguous negotiated OCPI source window parameter.');
                }
                $bounds[$field] = $value;
            }
        }

        return self::normalize($bounds);
    }

    public static function normalize(array $requested): array
    {
        if (array_diff(array_keys($requested), ['date_from', 'date_to'])) {
            throw new OcpiException('Unsupported OCPI source window parameter.');
        }
        $window = [];
        foreach (['date_from', 'date_to'] as $field) {
            if (! array_key_exists($field, $requested)) {
                continue;
            }
            $value = $requested[$field];
            if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)?$/D', $value)
                || str_starts_with($value, '0000-')) {
                throw new OcpiException('Invalid OCPI source window timestamp.');
            }
            $hasZone = str_ends_with($value, 'Z') || preg_match('/[+-]\d{2}:\d{2}$/D', $value);
            $format = '!Y-m-d\TH:i:s'.(str_contains($value, '.') ? '.u' : '').($hasZone ? 'P' : '');
            $instant = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'));
            if (! $instant || \DateTimeImmutable::getLastErrors() !== false) {
                throw new OcpiException('Invalid OCPI source window timestamp.');
            }
            $utc = $instant->setTimezone(new \DateTimeZone('UTC'));
            if (! preg_match('/^[0-9]{4}$/D', $utc->format('Y')) || $utc->format('Y') === '0000') {
                throw new OcpiException('Invalid OCPI source window timestamp.');
            }
            $window[$field] = $utc->format('Y-m-d\TH:i:s.u\Z');
        }
        if (isset($window['date_from'], $window['date_to']) && strcmp($window['date_from'], $window['date_to']) >= 0) {
            throw new OcpiException('OCPI source window must have a later exclusive end.');
        }

        return $window;
    }

    public static function verifyRecords(array $records, array $window): void
    {
        if ($window === []) {
            return;
        }
        $from = isset($window['date_from']) ? new \DateTimeImmutable($window['date_from']) : null;
        $to = isset($window['date_to']) ? new \DateTimeImmutable($window['date_to']) : null;
        foreach ($records as $record) {
            $value = is_array($record) ? ($record['last_updated'] ?? null) : null;
            if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z?$/D', $value)) {
                throw new OcpiException('Partner source record lacks a valid OCPI window timestamp.');
            }
            $instant = StoredSourceTimestamp::parse($value);
            if ($instant === null || ($from !== null && $instant < $from)
                || ($to !== null && $instant >= $to)) {
                throw new OcpiException('Partner source record violated the requested OCPI date window.');
            }
        }
    }
}
