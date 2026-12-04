<?php

namespace Tests\Feature;

use App\Http\Controllers\PlatformLanguageController;
use App\Models\User;
use App\Services\Platform\LanguageActivation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PlatformLanguageActivationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/admin/settings/languages';

    public function test_global_default_activation_and_refresh_preserve_region_and_preference_data(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['locale' => 'ar']);
        $vendor = User::factory()->create(['role' => 'vendor', 'locale' => 'ar']);
        $initial = ['default_language' => 'en', 'enabled_languages' => ['en'], 'arabic_enabled' => false, 'language_revision' => 1];
        foreach (['/api/config', '/api/v1/config'] as $url) {
            $this->getJson($url)->assertOk()->assertExactJson($initial)->assertHeader('Cache-Control', 'no-store, private');
        }
        $regions = $this->getJson('/api/regions')->assertOk()->assertHeader('X-Enabled-Languages', 'en')->json();
        $this->assertSame('en', app(LanguageActivation::class)->effectiveLocale($customer->locale));
        $this->actingAs($admin)->getJson(self::ADMIN)->assertOk()->assertExactJson($initial);
        $this->putJson(self::ADMIN, ['arabic_enabled' => true, 'expected_revision' => 1])
            ->assertOk()->assertJsonPath('enabled_languages', ['en', 'ar'])->assertJsonPath('language_revision', 2);
        $this->getJson('/api/config')->assertJsonPath('enabled_languages', ['en', 'ar']);
        $this->getJson('/api/v1/config')->assertJsonPath('language_revision', 2);
        $this->assertSame('ar', app(LanguageActivation::class)->effectiveLocale($vendor->locale));
        $this->assertSame($regions, $this->getJson('/api/regions')->assertHeader('X-Enabled-Languages', 'en,ar')->json());
        $this->putJson(self::ADMIN, ['arabic_enabled' => false, 'expected_revision' => 1])->assertConflict();
        $this->putJson(self::ADMIN, ['arabic_enabled' => false, 'expected_revision' => 2])
            ->assertOk()->assertJsonPath('enabled_languages', ['en'])->assertJsonPath('language_revision', 3);
        $this->putJson(self::ADMIN, ['arabic_enabled' => false, 'expected_revision' => 3])->assertOk()->assertJsonPath('language_revision', 3);
        foreach ([$customer, $vendor] as $actor) {
            $this->assertSame('ar', $actor->fresh()->locale);
        }
        $this->assertSame('en', app(LanguageActivation::class)->effectiveLocale('ar'));
        $this->assertSame('en', app(LanguageActivation::class)->effectiveLocale('fr'));
        $this->assertSame($regions, $this->getJson('/api/regions')->assertHeader('X-Enabled-Languages', 'en')->json());
        $this->assertDatabaseHas('audit_events', ['actor_id' => $admin->id, 'action' => 'platform.language_activation_changed', 'subject' => 'ar:disabled:enabled:2']);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $admin->id, 'action' => 'platform.language_activation_changed', 'subject' => 'ar:enabled:disabled:3']);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'platform.language_activation_changed')->count());
    }

    public function test_disabled_locale_cannot_be_selected_and_unrelated_profile_save_retains_preference(): void
    {
        foreach (['customer', 'vendor', 'admin'] as $role) {
            $user = User::factory()->create(['role' => $role, 'locale' => 'ar']);
            $this->actingAs($user)->patchJson('/api/profile', ['name' => 'Renamed account'])->assertOk()->assertJsonPath('locale', 'ar');
            $this->patchJson('/api/profile', ['name' => 'Not saved', 'locale' => 'ar'])->assertUnprocessable()->assertJsonValidationErrors('locale');
            $this->assertSame('Renamed account', $user->fresh()->name);
            $this->assertSame('ar', $user->fresh()->locale);
        }
        auth()->guard('web')->logout();
        foreach (['/api/register', '/api/v1/register'] as $index => $path) {
            $data = ['name' => 'Synthetic account', 'email' => 'language-'.$index.'@example.test', 'password' => 'SyntheticPassword123!', 'locale' => 'ar'];
            $this->postJson($path, $data)->assertUnprocessable()->assertJsonValidationErrors('locale');
            $this->assertDatabaseMissing('users', ['email' => $data['email']]);
        }
        DB::table('platform_settings')->where('key', 'arabic_enabled')->update(['enabled' => true]);
        $this->postJson('/api/v1/register', ['name' => 'Synthetic Arabic account', 'email' => 'language-enabled@example.test', 'password' => 'SyntheticPassword123!', 'locale' => 'ar'])
            ->assertCreated()->assertJsonPath('user.locale', 'ar');
    }

    public function test_non_admin_and_revoked_admin_cannot_change_activation_or_disable_english(): void
    {
        $payload = ['arabic_enabled' => true, 'expected_revision' => 1];
        $this->putJson(self::ADMIN, $payload)->assertUnauthorized();
        foreach (['customer', 'vendor'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->getJson(self::ADMIN)->assertForbidden();
            $this->putJson(self::ADMIN, $payload)->assertForbidden();
        }
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson(self::ADMIN, $payload + ['english_enabled' => false])->assertUnprocessable();
        $this->putJson(self::ADMIN, $payload + ['enabled_languages' => ['ar']])->assertUnprocessable();
        $this->putJson(self::ADMIN, $payload + ['default_language' => 'ar'])->assertUnprocessable();
        $request = Request::create(self::ADMIN, 'PUT', $payload);
        $request->setUserResolver(fn () => $admin);
        DB::table('users')->where('id', $admin->id)->increment('auth_epoch');
        try {
            app(PlatformLanguageController::class)->update($request, app(LanguageActivation::class));
            $this->fail('Revoked administrator changed global language activation.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertDatabaseHas('platform_settings', ['key' => 'arabic_enabled', 'enabled' => false, 'revision' => 1]);
        $this->assertSame(0, DB::table('audit_events')->where('action', 'platform.language_activation_changed')->count());
    }
}
