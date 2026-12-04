<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminRegionalRolloutTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_admin_records_revision_bound_review_without_enabling_rollout(): void
    {
        $url = '/api/admin/regions/AE/rollout';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->getJson($url)->assertForbidden();
        $this->assertDatabaseMissing('audit_events', ['action' => 'region.rollout_review_summary_viewed']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->getJson($url)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('checks.0.decision', 'pending')->assertJsonCount(5, 'checks')
            ->assertJsonPath('external_evidence_verified', false)
            ->assertJsonPath('rollout_authorized', false);

        $values = [
            'domain' => 'legal',
            'decision' => 'reviewed',
            'evidence_reference' => 'LEGAL-AE-001',
            'configuration_revision' => 1,
            'expected_review_id' => null,
        ];
        $created = $this->postJson($url, $values)->assertCreated()
            ->assertJsonPath('checks.0.evidence_reference', 'LEGAL-AE-001')
            ->assertJsonPath('checks.0.decision', 'reviewed');
        $reviewId = $created->json('checks.0.review_id');
        $this->postJson($url, $values)->assertOk()->assertJsonPath('checks.0.review_id', $reviewId);
        $blocked = array_replace($values, ['decision' => 'blocked', 'evidence_reference' => 'LEGAL-AE-002']);
        $this->postJson($url, $blocked)->assertConflict();
        $this->postJson($url, array_replace($blocked, ['expected_review_id' => $reviewId]))->assertCreated()
            ->assertJsonPath('checks.0.decision', 'blocked');
        $this->assertDatabaseCount('regional_rollout_reviews', 2);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'region.rollout_review_recorded')->count());

        DB::table('regions')->where('country', 'AE')->update(['configuration_revision' => 2]);
        $this->postJson($url, $values)->assertConflict();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('configuration_revision', 2)->assertJsonPath('checks.0.decision', 'pending');
        $this->assertSame(['AE:1', 'AE:2'], DB::table('audit_events')
            ->where('actor_id', $admin->id)
            ->where('action', 'region.rollout_review_summary_viewed')
            ->orderBy('id')->pluck('subject')->all());
        $this->assertDatabaseHas('regions', ['country' => 'AE', 'commerce_enabled' => false]);
        $this->assertDatabaseCount('regional_rollout_reviews', 2);

        DB::table('users')->where('id', $admin->id)->increment('auth_epoch');
        $this->getJson($url)->assertConflict();
        $this->assertSame(2, DB::table('audit_events')->where('action', 'region.rollout_review_summary_viewed')->count());
    }

    public function test_identical_review_from_another_admin_requires_current_revision_and_own_audit(): void
    {
        $first = User::factory()->create(['role' => 'admin']);
        $second = User::factory()->create(['role' => 'admin']);
        $url = '/api/admin/regions/AE/rollout';
        $values = [
            'domain' => 'legal', 'decision' => 'reviewed', 'evidence_reference' => 'LEGAL-AE-001',
            'configuration_revision' => 1, 'expected_review_id' => null,
        ];
        $id = $this->actingAs($first)->postJson($url, $values)->assertCreated()->json('checks.0.review_id');
        $this->actingAs($second)->postJson($url, $values)->assertConflict();
        $this->assertDatabaseCount('regional_rollout_reviews', 1);
        $values['expected_review_id'] = $id;
        $secondId = $this->postJson($url, $values)->assertCreated()->json('checks.0.review_id');
        $this->assertNotSame($id, $secondId);
        $this->postJson($url, $values)->assertOk()->assertJsonPath('checks.0.review_id', $secondId);
        $this->assertDatabaseHas('regional_rollout_reviews', ['id' => $secondId, 'reviewer_id' => $second->id]);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $second->id, 'action' => 'region.rollout_review_recorded', 'subject' => 'AE:'.$secondId,
        ]);
        $this->assertDatabaseCount('regional_rollout_reviews', 2);
        $this->assertDatabaseHas('regions', ['country' => 'AE', 'commerce_enabled' => false]);
    }

    public function test_review_does_not_accept_arbitrary_domains_or_external_links(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/admin/regions/ZZ/rollout')->assertNotFound();
        $this->postJson('/api/admin/regions/AE/rollout', [
            'domain' => 'other',
            'decision' => 'authorized',
            'evidence_reference' => 'https://example.test/private',
            'configuration_revision' => 1,
            'expected_review_id' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors(['domain', 'decision', 'evidence_reference']);
        $this->assertDatabaseCount('regional_rollout_reviews', 0);
    }

    public function test_corrupt_imported_review_cannot_be_disclosed_or_used_as_decision_base(): void
    {
        $this->freezeTime();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $url = '/api/admin/regions/AE/rollout';
        $payload = [
            'domain' => 'legal', 'decision' => 'reviewed', 'evidence_reference' => 'LEGAL-AE-001',
            'configuration_revision' => 1, 'expected_review_id' => null,
        ];
        $id = $this->postJson($url, $payload)->assertCreated()->json('checks.0.review_id');
        $history = $url.'/history?configuration_revision=1&domain=legal';
        $baseline = DB::table('audit_events')->count();
        foreach ([
            ['evidence_reference' => 'https://example.test/PRIVATE-REFERENCE'],
            ['recorded_at' => now()->addMinute()],
            ['decision' => 'authorized'],
        ] as $invalid) {
            DB::table('regional_rollout_reviews')->where('id', $id)->update($invalid);
            foreach ([$url, $history] as $path) {
                $response = $this->getJson($path)->assertConflict();
                $this->assertStringNotContainsString('PRIVATE-REFERENCE', $response->getContent());
            }
            $this->postJson($url, array_replace($payload, ['expected_review_id' => $id,
                'decision' => 'blocked', 'evidence_reference' => 'LEGAL-AE-002']))->assertConflict();
            $this->assertSame($baseline, DB::table('audit_events')->count());
            $this->assertDatabaseCount('regional_rollout_reviews', 1);
            DB::table('regional_rollout_reviews')->where('id', $id)->update([
                'evidence_reference' => 'LEGAL-AE-001', 'decision' => 'reviewed', 'recorded_at' => now(),
            ]);
        }
        $this->getJson($url)->assertOk()->assertJsonPath('checks.0.decision', 'reviewed');
        $this->getJson($history)->assertOk()->assertJsonCount(1, 'entries');
        $this->assertDatabaseHas('regions', ['country' => 'AE', 'commerce_enabled' => false]);
    }

    public function test_private_history_is_bounded_and_keeps_previous_configuration_evidence(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $url = '/api/admin/regions/AE/rollout/history?configuration_revision=1&domain=legal';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->getJson($url)->assertForbidden();

        $ids = [];
        foreach (range(1, 27) as $number) {
            $ids[] = DB::table('regional_rollout_reviews')->insertGetId([
                'country' => 'AE', 'configuration_revision' => 1, 'domain' => 'legal',
                'decision' => 'reviewed', 'evidence_reference' => 'LEGAL-'.$number,
                'reviewer_id' => $admin->id, 'recorded_at' => now(),
            ]);
        }
        $foreign = DB::table('regional_rollout_reviews')->insertGetId([
            'country' => 'AE', 'configuration_revision' => 1, 'domain' => 'payments',
            'decision' => 'blocked', 'evidence_reference' => 'PRIVATE-PAYMENT-REF',
            'reviewer_id' => $admin->id, 'recorded_at' => now(),
        ]);
        DB::table('regions')->where('country', 'AE')->update(['configuration_revision' => 2]);

        $response = $this->actingAs($admin)->getJson($url)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('configuration_revision', 1)
            ->assertJsonPath('current_configuration_revision', 2)
            ->assertJsonPath('entries.0.review_id', $ids[26])
            ->assertJsonPath('next_before_id', $ids[2])
            ->assertJsonCount(25, 'entries')
            ->assertJsonPath('rollout_authorized', false);
        $this->assertStringNotContainsString('PRIVATE-PAYMENT-REF', $response->getContent());
        $this->getJson($url.'&before_id='.$ids[2])->assertOk()
            ->assertJsonCount(2, 'entries')->assertJsonPath('entries.0.review_id', $ids[1])
            ->assertJsonPath('next_before_id', null);
        $this->getJson($url.'&before_id='.$foreign)->assertConflict();
        $this->getJson($url.'&before_id=0')->assertUnprocessable();
        $this->getJson('/api/admin/regions/AE/rollout/history?configuration_revision=3&domain=legal')->assertConflict();
        $this->assertSame(2, DB::table('audit_events')->where('action', 'region.rollout_review_history_viewed')->count());
        $this->assertDatabaseCount('regional_rollout_reviews', 28);
        $this->assertDatabaseHas('regions', ['country' => 'AE', 'commerce_enabled' => false]);
    }
}
