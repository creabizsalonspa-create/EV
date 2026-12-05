<?php

namespace Tests\Feature;

use App\Models\AccountPrivacyRequest;
use App\Models\User;
use App\Models\VendorOps\VendorCompany;
use App\Services\Privacy\ErasureRetentionAssessment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ErasureRetentionAssessmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_assessment_is_case_scoped_private_read_only_and_never_authorizes_erasure(): void
    {
        $owner = User::factory()->create(['role' => 'vendor']);
        $other = User::factory()->create(['role' => 'vendor']);
        $admin = User::factory()->create(['role' => 'admin']);
        $case = $this->actingAs($owner)->postJson('/api/account/privacy-requests', [
            'kind' => 'erasure', 'details' => 'Review my private retained account data.',
        ])->assertCreated()->json('id');
        VendorCompany::create([
            'owner_id' => $owner->id, 'legal_name' => 'PRIVATE BUSINESS', 'country' => 'AE',
            'status' => 'approved', 'trade_license_number' => 'PRIVATE-TRADE-LICENSE',
            'license_expires_on' => now()->addYear()->toDateString(),
        ]);
        $owner->createToken('retention-review');
        $url = '/api/admin/privacy-requests/'.$case.'/erasure-assessment';
        $this->getJson($url)->assertForbidden();
        $this->actingAs($other)->getJson($url)->assertForbidden();
        $response = $this->actingAs($admin)->getJson($url)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('request_id', $case)->assertJsonPath('owner_id', $owner->id)
            ->assertJsonPath('case_status', 'pending')->assertJsonPath('execution_authorized', false)
            ->assertJsonPath('automated_erasure_performed', false)->assertJsonPath('legal_retention_verified', false)
            ->assertJsonCount(7, 'dependencies');
        $states = array_column($response->json('dependencies'), 'state', 'key');
        $this->assertSame('present', $states['business_relationships']);
        $this->assertSame('present', $states['privacy_records']);
        $this->assertSame('present', $states['active_credentials']);
        $this->assertSame('not_observed', $states['financial_records']);
        $this->assertSame('unknown', $states['external_and_legal_retention']);
        $this->assertStringNotContainsString('PRIVATE', $response->getContent());
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'account_status' => 'active']);
        $this->assertDatabaseHas('account_privacy_requests', ['id' => $case, 'status' => 'pending']);
        $this->assertDatabaseCount('vendor_companies', 1);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('audit_events', ['actor_id' => $admin->id,
            'action' => 'privacy.erasure.retention_assessed', 'subject' => (string) $case]);
        $this->actingAs($owner)->postJson('/api/account/privacy-requests/'.$case.'/withdraw')->assertOk();
        $this->actingAs($admin)->getJson($url)->assertStatus(409);
    }

    public function test_non_erasure_and_self_assessment_are_refused(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $case = $this->actingAs($owner)->postJson('/api/account/privacy-requests', [
            'kind' => 'access', 'details' => 'Review access to my personal records.',
        ])->assertCreated()->json('id');
        $this->actingAs($admin)->getJson('/api/admin/privacy-requests/'.$case.'/erasure-assessment')->assertStatus(409);
        $own = $this->postJson('/api/account/privacy-requests', [
            'kind' => 'erasure', 'details' => 'Review my administrator account records.',
        ])->assertCreated()->json('id');
        $this->getJson('/api/admin/privacy-requests/'.$own.'/erasure-assessment')->assertForbidden();
        $this->assertSame(0, DB::table('audit_events')->where('action', 'privacy.erasure.retention_assessed')->count());
    }

    public function test_credentials_assessment_uses_configured_local_session_store_and_does_not_infer_external_absence(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $case = $this->actingAs($owner)->postJson('/api/account/privacy-requests', [
            'kind' => 'erasure', 'details' => 'Review my retained account data.',
        ])->assertCreated()->json('id');
        $request = AccountPrivacyRequest::findOrFail($case);
        $state = function () use ($owner, $request) {
            $report = DB::transaction(fn () => app(ErasureRetentionAssessment::class)->inspect($owner, $request));

            return array_column($report['dependencies'], 'state', 'key')['active_credentials'];
        };

        Schema::create('retention_test_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
        });
        try {
            config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'retention_test_sessions']);
            DB::table('retention_test_sessions')->insert(['user_id' => $other->id]);
            $this->assertSame('not_observed', $state());
            DB::table('retention_test_sessions')->insert(['user_id' => $owner->id]);
            $this->assertSame('present', $state());

            config(['session.table' => 'retention_missing_sessions']);
            $this->assertSame('unknown', $state());
            config(['session.table' => 'retention_test_sessions', 'session.connection' => 'unassessed_external_store']);
            $this->assertSame('unknown', $state());
            config(['session.driver' => 'file', 'session.connection' => null]);
            $this->assertSame('unknown', $state());

            $owner->createToken('retention-review');
            $this->assertSame('present', $state());
        } finally {
            Schema::dropIfExists('retention_test_sessions');
        }
    }

    public function test_missing_store_preserves_positive_evidence_from_other_store_and_unknown_without_it(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $case = $this->actingAs($owner)->postJson('/api/account/privacy-requests', [
            'kind' => 'erasure', 'details' => 'Review my retained account data.',
        ])->assertCreated()->json('id');
        DB::table('vehicles')->insert([
            'user_id' => $owner->id, 'name' => 'PRIVATE VEHICLE',
            'connector_type' => 'type2', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $url = '/api/admin/privacy-requests/'.$case.'/erasure-assessment';
        $this->actingAs($admin);
        Schema::rename('reservations', 'retention_test_reservations');
        try {
            $response = $this->getJson($url)->assertOk()
                ->assertJsonPath('execution_authorized', false);
            $states = array_column($response->json('dependencies'), 'state', 'key');
            $this->assertSame('present', $states['charging_records']);
            $this->assertStringNotContainsString('PRIVATE VEHICLE', $response->getContent());
            DB::table('vehicles')->where('user_id', $owner->id)->delete();
            $states = array_column($this->getJson($url)->assertOk()->json('dependencies'), 'state', 'key');
            $this->assertSame('unknown', $states['charging_records']);
        } finally {
            Schema::rename('retention_test_reservations', 'reservations');
        }
        $states = array_column($this->getJson($url)->assertOk()->json('dependencies'), 'state', 'key');
        $this->assertSame('not_observed', $states['charging_records']);
    }
}
