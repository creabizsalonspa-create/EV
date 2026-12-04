<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformLanguagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_current_admin_can_change_languages_and_each_change_is_audited(): void
    {
        $path = '/admin/settings/languages';
        $change = ['arabic_enabled' => true, 'language_revision' => 1];
        $this->putJson($path, $change)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->putJson($path, $change)->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get($path)->assertOk()->assertSee('Language Management');
        $this->putJson($path, $change)->assertOk()->assertJsonPath('enabled_languages', ['en', 'ar']);
        $this->putJson($path, $change)->assertConflict();
        $this->putJson($path, ['arabic_enabled' => true, 'language_revision' => 2])->assertOk();
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $admin->id, 'action' => 'admin.settings.arabic_enabled', 'subject' => 'language.ar:2',
        ]);

        $this->putJson($path, ['arabic_enabled' => false, 'language_revision' => 2])
            ->assertOk()->assertJsonPath('enabled_languages', ['en']);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $admin->id, 'action' => 'admin.settings.arabic_disabled', 'subject' => 'language.ar:3',
        ]);
    }

    public function test_public_configuration_preserves_regions_and_disabled_language_preferences(): void
    {
        foreach (['/api/config', '/api/v1/config'] as $path) {
            $this->getJson($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('default_language', 'en')->assertJsonPath('enabled_languages', ['en']);
        }
        $before = $this->getJson('/api/regions')->assertOk()->assertHeader('X-Enabled-Languages', 'en')->json();

        $customer = User::factory()->create();
        $customer->forceFill(['locale' => 'ar'])->save();
        $this->actingAs($customer)->patchJson('/api/profile', ['name' => 'Updated'])->assertOk()->assertJsonPath('locale', 'ar');
        $this->patchJson('/api/profile', ['name' => 'Updated', 'locale' => 'ar'])->assertUnprocessable();
        $this->assertSame('ar', $customer->fresh()->locale);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->putJson('/admin/settings/languages', ['arabic_enabled' => true, 'language_revision' => 1])->assertOk();
        $this->getJson('/api/regions')->assertOk()->assertHeader('X-Enabled-Languages', 'en,ar')->assertExactJson($before);
        $this->actingAs($customer)->patchJson('/api/profile', ['name' => 'Updated', 'locale' => 'ar'])
            ->assertOk()->assertJsonPath('locale', 'ar');
    }

    public function test_disabled_arabic_registration_is_rejected_before_account_creation(): void
    {
        foreach (['/api/register', '/api/v1/register'] as $path) {
            $this->postJson($path, ['name' => 'New account', 'email' => 'new@example.test',
                'password' => 'synthetic-password-123', 'locale' => 'ar'])
                ->assertUnprocessable()->assertJsonValidationErrors('locale');
        }
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
    }

    public function test_language_settings_require_admin_mfa_when_enforced(): void
    {
        config(['admin_security.enforce_in_local_tests' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson('/admin/settings/languages', [
            'arabic_enabled' => true, 'language_revision' => 1,
        ])->assertForbidden()->assertJsonPath('admin_second_factor_required', true);

        $this->assertDatabaseHas('platform_configuration', [
            'key' => 'language.ar', 'enabled' => false, 'revision' => 1,
        ]);
    }

    public function test_native_registration_stores_arabic_only_when_enabled(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->putJson('/admin/settings/languages', ['arabic_enabled' => true, 'language_revision' => 1])
            ->assertOk();
        auth()->forgetGuards();

        $this->postJson('/api/v1/register', [
            'name' => 'Native account', 'email' => 'native-language@example.test',
            'password' => 'synthetic-password-123', 'locale' => 'ar',
        ])->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'native-language@example.test', 'locale' => 'ar']);
    }
}
