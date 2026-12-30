<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Configuration\PlatformLanguages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformLanguageSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = '/api/admin/settings/languages';

    public function test_public_language_configuration_defaults_to_english_and_preserves_regions(): void
    {
        foreach (['/api/regions', '/api/v1/regions'] as $path) {
            $legacy = $this->getJson($path)->assertOk()->json();
            $this->assertNotEmpty($legacy);
            $config = $this->getJson($path.'?include=languages')->assertOk()
                ->assertJsonPath('default_language', 'en')
                ->assertJsonPath('enabled_languages', ['en']);
            $this->assertSame($legacy, $config->json('regions'));
            $this->assertStringContainsString('no-store', $config->headers->get('Cache-Control'));
        }
    }

    public function test_only_current_super_admin_can_change_language_settings_and_real_changes_are_audited(): void
    {
        $enable = ['arabic_enabled' => true, 'expected_revision' => 1];
        $this->getJson(self::SETTINGS)->assertUnauthorized();
        $this->putJson(self::SETTINGS, $enable)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'vendor']));
        $this->getJson(self::SETTINGS)->assertForbidden();
        $this->putJson(self::SETTINGS, $enable)->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('revision', 1)
            ->assertJsonPath('arabic_enabled', false);
        $this->putJson(self::SETTINGS, [...$enable, 'enabled_languages' => ['ar']])
            ->assertUnprocessable()->assertJsonValidationErrors('enabled_languages');
        $this->putJson(self::SETTINGS, $enable)->assertOk()->assertJsonPath('revision', 2)
            ->assertJsonPath('enabled_languages', ['en', 'ar']);
        $this->getJson('/api/v1/regions?include=languages')->assertJsonPath('enabled_languages', ['en', 'ar']);

        $this->putJson(self::SETTINGS, ['arabic_enabled' => false, 'expected_revision' => 1])->assertConflict();
        $this->putJson(self::SETTINGS, ['arabic_enabled' => true, 'expected_revision' => 2])
            ->assertOk()->assertJsonPath('revision', 2);
        $this->putJson(self::SETTINGS, ['arabic_enabled' => false, 'expected_revision' => 2])
            ->assertOk()->assertJsonPath('revision', 3)->assertJsonPath('enabled_languages', ['en']);
        $this->getJson('/api/regions?include=languages')->assertJsonPath('enabled_languages', ['en']);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $admin->id,
            'action' => 'platform.language.arabic_enabled', 'subject' => 'language.arabic:2']);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $admin->id,
            'action' => 'platform.language.arabic_disabled', 'subject' => 'language.arabic:3']);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'like', 'platform.language.%')->count());
    }

    public function test_missing_policy_fails_closed_without_preventing_english_registration(): void
    {
        DB::table('platform_settings')->where('name', 'language.arabic')->delete();
        $this->getJson('/api/v1/regions?include=languages')->assertOk()
            ->assertJsonPath('enabled_languages', ['en'])->assertJsonPath('revision', null);
        $data = ['name' => 'Language test', 'email' => 'locale-test@example.com', 'password' => 'long-example-password'];
        $this->postJson('/api/v1/register', $data + ['locale' => 'ar'])->assertUnprocessable()->assertJsonValidationErrors('locale');
        $this->assertDatabaseMissing('users', ['email' => $data['email']]);
        $this->postJson('/api/v1/register', $data + ['locale' => 'en'])->assertCreated()->assertJsonPath('user.locale', 'en');
    }

    public function test_malformed_stored_revision_keeps_english_and_rejects_admin_changes(): void
    {
        DB::table('platform_settings')->where('name', PlatformLanguages::ARABIC_SETTING)
            ->update(['enabled' => true, 'revision' => PlatformLanguages::MAX_REVISION + 1]);
        $this->getJson('/api/regions?include=languages')->assertOk()
            ->assertJsonPath('enabled_languages', ['en'])->assertJsonPath('revision', null);
        $data = ['name' => 'Language test', 'email' => 'stale-policy@example.com', 'password' => 'long-example-password'];
        $this->postJson('/api/v1/register', $data + ['locale' => 'ar'])
            ->assertUnprocessable()->assertJsonValidationErrors('locale');

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson(self::SETTINGS)->assertConflict();
        $this->putJson(self::SETTINGS, ['arabic_enabled' => false, 'expected_revision' => 1])->assertConflict();
        $this->assertDatabaseHas('platform_settings', [
            'name' => PlatformLanguages::ARABIC_SETTING, 'enabled' => true,
            'revision' => PlatformLanguages::MAX_REVISION + 1,
        ]);
        $this->assertSame(0, DB::table('audit_events')->where('action', 'like', 'platform.language.%')->count());
    }

    public function test_only_unambiguous_stored_boolean_and_revision_encodings_are_accepted(): void
    {
        foreach ([[true, true], [1, true], ['1', true], ['t', true],
            [false, false], [0, false], ['0', false], ['f', false]] as [$stored, $expected]) {
            $this->assertSame(['enabled' => $expected, 'revision' => 2],
                PlatformLanguages::recordedPolicy((object) ['enabled' => $stored, 'revision' => '2']));
        }

        foreach ([null, 'false', 'enabled', 2, 1.0] as $enabled) {
            $this->assertNull(PlatformLanguages::recordedPolicy((object) ['enabled' => $enabled, 'revision' => 2]));
        }

        foreach ([null, '02', '2bad', 2.0, true, 0, (string) (PlatformLanguages::MAX_REVISION + 1)] as $revision) {
            $this->assertNull(PlatformLanguages::recordedPolicy((object) ['enabled' => true, 'revision' => $revision]));
        }
    }

    public function test_native_registration_respects_language_policy(): void
    {
        $data = ['name' => 'Native Arabic test', 'email' => 'native-locale@example.com', 'password' => 'long-example-password', 'locale' => 'ar'];
        $this->postJson('/api/v1/register', $data)->assertUnprocessable()->assertJsonValidationErrors('locale');
        $this->assertDatabaseMissing('users', ['email' => $data['email']]);
        $this->enableArabicFixture();
        $this->postJson('/api/v1/register', $data)->assertCreated()->assertJsonPath('user.locale', 'ar');
    }

    public function test_disabled_preference_is_preserved_and_explicit_selection_is_rejected_until_enabled(): void
    {
        $user = User::factory()->create(['locale' => 'ar']);
        $this->actingAs($user);
        $this->patchJson('/api/profile', ['name' => 'Updated profile', 'locale' => 'ar'])
            ->assertUnprocessable()->assertJsonValidationErrors('locale');
        $this->patchJson('/api/profile', ['name' => 'Updated profile'])
            ->assertOk()->assertJsonPath('locale', 'ar');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'ar']);

        $this->enableArabicFixture();
        $this->patchJson('/api/profile', ['name' => 'Updated profile', 'locale' => 'ar'])
            ->assertOk()->assertJsonPath('locale', 'ar');
    }
}
