<?php

namespace App\Services\Configuration;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;

final class PlatformLanguages
{
    public const ARABIC_SETTING = 'language.arabic';

    public const MAX_REVISION = 9007199254740991;

    public static function enabled(): array
    {
        return self::configuration()['enabled_languages'];
    }

    public static function configuration(): array
    {
        try {
            $setting = DB::table('platform_settings')->where('name', self::ARABIC_SETTING)->first();
        } catch (QueryException $exception) {
            report($exception);
            $setting = null;
        }
        $policy = self::recordedPolicy($setting);

        return [
            'default_language' => 'en',
            'enabled_languages' => self::languages($policy['enabled'] ?? false),
            'revision' => $policy['revision'] ?? null,
        ];
    }

    /** @return array{enabled: bool, revision: int}|null */
    public static function recordedPolicy(?object $setting): ?array
    {
        // SQLite uses integers. PostgreSQL drivers can return boolean text.
        $enabled = match ($setting->enabled ?? null) {
            true, 1, '1', 't' => true,
            false, 0, '0', 'f' => false,
            default => null,
        };
        $storedRevision = $setting->revision ?? null;
        if (! is_int($storedRevision) && ! is_string($storedRevision)) {
            return null;
        }
        $revision = (int) $storedRevision;
        if ($enabled === null || $revision < 1 || $revision > self::MAX_REVISION
            || (is_string($storedRevision) && (string) $revision !== $storedRevision)) {
            return null;
        }

        return ['enabled' => $enabled, 'revision' => $revision];
    }

    /** Call within the same transaction as an explicit locale write. */
    public static function requireEnabled(string $locale): void
    {
        if ($locale === 'en') {
            return;
        }
        $policy = $locale === 'ar'
            ? self::recordedPolicy(DB::table('platform_settings')->where('name', self::ARABIC_SETTING)->lockForUpdate()->first())
            : null;
        if (! ($policy['enabled'] ?? false)) {
            throw ValidationException::withMessages(['locale' => 'This language is not enabled.']);
        }
    }

    public static function selectionRule(): In
    {
        return Rule::in(self::enabled());
    }

    public static function languages(bool $arabicEnabled): array
    {
        return $arabicEnabled ? ['en', 'ar'] : ['en'];
    }
}
