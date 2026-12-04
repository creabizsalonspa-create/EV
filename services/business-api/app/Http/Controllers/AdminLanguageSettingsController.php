<?php

namespace App\Http\Controllers;

use App\Security\AdminTransactionAuthority;
use App\Services\Configuration\PlatformLanguages;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminLanguageSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            AdminTransactionAuthority::requireCurrent($request->user());
            $setting = $this->setting()->firstOrFail();

            return $this->configuration((bool) $setting->enabled, (int) $setting->revision);
        });
    }

    public function update(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $values = $request->validate([
                'arabic_enabled' => 'required|boolean:strict',
                'expected_revision' => 'required|integer|min:1|max:9007199254740991',
                'default_language' => 'prohibited',
                'enabled_languages' => 'prohibited',
            ]);
            $setting = $this->setting()->lockForUpdate()->firstOrFail();
            $revision = (int) $setting->revision;
            abort_unless($revision === (int) $values['expected_revision'], 409,
                'Language settings changed. Refresh before saving.');

            $enabled = $values['arabic_enabled'];
            if ($enabled === (bool) $setting->enabled) {
                return $this->configuration($enabled, $revision);
            }

            abort_unless($revision < 9007199254740991, 409, 'Language settings revision limit reached.');
            $revision++;
            $this->setting()->update(['enabled' => $enabled, 'revision' => $revision]);
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => $enabled ? 'platform.language.arabic_enabled' : 'platform.language.arabic_disabled',
                'subject' => PlatformLanguages::ARABIC_SETTING.':'.$revision,
                'created_at' => now('UTC'),
            ]);

            return $this->configuration($enabled, $revision);
        }, 3);
    }

    private function setting(): Builder
    {
        return DB::table('platform_settings')->where('name', PlatformLanguages::ARABIC_SETTING);
    }

    private function configuration(bool $enabled, int $revision): JsonResponse
    {
        return response()->json([
            'default_language' => 'en',
            'enabled_languages' => PlatformLanguages::languages($enabled),
            'arabic_enabled' => $enabled,
            'revision' => $revision,
        ])->header('Cache-Control', 'private, no-store');
    }
}
