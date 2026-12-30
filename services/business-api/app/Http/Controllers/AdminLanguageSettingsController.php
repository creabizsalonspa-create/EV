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
            $policy = PlatformLanguages::recordedPolicy($this->setting()->firstOrFail());
            abort_if($policy === null, 409, 'The recorded language settings are invalid.');

            return $this->configuration($policy['enabled'], $policy['revision']);
        });
    }

    public function update(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $values = $request->validate([
                'arabic_enabled' => 'required|boolean:strict',
                'expected_revision' => 'required|integer|min:1|max:'.PlatformLanguages::MAX_REVISION,
                'default_language' => 'prohibited',
                'enabled_languages' => 'prohibited',
            ]);
            $policy = PlatformLanguages::recordedPolicy($this->setting()->lockForUpdate()->firstOrFail());
            abort_if($policy === null, 409, 'The recorded language settings are invalid.');
            $revision = $policy['revision'];
            abort_unless($revision === (int) $values['expected_revision'], 409,
                'Language settings changed. Refresh before saving.');

            $enabled = $values['arabic_enabled'];
            if ($enabled === $policy['enabled']) {
                return $this->configuration($enabled, $revision);
            }

            abort_unless($revision < PlatformLanguages::MAX_REVISION, 409, 'Language settings revision limit reached.');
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
