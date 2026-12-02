<?php

namespace Tests\Feature;

use App\Models\User;
use App\Security\AdminTotp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_review_reasons_require_explicit_fresh_mfa_bound_audited_disclosure(): void
    {
        $requester = User::factory()->create(['role' => 'admin']);
        $reviewer = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create(['role' => 'customer']);
        $url = '/api/admin/impersonation-reviews';
        $reason = 'Synthetic private support reference for explicit disclosure.';
        $this->verify($requester);
        $created = $this->postJson($url, ['target_id' => $target->id,
            'purpose' => 'support_diagnosis', 'reason' => $reason])->assertCreated()
            ->assertJsonMissingPath('reason')->assertJsonPath('reason_available', true);
        $id = $created->json('id');
        $this->verify($reviewer);
        $this->getJson($url.'/0'.$id.'/reason')->assertNotFound();
        $this->getJson($url.'/9007199254740992/reason')->assertUnprocessable();
        $this->postJson($url.'/0'.$id.'/decision', ['decision' => 'deny'])->assertNotFound();
        $this->assertDatabaseHas('admin_impersonation_reviews', ['id' => $id, 'state' => 'pending']);
        $list = $this->getJson($url)->assertOk()->assertJsonMissingPath('data.0.reason')
            ->assertJsonPath('data.0.reason_available', true);
        $this->assertStringNotContainsString($reason, $list->getContent());
        $this->getJson($url.'/'.$id.'/reason')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('reason', $reason)->assertJsonPath('execution_available', false);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $reviewer->id, 'action' => 'admin.impersonation_review.reason_viewed',
            'subject' => (string) $id,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $reviewer->id, 'action' => 'admin.impersonation_review.index_viewed',
            'subject' => '1',
        ]);
        $this->travel(300)->seconds();
        $this->getJson($url.'/'.$id.'/reason')->assertForbidden();
        $this->actingAs($target)->getJson($url.'/'.$id.'/reason')->assertForbidden();
        $this->assertSame(1, DB::table('audit_events')->where('action', 'admin.impersonation_review.reason_viewed')->count());
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_corrupt_review_clock_and_reason_cannot_authorize_disclosure_or_approval(): void
    {
        $requester = User::factory()->create(['role' => 'admin']);
        $reviewer = User::factory()->create(['role' => 'admin']);
        $target = User::factory()->create();
        $url = '/api/admin/impersonation-reviews';
        $this->verify($requester);
        $id = $this->postJson($url, ['target_id' => $target->id, 'purpose' => 'support_diagnosis',
            'reason' => 'Synthetic support evidence integrity review.'])->assertCreated()->json('id');
        $row = DB::table('admin_impersonation_reviews')->find($id);
        $this->verify($reviewer);
        $this->assertDatabaseCount('admin_impersonation_reviews', 1);
        $query = DB::table('admin_impersonation_reviews')->where('id', $id);
        $query->update(['expires_at' => now('UTC')->addDay()->toISOString()]);
        $this->getJson($url)->assertConflict();
        $this->getJson($url.'/'.$id.'/reason')->assertConflict();
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'approve'])->assertConflict();
        $query->update(['expires_at' => $row->expires_at, 'reason_encrypted' => 'corrupt-private-evidence']);
        $this->getJson($url.'/'.$id.'/reason')->assertConflict();
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'approve'])->assertConflict();
        $this->assertSame(1, DB::table('audit_events')->where('action', 'like', 'admin.impersonation_review.%')->count());
        $this->assertDatabaseHas('admin_impersonation_reviews', ['id' => $id, 'state' => 'pending', 'reviewer_id' => null]);
        $this->postJson($url.'/'.$id.'/decision', ['decision' => 'deny'])->assertOk()->assertJsonPath('state', 'denied');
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
