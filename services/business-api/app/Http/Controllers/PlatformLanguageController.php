<?php

namespace App\Http\Controllers;

use App\Security\AdminTransactionAuthority;
use App\Services\Platform\LanguageActivation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PlatformLanguageController extends Controller
{
    public function configuration(LanguageActivation $languages): JsonResponse
    {
        return response()->json($languages->configuration())->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, LanguageActivation $languages): JsonResponse
    {
        return DB::transaction(function () use ($request, $languages) {
            AdminTransactionAuthority::requireCurrent($request->user());

            return response()->json($languages->configuration())->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function update(Request $request, LanguageActivation $languages): JsonResponse
    {
        return DB::transaction(function () use ($request, $languages) {
            $actor = AdminTransactionAuthority::requireCurrent($request->user());
            $values = $request->validate([
                'arabic_enabled' => 'required|boolean',
                'expected_revision' => 'required|integer|min:1|max:9007199254740991',
                'default_language' => 'prohibited',
                'enabled_languages' => 'prohibited',
                'english_enabled' => 'prohibited',
            ]);
            $row = $languages->row(true);
            $revision = (int) $row->revision;
            abort_unless($revision === (int) $values['expected_revision'], 409,
                'Language configuration changed. Refresh before saving.');
            $enabled = (bool) $values['arabic_enabled'];
            if ((bool) $row->enabled !== $enabled) {
                abort_unless($revision < 9007199254740991, 409, 'Language configuration revision exhausted.');
                DB::table('platform_settings')->where('key', LanguageActivation::KEY)->update([
                    'enabled' => $enabled, 'revision' => $revision + 1, 'updated_at' => now(),
                ]);
                DB::table('audit_events')->insert([
                    'actor_id' => $actor->id,
                    'action' => 'platform.language_activation_changed',
                    'subject' => 'ar:'.($enabled ? 'disabled:enabled' : 'enabled:disabled').':'.($revision + 1),
                    'created_at' => now(),
                ]);
            }

            return response()->json($languages->configuration())->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
