<?php

namespace App\Services\Configuration;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

final class PlatformLanguages
{
    public const ARABIC_SETTING = 'language.arabic';

    public static function enabled(): array
    {
        $arabic = DB::table('platform_settings')->where('name', self::ARABIC_SETTING)->value('enabled');

        return self::languages((bool) $arabic);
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
