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
        $revision = (int) ($setting->revision ?? 0);
        $valid = $revision >= 1 && $revision <= 9007199254740991;

        return [
            'default_language' => 'en',
            'enabled_languages' => self::languages($valid && (bool) ($setting->enabled ?? false)),
            'revision' => $valid ? $revision : null,
        ];
    }

    /** Call within the same transaction as an explicit locale write. */
    public static function requireEnabled(string $locale): void
    {
        if ($locale === 'en') {
            return;
        }
        $setting = DB::table('platform_settings')->where('name', self::ARABIC_SETTING)->lockForUpdate()->first();
        if ($locale !== 'ar' || $setting === null || ! $setting->enabled || (int) $setting->revision < 1 || (int) $setting->revision > 9007199254740991) {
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
