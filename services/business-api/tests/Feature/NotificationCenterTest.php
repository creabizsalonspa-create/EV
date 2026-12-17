<?php

namespace Tests\Feature;

use App\Models\InboxNotification;
use App\Models\Station;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorSite;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    private function makeNotification(User $user, string $kind = 'support.reply'): InboxNotification
    {
        $ticket = SupportTicket::create([
            'user_id' => $user->id,
            'subject' => 'Synthetic notification test',
        ]);

        return InboxNotification::create([
            'user_id' => $user->id,
            'kind' => $kind,
            'support_ticket_id' => $ticket->id,
        ]);
    }

    public function test_private_inbox_reads_materialize_inside_current_actor_transaction(): void
    {
        $owner = User::factory()->create();
        $note = $this->makeNotification($owner);
        $this->actingAs($owner);
        $baseline = DB::transactionLevel();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'inbox_notifications') || str_contains($query->sql, 'notification_preferences')) {
                $queries[] = DB::transactionLevel();
            }
        });
        foreach (['/api/notifications', '/api/notifications/summary', '/api/notifications/preferences',
            '/api/v1/notifications', '/api/v1/notifications/summary', '/api/v1/notifications/preferences'] as $url) {
            $queries = [];
            $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            $this->assertNotEmpty($queries, $url);
            foreach ($queries as $level) {
                $this->assertGreaterThan($baseline, $level, $url);
            }
        }
        $this->getJson('/api/notifications?category=support&unread_only=1&page=1')
            ->assertOk()->assertJsonPath('data.0.id', $note->id);
        $this->assertNull($note->fresh()->read_at);
        $this->assertDatabaseCount('notification_preferences', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_notification_defaults_are_private_and_external_delivery_is_not_claimed(): void
    {
        $user = User::factory()->create();
        $this->getJson('/api/notifications/preferences')->assertUnauthorized();
        $this->actingAs($user);
        foreach (['/api/notifications/preferences', '/api/v1/notifications/preferences'] as $url) {
            $this->getJson($url)->assertOk()
                ->assertJsonPath('default_category', 'all')
                ->assertJsonPath('default_unread_only', false)
                ->assertJsonPath('remind_unresolved_simulator_faults', true)
                ->assertJsonPath('fault_reminder_delay_minutes', 15)
                ->assertJsonPath('in_app_only', true)
                ->assertJsonPath('external_delivery_available', false)
                ->assertJsonPath('critical_events_always_visible', true)
                ->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->assertDatabaseCount('notification_preferences', 0);
    }

    public function test_preferences_are_isolated_validated_and_idempotent_across_api_versions(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $original = $this->makeNotification($first, 'charging.fault.simulated');
        $input = [
            'default_category' => 'charging',
            'default_unread_only' => true,
            'remind_unresolved_simulator_faults' => false,
        ];
        $this->actingAs($first);
        $this->putJson('/api/notifications/preferences', $input)->assertOk()
            ->assertJsonPath('default_category', 'charging')
            ->assertJsonPath('default_unread_only', true)
            ->assertJsonPath('remind_unresolved_simulator_faults', false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->putJson('/api/v1/notifications/preferences', $input)->assertOk();
        $this->assertDatabaseCount('notification_preferences', 1);
        $this->assertSame(1, DB::table('audit_events')
            ->where('actor_id', $first->id)
            ->where('action', 'notifications.preferences_changed')->count());

        // Preferences change only the initial UI choice. Recorded critical
        // events remain present, unread and accessible through either API.
        $this->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 1);
        $this->assertNull($original->fresh()->read_at);
        $this->getJson('/api/notifications/summary')
            ->assertOk()->assertJsonPath('unread_by_category.charging', 1);

        $this->actingAs($second)->getJson('/api/notifications/preferences')
            ->assertOk()->assertJsonPath('default_category', 'all');
        $this->putJson('/api/v1/notifications/preferences', [
            'default_category' => 'fleet',
            'default_unread_only' => false,
            'remind_unresolved_simulator_faults' => true,
        ])->assertOk();
        $this->actingAs($first)->getJson('/api/notifications/preferences')
            ->assertOk()->assertJsonPath('default_category', 'charging');
        $this->assertDatabaseCount('notification_preferences', 2);
    }

    public function test_reminder_delay_is_per_account_and_legacy_put_preserves_choice(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $payload = [
            'default_category' => 'charging',
            'default_unread_only' => false,
            'remind_unresolved_simulator_faults' => true,
            'fault_reminder_delay_minutes' => 60,
        ];
        $this->actingAs($a)->putJson('/api/notifications/preferences', $payload)
            ->assertOk()->assertJsonPath('fault_reminder_delay_minutes', 60);
        $this->putJson('/api/v1/notifications/preferences', $payload)
            ->assertOk()->assertJsonPath('fault_reminder_delay_minutes', 60);
        // An older deployed client knows only the original three fields.
        $this->putJson('/api/notifications/preferences', array_diff_key(
            $payload, ['fault_reminder_delay_minutes' => true]
        ))->assertOk()->assertJsonPath('fault_reminder_delay_minutes', 60);
        $this->getJson('/api/v1/notifications/preferences')
            ->assertOk()->assertJsonPath('fault_reminder_delay_minutes', 60);
        $this->assertSame(1, DB::table('audit_events')
            ->where('actor_id', $a->id)->where('action', 'notifications.preferences_changed')->count());
        foreach ([0, 5, 16, 45, 1440, 'not-a-number', null] as $bad) {
            $this->putJson('/api/notifications/preferences', array_replace(
                $payload, ['fault_reminder_delay_minutes' => $bad]
            ))->assertUnprocessable();
        }
        $this->getJson('/api/notifications/preferences')
            ->assertOk()->assertJsonPath('fault_reminder_delay_minutes', 60);
        $this->actingAs($b)->getJson('/api/notifications/preferences')
            ->assertOk()->assertJsonPath('fault_reminder_delay_minutes', 15);
        $this->assertDatabaseCount('notification_preferences', 1);
    }

    public function test_other_category_default_persists_without_hiding_critical_notices(): void
    {
        $owner = User::factory()->create();
        $otherActor = User::factory()->create();
        $unknown = $this->makeNotification($owner, 'platform.security.notice');
        $critical = $this->makeNotification($owner, 'charging.fault.simulated');
        $this->makeNotification($otherActor, 'platform.security.notice');

        $desired = [
            'default_category' => 'other',
            'default_unread_only' => true,
            'remind_unresolved_simulator_faults' => true,
        ];

        $this->actingAs($owner);
        foreach (['/api/notifications/preferences', '/api/v1/notifications/preferences'] as $url) {
            $this->putJson($url, $desired)->assertOk()
                ->assertJsonPath('default_category', 'other')
                ->assertJsonPath('default_unread_only', true)
                ->assertJsonPath('critical_events_always_visible', true)
                ->assertJsonPath('external_delivery_available', false)
                ->assertHeader('Cache-Control', 'no-store, private');
        }

        $this->getJson('/api/v1/notifications/preferences')->assertOk()
            ->assertJsonPath('default_category', 'other');
        $this->getJson('/api/notifications?category=other')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $unknown->id);
        // A saved UI default does not remove high-priority source notices.
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/notifications/summary')->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonPath('unread_by_category.other', 1)
            ->assertJsonPath('unread_by_category.charging', 1);
        $this->assertDatabaseCount('notification_preferences', 1);
        $this->assertSame(1, DB::table('audit_events')
            ->where('actor_id', $owner->id)
            ->where('action', 'notifications.preferences_changed')->count());

        $this->actingAs($otherActor)->getJson('/api/notifications/preferences')
            ->assertOk()->assertJsonPath('default_category', 'all');
        $this->actingAs($otherActor)->getJson('/api/notifications?category=other')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_preference_validation_never_alters_saved_choices(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $valid = [
            'default_category' => 'fleet',
            'default_unread_only' => false,
            'remind_unresolved_simulator_faults' => true,
        ];
        $this->putJson('/api/notifications/preferences', $valid)->assertOk();
        foreach ([
            ['default_category' => 'billing'],
            ['default_unread_only' => 'sometimes'],
            ['remind_unresolved_simulator_faults' => null],
        ] as $override) {
            $this->putJson('/api/notifications/preferences', array_replace($valid, $override))
                ->assertUnprocessable();
        }
        $this->putJson('/api/notifications/preferences', [
            'default_category' => 'charging',
        ])->assertUnprocessable();
        $this->getJson('/api/notifications/preferences')
            ->assertOk()->assertJsonPath('default_category', 'fleet');
    }

    public function test_heavy_inbox_read_traffic_cannot_exhaust_support_rate_limit(): void
    {
        $this->actingAs(User::factory()->create());
        // More than the 30/min support-action budget but under the dedicated
        // notification-read budget; no entries or mutations are required.
        for ($i = 0; $i < 35; $i++) {
            $this->getJson('/api/notifications/summary')->assertOk();
            $this->getJson('/api/notifications')->assertOk();
        }
        $this->getJson('/api/support')->assertOk();
        $this->postJson('/api/support', [
            'subject' => 'Can still contact support',
            'body' => 'Inbox views must not consume my support rate limit.',
        ])->assertCreated();
    }

    public function test_native_inbox_reads_do_not_consume_general_platform_budget(): void
    {
        $this->actingAs(User::factory()->create());
        // Notification reads use 120/min, while ordinary platform actions
        // retain their independent 60/min budget.
        for ($i = 0; $i < 65; $i++) {
            $this->getJson('/api/v1/notifications/summary')->assertOk();
        }
        $this->getJson('/api/v1/me')->assertOk();
    }

    public function test_notification_writes_have_independent_bounded_rate_limit(): void
    {
        $this->actingAs(User::factory()->create());
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/notifications/read-through', [
                'through_id' => 1,
            ])->assertOk()->assertJsonPath('marked_read', 0);
        }
        $this->postJson('/api/notifications/read-through', [
            'through_id' => 1,
        ])->assertStatus(429);
        $this->getJson('/api/notifications/summary')->assertOk();
        $this->getJson('/api/support')->assertOk();
    }

    public function test_private_notification_routes_disable_browser_and_proxy_caching(): void
    {
        $user = User::factory()->create();
        $note = $this->makeNotification($user);
        $this->actingAs($user);

        foreach ([
            '/api/notifications',
            '/api/v1/notifications',
            '/api/notifications/summary',
            '/api/v1/notifications/summary',
        ] as $url) {
            $this->getJson($url)->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->postJson('/api/notifications/'.$note->id.'/read')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/v1/notifications/'.$note->id.'/unread')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/notifications/read-through', [
            'through_id' => $note->id,
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_bulk_cutoff_rejects_unrepresentable_large_database_ids(): void
    {
        $this->actingAs(User::factory()->create());
        $this->postJson('/api/notifications/read-through', [
            'through_id' => '9223372036854775808',
        ])->assertUnprocessable();
    }

    public function test_anonymous_access_and_invalid_cutoff_are_rejected(): void
    {
        $this->getJson('/api/v1/notifications/summary')->assertUnauthorized();
        $this->postJson('/api/v1/notifications/read-through', ['through_id' => 1])->assertUnauthorized();

        $this->actingAs(User::factory()->create());
        $this->postJson('/api/v1/notifications/read-through', [])->assertUnprocessable();
        $this->postJson('/api/v1/notifications/read-through', ['through_id' => 0])->assertUnprocessable();
        $this->postJson('/api/v1/notifications/read-through', ['through_id' => -1])->assertUnprocessable();
        $this->postJson('/api/v1/notifications/read-through', ['through_id' => 'not-an-id'])->assertUnprocessable();
    }

    public function test_summary_is_scoped_to_current_account_and_empty_state_is_safe(): void
    {
        $owner = User::factory()->create();
        $foreign = User::factory()->create(['role' => 'admin']);
        $this->actingAs($owner)->getJson('/api/v1/notifications/summary')
            ->assertOk()->assertExactJson([
                'unread_count' => 0,
                'latest_id' => 0,
                'unread_by_category' => ['support' => 0, 'vehicle' => 0, 'charging' => 0, 'fleet' => 0, 'other' => 0],
                'in_app_only' => true,
            ]);

        $one = $this->makeNotification($owner);
        $two = $this->makeNotification($owner);
        $this->makeNotification($foreign);

        $this->getJson('/api/v1/notifications/summary')->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonPath('latest_id', $two->id);
        $this->postJson('/api/v1/notifications/read-through', ['through_id' => $one->id])
            ->assertOk()->assertJsonPath('marked_read', 1)
            ->assertJsonPath('remaining_unread', 1)
            ->assertJsonPath('through_id', $one->id);
        $this->assertNotNull($one->fresh()->read_at);
        $this->assertNull($two->fresh()->read_at);

        $this->actingAs($foreign)->getJson('/api/v1/notifications/summary')
            ->assertOk()->assertJsonPath('unread_count', 1);
    }

    public function test_category_unread_summary_has_consistent_totals_and_excludes_other_accounts(): void
    {
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        $this->makeNotification($owner, 'support.reply');
        $this->makeNotification($owner, 'vehicle.battery.simulated');
        $this->makeNotification($owner, 'charging.fault.simulated');
        $this->makeNotification($owner, 'fleet.invitation');
        $unknown = $this->makeNotification($owner, 'platform.security.notice');
        $this->makeNotification($foreign, 'fleet.invitation');
        $unknown->update(['read_at' => now()]);
        $this->actingAs($owner)->getJson('/api/v1/notifications/summary')
            ->assertOk()
            ->assertJsonPath('unread_count', 4)
            ->assertJsonPath('unread_by_category.support', 1)
            ->assertJsonPath('unread_by_category.vehicle', 1)
            ->assertJsonPath('unread_by_category.charging', 1)
            ->assertJsonPath('unread_by_category.fleet', 1)
            ->assertJsonPath('unread_by_category.other', 0);
        $this->actingAs($foreign)->getJson('/api/notifications/summary')
            ->assertOk()->assertJsonPath('unread_count', 1)
            ->assertJsonPath('unread_by_category.fleet', 1)
            ->assertJsonPath('unread_by_category.charging', 0);
        $unknown->update(['read_at' => null]);
        $this->actingAs($owner)->getJson('/api/notifications/summary')
            ->assertOk()->assertJsonPath('unread_count', 5)
            ->assertJsonPath('unread_by_category.other', 1);
    }

    public function test_category_prefixes_have_identical_literal_classification_on_both_api_versions(): void
    {
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        $expected = [];
        foreach (['support', 'vehicle', 'charging', 'fleet'] as $category) {
            $expected[$category] = [$this->makeNotification($owner, $category.'.synthetic')->id];
            $expected['other'][] = $this->makeNotification($owner, ucfirst($category).'.synthetic')->id;
            $expected['other'][] = $this->makeNotification($owner, $category.'_synthetic')->id;
            $this->makeNotification($foreign, $category.'.synthetic');
        }
        $read = $this->makeNotification($owner, 'SUPPORT.synthetic');
        $read->update(['read_at' => now()]);
        $this->actingAs($owner);
        foreach (['/api/notifications', '/api/v1/notifications'] as $url) {
            $summary = $this->getJson($url.'/summary')->assertOk()->assertJsonPath('unread_count', 12);
            foreach ($expected as $category => $ids) {
                $summary->assertJsonPath('unread_by_category.'.$category, count($ids));
                $data = $this->getJson($url.'?category='.$category.'&unread_only=1')
                    ->assertOk()->assertJsonPath('total', count($ids))->json('data');
                rsort($ids);
                $this->assertSame($ids, array_column($data, 'id'));
            }
        }
        $this->assertDatabaseCount('notification_preferences', 0);
        $this->assertDatabaseCount('audit_events', 0);
        $this->assertSame(12, DB::table('inbox_notifications')->where('user_id', $owner->id)->whereNull('read_at')->count());
    }

    public function test_summary_high_water_does_not_reset_after_read_and_is_single_account_scoped(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $first = $this->makeNotification($owner);
        $last = $this->makeNotification($owner);
        $this->makeNotification($other);
        $this->actingAs($owner)->postJson('/api/notifications/read-through', [
            'through_id' => $last->id,
        ])->assertOk()->assertJsonPath('remaining_unread', 0);

        $this->getJson('/api/notifications/summary')->assertOk()->assertExactJson([
            'unread_count' => 0,
            'latest_id' => $last->id,
            'unread_by_category' => ['support' => 0, 'vehicle' => 0, 'charging' => 0, 'fleet' => 0, 'other' => 0],
            'in_app_only' => true,
        ]);
        $newer = $this->makeNotification($owner);
        $this->getJson('/api/v1/notifications/summary')->assertOk()->assertExactJson([
            'unread_count' => 1,
            'latest_id' => $newer->id,
            'unread_by_category' => ['support' => 1, 'vehicle' => 0, 'charging' => 0, 'fleet' => 0, 'other' => 0],
            'in_app_only' => true,
        ]);
        $this->assertNotNull($first->fresh()->read_at);
        $this->assertNull($newer->fresh()->read_at);
    }

    public function test_bulk_read_is_idempotent_and_never_consumes_newer_messages(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $n1 = $this->makeNotification($owner);
        $n2 = $this->makeNotification($owner);
        $foreign = $this->makeNotification($other);

        $this->actingAs($owner);
        $first = $this->postJson('/api/v1/notifications/read-through', ['through_id' => $n2->id])
            ->assertOk()->assertJsonPath('marked_read', 2)
            ->assertJsonPath('remaining_unread', 0);
        $this->assertSame(0, $this->postJson('/api/v1/notifications/read-through', [
            'through_id' => $n2->id,
        ])->assertOk()->json('marked_read'));

        $later = $this->makeNotification($owner);
        $this->postJson('/api/v1/notifications/read-through', ['through_id' => $n2->id])
            ->assertOk()->assertJsonPath('remaining_unread', 1);
        $this->assertNull($later->fresh()->read_at);
        $this->assertNull($foreign->fresh()->read_at);
        $this->assertSame(1, DB::table('audit_events')
            ->where('actor_id', $owner->id)->where('action', 'notifications.read_through')->count());

        // A very high cutoff can never cross account scope.
        $this->postJson('/api/v1/notifications/read-through', [
            'through_id' => $foreign->id + 1000,
        ])->assertOk()->assertJsonPath('marked_read', 1);
        $this->assertNull($foreign->fresh()->read_at);
    }

    public function test_unread_only_filter_is_identical_for_both_apis_and_cannot_leak_foreign_messages(): void
    {
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        $read = $this->makeNotification($owner);
        $unread = $this->makeNotification($owner);
        $this->makeNotification($foreign);
        $read->update(['read_at' => now()]);

        $this->actingAs($owner)->getJson('/api/notifications?unread_only=1')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $unread->id);
        $this->getJson('/api/v1/notifications?unread_only=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $unread->id);
        $this->getJson('/api/v1/notifications?unread_only=0')->assertOk()
            ->assertJsonCount(2, 'data');
        $this->getJson('/api/notifications?unread_only=invalid')->assertUnprocessable();
        $this->postJson('/api/v1/notifications/'.$read->id.'/read')->assertOk();
        $this->actingAs($foreign)->getJson('/api/notifications?unread_only=1')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_notification_categories_are_fixed_validated_scoped_and_paginated(): void
    {
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $support = $this->makeNotification($owner, 'support.reply');
        $vehicle = $this->makeNotification($owner, 'vehicle.battery.simulated');
        $fault = $this->makeNotification($owner, 'charging.fault.simulated');
        $this->makeNotification($outsider, 'charging.fault.simulated');

        $this->actingAs($owner)
            ->getJson('/api/v1/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $fault->id);
        $this->getJson('/api/notifications?category=vehicle')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $vehicle->id);
        $this->getJson('/api/notifications?category=support')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $support->id);

        $this->postJson('/api/notifications/read-through', ['through_id' => $support->id])
            ->assertOk()->assertJsonPath('remaining_unread', 2);
        $this->getJson('/api/v1/notifications?category=support&unread_only=1')
            ->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/notifications?category=fleet')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/notifications?category=charger')
            ->assertUnprocessable();
        $this->getJson('/api/notifications?category=charging%25')
            ->assertUnprocessable();

        $this->actingAs($outsider)->getJson('/api/v1/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 1);
    }

    public function test_notification_pagination_rejects_unbounded_or_non_numeric_pages(): void
    {
        $owner = User::factory()->create();
        $this->makeNotification($owner);
        $this->actingAs($owner);
        foreach (['/api/notifications', '/api/v1/notifications'] as $base) {
            foreach (['0', '-4', 'nope', '999999999', '1.5'] as $page) {
                $this->getJson($base.'?page='.$page)->assertUnprocessable();
            }
            $this->getJson($base.'?page=1')->assertOk()->assertJsonPath('total', 1);
        }
    }

    public function test_other_category_exposes_only_unclassified_notifications_and_can_be_saved(): void
    {
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $system = $this->makeNotification($owner, 'platform.security.notice');
        $unknown = $this->makeNotification($owner, 'operations.dispatch.review');
        $this->makeNotification($owner, 'support.reply');
        $this->makeNotification($owner, 'charging.fault.simulated');
        $this->makeNotification($outsider, 'platform.security.notice');

        $this->actingAs($owner);
        foreach (['/api/notifications', '/api/v1/notifications'] as $base) {
            $this->getJson($base.'?category=other')->assertOk()
                ->assertJsonPath('total', 2)
                ->assertJsonPath('data.0.id', $unknown->id)
                ->assertJsonPath('data.1.id', $system->id);
        }
        $this->getJson('/api/notifications/summary')->assertOk()
            ->assertJsonPath('unread_by_category.other', 2);
        // Both API versions now permit a saved "other" default. Persist it
        // without dropping critical notices from the unfiltered inbox; the
        // server still returns explicit category-scoped results when asked.
        $this->putJson('/api/notifications/preferences', [
            'default_category' => 'other',
            'default_unread_only' => true,
            'remind_unresolved_simulator_faults' => true,
        ])->assertOk()->assertJsonPath('default_category', 'other')
            ->assertJsonPath('default_unread_only', true)
            ->assertJsonPath('critical_events_always_visible', true);
        $system->update(['read_at' => now()]);
        $this->getJson('/api/v1/notifications?category=other&unread_only=1')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $unknown->id);
        $this->getJson('/api/v1/notifications/preferences')->assertOk()
            ->assertJsonPath('default_category', 'other')
            ->assertJsonPath('default_unread_only', true);
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('total', 4);
        $this->actingAs($outsider)->getJson('/api/notifications?category=other')
            ->assertOk()->assertJsonPath('total', 1);
    }

    public function test_inbox_pages_are_bounded_sorted_and_never_expose_another_account(): void
    {
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        for ($i = 0; $i < 27; $i++) {
            $this->makeNotification($owner, 'support.reply');
        }
        $this->makeNotification($foreign, 'support.reply');

        $this->actingAs($owner)->getJson('/api/v1/notifications?category=support&page=1')
            ->assertOk()->assertJsonPath('total', 27)
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 2)->assertJsonCount(25, 'data');
        $page = $this->getJson('/api/v1/notifications?category=support&page=2')
            ->assertOk()->assertJsonPath('total', 27)
            ->assertJsonPath('current_page', 2)
            ->assertJsonCount(2, 'data');
        $this->assertTrue($page->json('data.0.id') > $page->json('data.1.id'));
        $this->actingAs($foreign)->getJson('/api/notifications?page=2')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonCount(0, 'data');
    }

    public function test_unread_reversal_is_account_scoped_idempotent_and_does_not_duplicate_events(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $note = $this->makeNotification($owner);
        $foreign = $this->makeNotification($other);

        $this->actingAs($owner)->postJson('/api/notifications/'.$note->id.'/read')
            ->assertOk()->assertJsonPath('id', $note->id);
        $this->postJson('/api/v1/notifications/'.$note->id.'/unread')
            ->assertOk()->assertJsonPath('id', $note->id)->assertJsonPath('read_at', null);
        $this->postJson('/api/notifications/'.$note->id.'/unread')
            ->assertOk()->assertJsonPath('read_at', null);
        $this->assertDatabaseCount('inbox_notifications', 2);
        $this->getJson('/api/notifications/summary')->assertOk()->assertJsonPath('unread_count', 1);
        $this->postJson('/api/notifications/'.$foreign->id.'/unread')->assertNotFound();
        $this->assertNull($foreign->fresh()->read_at);
        $this->assertSame(1, DB::table('audit_events')->where('actor_id', $owner->id)
            ->where('action', 'notifications.unread_one')
            ->where('subject', (string) $note->id)->count());
    }

    public function test_single_read_acknowledgement_is_audited_once_and_owner_scoped(): void
    {
        $owner = User::factory()->create();
        $foreign = User::factory()->create();
        $note = $this->makeNotification($owner);
        $outsiderNote = $this->makeNotification($foreign);

        $this->actingAs($owner)->postJson('/api/v1/notifications/'.$note->id.'/read')
            ->assertOk()->assertJsonPath('id', $note->id);
        $this->postJson('/api/notifications/'.$note->id.'/read')
            ->assertOk()->assertJsonPath('id', $note->id);

        $this->postJson('/api/v1/notifications/'.$outsiderNote->id.'/read')->assertNotFound();
        $this->assertNull($outsiderNote->fresh()->read_at);
        $this->assertSame(1, DB::table('audit_events')
            ->where('actor_id', $owner->id)
            ->where('action', 'notifications.read_one')
            ->where('subject', (string) $note->id)
            ->count());
    }

    public function test_simulator_operational_inbox_rejects_stale_assets_and_unlinked_case_references(): void
    {
        $owner = User::factory()->create(['role' => 'vendor']);
        $next = User::factory()->create(['role' => 'vendor']);
        $station = Station::create([
            'vendor_id' => $owner->id, 'name' => 'Synthetic current-owner notification',
            'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai',
            'latitude' => 25, 'longitude' => 55, 'source' => 'simulator',
            'connector_type' => 'CCS2', 'power_kw' => 50,
        ]);
        $company = VendorCompany::create([
            'owner_id' => $owner->id, 'legal_name' => 'Private synthetic alert company',
            'country' => 'AE', 'trade_license_number' => 'ONLY-SYNTHETIC-ALERT',
            'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'approved',
        ]);
        $site = VendorSite::create([
            'company_id' => $company->id, 'station_id' => $station->id,
            'name' => 'Synthetic alert site', 'country' => 'AE',
            'timezone' => 'Asia/Dubai', 'address' => 'Synthetic',
            'latitude' => 25, 'longitude' => 55,
        ]);
        $charger = VendorCharger::create([
            'company_id' => $company->id, 'site_id' => $site->id,
            'asset_reference' => 'SYNTH-NOTIFY-OWNERSHIP', 'manufacturer' => 'Synthetic',
            'model' => 'Simulated', 'source' => 'simulator', 'ocpp_protocol' => '1.6',
        ]);
        $note = InboxNotification::create([
            'user_id' => $owner->id, 'kind' => 'charging.fault.simulated',
            'metadata' => ['source' => 'simulator', 'company_id' => $company->id,
                'station_id' => $station->id, 'charger_id' => $charger->id,
                'physical_verification' => false],
        ]);
        $case = InboxNotification::create([
            'user_id' => $owner->id, 'kind' => 'charging.operational_case.opened',
            'metadata' => ['station_id' => $station->id, 'case_id' => 1,
                'physical_verification' => false],
        ]);
        $this->actingAs($owner)->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 1);
        $originalFault = $note->metadata;
        foreach ([true, 0, 'false', null] as $bogusPhysicalProof) {
            $note->update(['metadata' => array_replace(
                $originalFault, ['physical_verification' => $bogusPhysicalProof]
            )]);
            $this->getJson('/api/notifications?category=charging')
                ->assertOk()->assertJsonPath('total', 0);
            $this->postJson('/api/notifications/'.$note->id.'/read')
                ->assertNotFound();
        }
        $note->update(['metadata' => array_diff_key(
            $originalFault, ['physical_verification' => true]
        )]);
        $this->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 0);
        $note->update(['metadata' => $originalFault]);
        $this->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 1);
        // Source-only simulator notifications must never masquerade as
        // live provider evidence after an old raw metadata update.
        foreach (['live', 'SIMULATOR', null] as $source) {
            $note->update(['metadata' => array_replace(
                $originalFault, ['source' => $source]
            )]);
            $this->getJson('/api/notifications?category=charging')
                ->assertOk()->assertJsonPath('total', 0);
        }
        $note->update(['metadata' => array_diff_key($originalFault, ['source' => true])]);
        $this->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 0);
        $note->update(['metadata' => $originalFault]);
        $this->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 1);
        // SQLite JSON extraction reads the first duplicate key, while PHP
        // decodes the last. Reject this ambiguous stored source record.
        $rawFault = json_encode($originalFault, JSON_THROW_ON_ERROR);
        DB::table('inbox_notifications')->where('id', $note->id)->update([
            'metadata' => substr($rawFault, 0, -1)
                .',"station_id":'.($station->id + 9999).'}',
        ]);
        $this->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 0);
        DB::table('inbox_notifications')->where('id', $note->id)
            ->update(['metadata' => $rawFault]);
        $this->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 1);
        // Capture an authorized query before transfer: executing that same
        // SQL later must still apply the new ownership and role immediately.
        $prebuiltFault = InboxNotification::visibleTo($owner)->whereKey($note->id);
        $prebuiltCase = InboxNotification::visibleTo($owner)->whereKey($case->id);
        // The forged case has no durable command/case relationship and is never visible.
        $this->assertFalse($prebuiltCase->exists());
        Station::whereKey($station->id)->update(['vendor_id' => $next->id]);
        $this->assertFalse($prebuiltFault->exists());
        $this->assertFalse($prebuiltCase->exists());
        foreach (['/api/notifications', '/api/v1/notifications'] as $prefix) {
            $this->getJson($prefix.'?category=charging')->assertOk()
                ->assertJsonPath('total', 0);
            $this->getJson($prefix.'/summary')->assertOk()
                ->assertJsonPath('unread_count', 0);
            $this->postJson($prefix.'/'.$note->id.'/read')->assertNotFound();
            $this->postJson($prefix.'/'.$case->id.'/unread')->assertNotFound();
            $this->postJson($prefix.'/read-through', ['through_id' => $case->id])
                ->assertOk()->assertJsonPath('marked_read', 0);
        }
        $this->actingAs($next)->getJson('/api/notifications')
            ->assertOk()->assertJsonPath('total', 0);
        Station::whereKey($station->id)->update(['vendor_id' => $owner->id]);
        VendorCompany::whereKey($company->id)->update(['owner_id' => $next->id]);
        $this->actingAs($owner)->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 0);
        VendorCompany::whereKey($company->id)->update(['owner_id' => $owner->id]);
        // A retained alert with a stale charger reference cannot be used to
        // reveal a different asset's private operational metadata.
        $note->update(['metadata' => ['source' => 'simulator',
            'company_id' => $company->id, 'station_id' => $station->id,
            'charger_id' => $charger->id + 999, 'physical_verification' => false]]);
        $this->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 0);
        DB::table('users')->where('id', $owner->id)->update(['role' => 'customer']);
        // A stale vendor session is rejected outright after role revocation.
        $this->getJson('/api/notifications?category=charging')->assertStatus(409);
        $this->assertNull($note->fresh()->read_at);
        $this->assertNull($case->fresh()->read_at);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_malformed_stored_operational_metadata_cannot_break_unrelated_inbox_reads(): void
    {
        $owner = User::factory()->create(['role' => 'vendor']);
        $station = Station::create([
            'vendor_id' => $owner->id, 'name' => 'Malformed historical metadata',
            'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai',
            'latitude' => 25, 'longitude' => 55, 'source' => 'simulator',
            'connector_type' => 'CCS2', 'power_kw' => 50,
        ]);
        $company = VendorCompany::create([
            'owner_id' => $owner->id, 'legal_name' => 'Malformed fixture company',
            'country' => 'AE', 'trade_license_number' => 'MALFORMED-SYNTHETIC-NOTE',
            'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'approved',
        ]);
        $site = VendorSite::create([
            'company_id' => $company->id, 'station_id' => $station->id,
            'name' => 'Malformed fixture site', 'country' => 'AE',
            'timezone' => 'Asia/Dubai', 'address' => 'Synthetic',
            'latitude' => 25, 'longitude' => 55,
        ]);
        $charger = VendorCharger::create([
            'company_id' => $company->id, 'site_id' => $site->id,
            'asset_reference' => 'MALFORMED-NOTIFY-SYNTHETIC', 'manufacturer' => 'Synthetic',
            'model' => 'Simulated', 'source' => 'simulator', 'ocpp_protocol' => '1.6',
        ]);
        $safe = $this->makeNotification($owner);
        $fault = InboxNotification::create([
            'user_id' => $owner->id, 'kind' => 'charging.fault.simulated',
            'metadata' => [
                'source' => 'simulator', 'company_id' => $company->id,
                'station_id' => $station->id, 'charger_id' => $charger->id,
                'physical_verification' => false,
            ],
        ]);
        // SQLite can retain truncated historical JSON. PostgreSQL rejects it
        // at the storage boundary: prove that constraint inside a savepoint,
        // then exercise the same private-read guards with a valid JSON scalar
        // whose operational metadata shape is still untrustworthy.
        if (DB::getDriverName() === 'pgsql') {
            try {
                DB::transaction(fn () => DB::table('inbox_notifications')->where('id', $fault->id)
                    ->update(['metadata' => '{"company_id":']));
                $this->fail('PostgreSQL must reject malformed JSON before storage.');
            } catch (QueryException $error) {
                $this->assertSame('22P02', $error->errorInfo[0]);
            }
            DB::table('inbox_notifications')->where('id', $fault->id)
                ->update(['metadata' => json_encode('Invalid operational metadata shape', JSON_THROW_ON_ERROR)]);
        } else {
            DB::table('inbox_notifications')->where('id', $fault->id)
                ->update(['metadata' => '{"company_id":']);
        }
        $this->actingAs($owner);
        foreach (['/api/notifications', '/api/v1/notifications'] as $prefix) {
            $this->getJson($prefix)->assertOk()
                ->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.id', $safe->id);
            $this->getJson($prefix.'/summary')->assertOk()
                ->assertJsonPath('unread_count', 1);
            $this->postJson($prefix.'/'.$fault->id.'/read')->assertNotFound();
            $this->postJson($prefix.'/'.$fault->id.'/unread')->assertNotFound();
        }
        $this->postJson('/api/v1/notifications/read-through', ['through_id' => $fault->id])
            ->assertOk()->assertJsonPath('marked_read', 1)
            ->assertJsonPath('remaining_unread', 0);
        $this->assertNull($fault->fresh()->read_at);
        $this->assertNotNull($safe->fresh()->read_at);
        $this->assertDatabaseCount('inbox_notifications', 2);
    }

    public function test_stale_vendor_role_cannot_change_notification_preferences_or_receipts(): void
    {
        $vendor = User::factory()->create(['role' => 'vendor']);
        $unread = $this->makeNotification($vendor);
        $alreadyRead = $this->makeNotification($vendor);
        $alreadyRead->update(['read_at' => now()->subMinute()]);
        $this->actingAs($vendor);

        // Simulate an independent privileged role change while the browser
        // still holds the original authenticated vendor model snapshot.
        DB::table('users')->where('id', $vendor->id)->update(['role' => 'admin']);
        foreach (['/api/notifications', '/api/v1/notifications',
            '/api/notifications/summary', '/api/v1/notifications/summary',
            '/api/notifications/preferences', '/api/v1/notifications/preferences'] as $url) {
            $this->getJson($url)->assertStatus(409);
        }
        $preference = ['default_category' => 'charging', 'default_unread_only' => true,
            'remind_unresolved_simulator_faults' => false];
        foreach (['/api/notifications/preferences', '/api/v1/notifications/preferences'] as $url) {
            $this->putJson($url, $preference)->assertStatus(409);
        }
        foreach (['/api/notifications/read-through', '/api/v1/notifications/read-through'] as $url) {
            $this->postJson($url, ['through_id' => $alreadyRead->id])->assertStatus(409);
        }
        foreach (['/api/notifications/'.$alreadyRead->id.'/unread',
            '/api/v1/notifications/'.$alreadyRead->id.'/unread',
            '/api/notifications/'.$unread->id.'/read',
            '/api/v1/notifications/'.$unread->id.'/read'] as $url) {
            $this->postJson($url)->assertStatus(409);
        }
        $this->assertDatabaseCount('notification_preferences', 0);
        $this->assertNull($unread->fresh()->read_at);
        $this->assertNotNull($alreadyRead->fresh()->read_at);
        $this->assertSame(0, DB::table('audit_events')
            ->where('actor_id', $vendor->id)->where('action', 'like', 'notifications.%')->count());
    }

    public function test_password_rotation_and_account_suspension_block_stale_receipt_mutations(): void
    {
        foreach (['password' => 'completely-new-credential-hash', 'account_status' => 'suspended',
            'auth_epoch' => 5] as $field => $changed) {
            $actor = User::factory()->create(['role' => 'customer']);
            $unread = $this->makeNotification($actor);
            $read = $this->makeNotification($actor);
            $read->update(['read_at' => now()->subMinute()]);
            $this->actingAs($actor);
            DB::table('users')->where('id', $actor->id)->update([$field => $changed]);

            // Middleware may reject suspended/rotated browser sessions first;
            // either way no stale snapshot can write a receipt or preference.
            foreach ([
                $this->putJson('/api/notifications/preferences', [
                    'default_category' => 'all', 'default_unread_only' => true,
                    'remind_unresolved_simulator_faults' => false,
                ]),
                $this->postJson('/api/notifications/read-through', ['through_id' => $read->id]),
                $this->postJson('/api/notifications/'.$read->id.'/unread'),
                $this->postJson('/api/notifications/'.$unread->id.'/read'),
            ] as $response) {
                $this->assertContains($response->getStatusCode(), [401, 403, 409]);
            }
            $this->assertNull($unread->fresh()->read_at);
            $this->assertNotNull($read->fresh()->read_at);
            $this->assertSame(0, DB::table('audit_events')->where('actor_id', $actor->id)
                ->where('action', 'like', 'notifications.%')->count());
        }
        $this->assertDatabaseCount('notification_preferences', 0);
    }

    public function test_legacy_notification_routes_remain_available_and_scoped(): void
    {
        $owner = User::factory()->create();
        $n = $this->makeNotification($owner);
        $this->actingAs($owner)->getJson('/api/notifications')
            ->assertOk()->assertJsonPath('data.0.id', $n->id);
        $this->getJson('/api/notifications/summary')
            ->assertOk()->assertJsonPath('unread_count', 1);
        $this->postJson('/api/notifications/read-through', ['through_id' => $n->id])
            ->assertOk()->assertJsonPath('remaining_unread', 0);
        $this->postJson('/api/notifications/'.$n->id.'/read')
            ->assertOk()->assertJsonPath('id', $n->id);
    }
}
