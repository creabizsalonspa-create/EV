<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrivacyErasurePreparationTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_revision_prevents_repeated_status_aba_and_preserves_legacy_first_occurrence(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $case = $this->actingAs($owner)->postJson('/api/account/privacy-requests', [
            'kind' => 'erasure', 'details' => 'Review my retained personal records.',
        ])->assertCreated()->json('id');
        $url = '/api/admin/privacy-requests/'.$case.'/review';
        $this->actingAs($admin);
        $note = ['review_note' => 'Independent review lifecycle evidence.'];
        $r1 = $this->patchJson($url, $note + ['expected_status' => 'pending', 'expected_revision' => '0', 'status' => 'reviewing'])->assertOk()->json('review_revision');
        $r2 = $this->patchJson($url, $note + ['expected_status' => 'reviewing', 'status' => 'blocked_external'])->assertOk()->json('review_revision');
        $r3 = $this->patchJson($url, $note + ['expected_status' => 'blocked_external', 'expected_revision' => $r2, 'status' => 'reviewing'])->assertOk()->json('review_revision');
        $this->assertNotSame($r1, $r3);
        $this->getJson('/api/admin/privacy-requests?status=reviewing')->assertOk()
            ->assertJsonPath('data.0.id', $case)->assertJsonPath('data.0.review_revision', $r3);
        $stale = $note + ['expected_status' => 'reviewing', 'status' => 'closed_review'];
        $this->patchJson($url, $stale)->assertConflict();
        $this->patchJson($url, $stale + ['expected_revision' => $r1])->assertConflict();
        $this->assertDatabaseCount('account_privacy_request_reviews', 3);
        $this->patchJson($url, $stale + ['expected_revision' => $r3])->assertOk()->assertJsonPath('status', 'closed_review');
        $this->assertDatabaseCount('account_privacy_request_reviews', 4);
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'account_status' => 'active']);
    }

    public function test_private_review_history_is_case_bound_and_rejects_empty_out_of_range_pages_before_audit(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $case = $this->actingAs($owner)->postJson('/api/account/privacy-requests', [
            'kind' => 'erasure', 'details' => 'Review my retained personal records.',
        ])->assertCreated()->json('id');
        $url = '/api/admin/privacy-requests/'.$case;
        $this->getJson($url.'/reviews')->assertForbidden();
        $this->actingAs($admin)->patchJson($url.'/review', [
            'expected_status' => 'pending', 'status' => 'reviewing', 'review_note' => 'Private initial review evidence.',
        ])->assertOk();
        $this->getJson($url.'/reviews?page=2')->assertUnprocessable();
        $this->getJson($url.'/reviews?page=100001')->assertUnprocessable();
        $this->assertSame(0, DB::table('audit_events')->where('action', 'admin.private_history.privacy_viewed')->count());
        $this->getJson($url.'/reviews')->assertOk()
            ->assertJsonPath('request_id', $case)->assertJsonPath('current_page', 1)
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.reviewer_id', $admin->id)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(1, DB::table('audit_events')->where('action', 'admin.private_history.privacy_viewed')->count());
    }

    public function test_two_independent_current_reviewers_prepare_only_and_preserve_existing_records(): void
    {
        $owner = User::factory()->create();
        $first = User::factory()->create(['role' => 'admin']);
        $second = User::factory()->create(['role' => 'admin']);
        $case = $this->actingAs($owner)->postJson('/api/account/privacy-requests', [
            'kind' => 'erasure', 'details' => 'Review my personal data retention requirements.',
        ])->assertCreated()->json('id');
        $base = '/api/admin/privacy-requests/'.$case;
        $url = $base.'/erasure-preparation';
        $this->getJson($url)->assertForbidden();
        $this->actingAs($first)->getJson($url)->assertStatus(409);
        $this->patchJson($base.'/review', [
            'expected_status' => 'pending', 'status' => 'reviewing', 'review_note' => 'Start independent review of retained data.',
        ])->assertOk();
        $initial = $this->getJson($url)->assertOk()->assertJsonPath('stage', 'not_prepared')->json();
        $revision = $initial['review_revision'];
        $scope = $initial['review_scope'];
        $proposal = ['action' => 'propose', 'review_revision' => $revision, 'review_scope' => $scope, 'password' => 'password',
            'reason' => 'PRIVATE proposed assisted review note'];
        $this->postJson($url, array_replace($proposal, ['password' => 'invalid']))->assertUnprocessable();
        $plan = $this->postJson($url, $proposal)->assertOk()->assertJsonPath('stage', 'awaiting_independent_review')
            ->assertJsonPath('execution_authorized', false)->json('preparation_id');
        $this->postJson($url, $proposal)->assertOk();
        $this->postJson($url, array_replace($proposal, ['reason' => 'Different private review explanation']))->assertStatus(409);
        $confirmation = ['action' => 'confirm', 'review_revision' => $revision, 'review_scope' => $scope, 'preparation_id' => $plan,
            'password' => 'password', 'reason' => 'PRIVATE independent confirmation note'];
        $this->getJson($url.'/evidence')->assertForbidden();
        $this->postJson($url, $confirmation + ['evidence_receipt' => str_repeat('a', 64)])->assertForbidden();
        $this->actingAs($second)->postJson($url, $confirmation)->assertUnprocessable();
        $evidence = $this->getJson($url.'/evidence')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('request_id', $case)->assertJsonPath('preparation_id', $plan)
            ->assertJsonPath('proposed_by', $first->id)
            ->assertJsonPath('reason', 'PRIVATE proposed assisted review note')
            ->assertJsonPath('execution_authorized', false)->json('evidence_receipt');
        $this->postJson($url, $confirmation + ['evidence_receipt' => str_repeat('a', 64)])->assertConflict();
        $third = User::factory()->create(['role' => 'admin']);
        $this->actingAs($third)->postJson($url, $confirmation + ['evidence_receipt' => $evidence])->assertConflict();
        $this->assertDatabaseCount('privacy_erasure_preparation_approvals', 0);
        $confirmation['evidence_receipt'] = $evidence;
        $this->actingAs($second);
        $original = DB::table('privacy_erasure_preparations')->where('id', $plan)->value('reason_encrypted');
        DB::table('privacy_erasure_preparations')->where('id', $plan)->update([
            'reason_encrypted' => Crypt::encryptString('A different private proposal explanation'),
        ]);
        $this->postJson($url, $confirmation)->assertConflict();
        DB::table('privacy_erasure_preparations')->where('id', $plan)->update(['reason_encrypted' => $original]);
        DB::table('users')->where('id', $first->id)->update(['account_status' => 'suspended']);
        $this->getJson($url.'/evidence')->assertConflict();
        $this->postJson($url, $confirmation)->assertConflict();
        $this->assertDatabaseCount('privacy_erasure_preparation_approvals', 0);
        DB::table('users')->where('id', $first->id)->update(['account_status' => 'active']);
        $response = $this->postJson($url, $confirmation)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('stage', 'assisted_review_prepared')
            ->assertJsonPath('execution_authorized', false)->assertJsonPath('legal_retention_verified', false)
            ->assertJsonPath('automated_erasure_performed', false);
        $this->assertStringNotContainsString('PRIVATE', $response->getContent());
        $this->postJson($url, $confirmation)->assertOk();
        $this->assertDatabaseCount('privacy_erasure_preparations', 1);
        $this->assertDatabaseCount('privacy_erasure_preparation_approvals', 1);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'privacy.erasure.preparation_confirmed')->count());
        $this->assertStringNotContainsString('PRIVATE', DB::table('privacy_erasure_preparations')->value('reason_encrypted'));
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'account_status' => 'active']);
        $this->assertDatabaseHas('account_privacy_requests', ['id' => $case, 'status' => 'reviewing']);
        DB::table('users')->where('id', $owner->id)->increment('auth_epoch');
        $this->getJson($url)->assertOk()->assertJsonPath('stage', 'not_prepared');
        $this->postJson($url, $confirmation)->assertStatus(409);
        $this->actingAs($first)->postJson($url, $proposal)->assertStatus(409);
        $this->assertDatabaseCount('privacy_erasure_preparations', 1);
        // A fresh model alone does not refresh the revoked browser session.
        $this->actingAs($owner->fresh(), 'web')->postJson('/api/account/privacy-requests/'.$case.'/withdraw')->assertUnauthorized();
        $this->actingAs($owner->fresh(), 'web')->withSession(['account_auth_epoch' => $owner->fresh()->auth_epoch])
            ->postJson('/api/account/privacy-requests/'.$case.'/withdraw')->assertOk();
        $this->actingAs($second)->getJson($url)->assertStatus(409);
        $this->assertDatabaseCount('privacy_erasure_preparation_approvals', 1);
    }
}
