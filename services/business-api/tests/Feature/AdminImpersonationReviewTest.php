<?php

namespace Tests\Feature;

use App\Models\User;
use App\Security\AdminTotp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class AdminImpersonationReviewTest extends TestCase
{
    use RefreshDatabase;

    private function verify(User $admin): void
    {
        $this->actingAs($admin);
        $secret = $this->postJson('/api/admin/second-factor/begin', ['password' => 'password'])->assertOk()->json('secret');
        $this->postJson('/api/admin/second-factor/confirm', [
            'code' => AdminTotp::codeAtStep($secret, intdiv(now()->timestamp, 30)),
        ])->assertOk();
    }

    public function test_independent_review_is_mfa_bound_and_never_assumes_target_identity(): void
    {
        $requester = User::factory()->create(['role' => 'admin']);
        $reviewer = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'customer']);
        $url = '/api/admin/impersonation-reviews';
        $body = ['target_id' => $target->id, 'purpose' => 'support_diagnosis', 'reason' => 'Synthetic customer support review reference.'];
        $this->postJson($url, $body)->assertUnauthorized();
        $this->actingAs($requester)->postJson($url, $body)->assertForbidden();
        $this->verify($requester);
        $id = $this->postJson($url, $body)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('state', 'pending')->assertJsonPath('session_granted', false)->json('id');
        $this->postJson($url, $body)->assertConflict();
        $this->postJson($url, array_replace($body, ['target_id' => $reviewer->id]))->assertForbidden();
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'approve'])->assertForbidden();
        $this->assertNotSame($body['reason'], DB::table('admin_impersonation_reviews')->where('id', $id)->value('reason_encrypted'));

        $this->verify($reviewer);
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'approve'])->assertOk()
            ->assertJsonPath('state', 'approved_for_review')->assertJsonPath('reviewer_id', $reviewer->id)
            ->assertJsonPath('target_identity_assumed', false)->assertJsonPath('execution_available', false);
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'approve'])->assertConflict();
        $this->assertAuthenticatedAs($reviewer);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('admin_impersonation_reviews', 1);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'like', 'admin.impersonation_review.%')->count());
    }

    public function test_exact_expiry_and_credential_proofs_are_enforced_without_session_grants(): void
    {
        $requester = User::factory()->create(['role' => 'admin']);
        $reviewer = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create();
        $url = '/api/admin/impersonation-reviews';
        $this->verify($requester);
        $body = ['target_id' => $target->id, 'purpose' => 'account_issue_review',
            'reason' => 'Synthetic support access review reference.'];
        $id = $this->postJson($url, $body)->assertCreated()->json('id');
        $this->travel(900)->seconds();
        $this->verify($reviewer);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.state', 'expired')
            ->assertJsonMissingPath('data.0.requester_credential_proof')
            ->assertJsonMissingPath('data.0.target_credential_proof')
            ->assertJsonMissingPath('data.0.requester_factor_proof');
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'approve'])->assertConflict();
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'deny'])->assertConflict();

        // The reviewer may request a new review, but the original requester
        // must independently decide it with a fresh TOTP verification.
        $new = $this->postJson($url, $body)->assertCreated()->json('id');
        DB::table('users')->where('id', $target->id)->update(['password' => Hash::make('rotated-synthetic-password')]);
        $this->actingAs($requester)->withSession([
            'admin_second_factor_user_id' => $requester->id,
            'admin_second_factor_verified_at' => now()->timestamp,
            'admin_second_factor_enrollment_proof' => hash('sha256', DB::table('admin_second_factors')->where('user_id', $requester->id)->value('encrypted_secret')),
        ]);
        $this->postJson($url.'/'.$new.'/decision', ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseHas('admin_impersonation_reviews', ['id' => $new, 'state' => 'pending']);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_stale_target_and_expired_reviews_cannot_be_approved(): void
    {
        $requester = User::factory()->create(['role' => 'admin']);
        $reviewer = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create();
        $url = '/api/admin/impersonation-reviews';
        $this->verify($requester);
        $id = $this->postJson($url, ['target_id' => $target->id, 'purpose' => 'account_issue_review',
            'reason' => 'Synthetic account issue review reference.'])->assertCreated()->json('id');
        DB::table('users')->where('id', $target->id)->increment('auth_epoch');
        $this->verify($reviewer);
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'approve'])->assertConflict();
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'deny'])->assertOk()->assertJsonPath('state', 'denied');
        $this->travel(300)->seconds();
        $this->getJson($url)->assertForbidden();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
