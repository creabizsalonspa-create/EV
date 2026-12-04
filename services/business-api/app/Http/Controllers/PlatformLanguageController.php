<?php

namespace App\Http\Controllers;

use App\Security\AdminTransactionAuthority;
use App\Services\Localization\PlatformLanguages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PlatformLanguageController extends Controller
{
    public function show(PlatformLanguages $languages)
    {
        return response()->json($languages->configuration())->header('Cache-Control', 'no-store');
    }

    public function settings(Request $request, PlatformLanguages $languages)
    {
        $configuration = DB::transaction(function () use ($request, $languages) {
            AdminTransactionAuthority::requireCurrent($request->user());

            return $languages->configuration();
        });

        return response()->view('admin-language-settings', compact('configuration'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, PlatformLanguages $languages)
    {
        DB::transaction(function () use ($request, $languages) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $values = $request->validate([
                'arabic_enabled' => 'required|boolean',
                'language_revision' => 'required|integer|min:1|max:9007199254740990',
            ]);

            $setting = $languages->settings()->lockForUpdate()->first();
            abort_unless($setting && (int) $setting->revision === (int) $values['language_revision'],
                409, 'Language settings changed. Refresh before saving.');

            $enabled = (bool) $values['arabic_enabled'];
            if ((bool) $setting->enabled !== $enabled) {
                $revision = (int) $setting->revision + 1;
                $languages->settings()->update(['enabled' => $enabled, 'revision' => $revision]);
                DB::table('audit_events')->insert([
                    'actor_id' => $actor->id,
                    'action' => $enabled ? 'admin.settings.arabic_enabled' : 'admin.settings.arabic_disabled',
                    'subject' => 'language.ar:'.$revision,
                    'created_at' => now('UTC'),
                ]);
            }
        }, 3);

        return $request->expectsJson()
            ? $this->show($languages)
            : to_route('admin.settings.languages');
    }
}
