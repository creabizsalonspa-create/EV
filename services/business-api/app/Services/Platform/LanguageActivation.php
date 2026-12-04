<?php

namespace App\Services\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class LanguageActivation
{
    public const KEY = 'arabic_enabled';

    public function row(bool $lock = false): object
    {
        if ($lock && DB::transactionLevel() < 1) {
            throw new LogicException('Language activation lock requires a transaction.');
        }
        $query = DB::table('platform_settings')->where('key', self::KEY);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row && (int) $row->revision >= 1 && (int) $row->revision <= 9007199254740991,
            503, 'Language configuration is unavailable.');

        return $row;
    }

    public function configuration(?object $row = null): array
    {
        $row ??= $this->row();
        $enabled = (bool) $row->enabled;

        return [
            'default_language' => 'en',
            'enabled_languages' => $enabled ? ['en', 'ar'] : ['en'],
            'arabic_enabled' => $enabled,
            'language_revision' => (int) $row->revision,
        ];
    }

    public function effectiveLocale(mixed $preferred): string
    {
        return $preferred === 'ar' && $this->configuration()['arabic_enabled'] ? 'ar' : 'en';
    }

    /** Called within the same transaction as a new preference write. */
    public function requireEnabled(string $locale): void
    {
        if ($locale === 'en') {
            return;
        }
        if ($locale !== 'ar' || ! $this->configuration($this->row(true))['arabic_enabled']) {
            throw ValidationException::withMessages(['locale' => 'This language is not currently enabled.']);
        }
    }
}
