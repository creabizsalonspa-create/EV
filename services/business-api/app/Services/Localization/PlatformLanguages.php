<?php

namespace App\Services\Localization;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlatformLanguages
{
    public const ARABIC_KEY = 'language.ar';

    public function settings()
    {
        return DB::table('platform_configuration')->where('key', self::ARABIC_KEY);
    }

    public function configuration(): array
    {
        $setting = $this->settings()->first();

        return [
            'default_language' => 'en',
            'enabled_languages' => $setting?->enabled ? ['en', 'ar'] : ['en'],
            'language_revision' => (int) ($setting?->revision ?? 1),
        ];
    }

    public function effective(?string $locale): string
    {
        return $locale === 'ar' && $this->settings()->where('enabled', true)->exists() ? 'ar' : 'en';
    }

    public function requireEnabled(string $locale): void
    {
        if ($this->effective($locale) !== $locale) {
            throw ValidationException::withMessages([
                'locale' => 'This language is not enabled.',
            ]);
        }
    }
}
