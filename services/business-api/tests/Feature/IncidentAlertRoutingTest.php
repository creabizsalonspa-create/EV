<?php

namespace Tests\Feature;

use App\Mail\GenericInboxNotice;
use App\Models\InboxNotification;
use App\Models\User;
use App\Services\Notifications\EmailNotices;
use App\Services\Operations\IncidentAlertRouting;
use App\Services\Operations\OperationalHealth;
use App\Services\Operations\OperationalIncidents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class IncidentAlertRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_admin_opt_in_routes_each_unreviewed_occurrence_once_without_external_action(): void
    {
        config(['operational_health.enabled' => true]);
        Mail::fake();
        $url = '/api/admin/operational-health/alert-preference';
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'admin']);
        $vendor = User::factory()->create(['role' => 'vendor']);
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '0'])->assertUnauthorized();
        $this->actingAs($vendor)->putJson($url, ['enabled' => true, 'expected_revision' => '0'])->assertForbidden();
        $this->actingAs($admin)->putJson($url, ['enabled' => true, 'expected_revision' => '0', 'user_id' => $other->id])->assertUnprocessable();
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '0'])->assertOk()->assertJsonPath('consent_current', true);
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '1'])->assertOk();
        $this->assertSame(1, DB::table('audit_events')->where('action', 'operations.alerts_opt_in')->count());
        $health = app(OperationalHealth::class);
        $scanner = app(OperationalIncidents::class);
        $routing = app(IncidentAlertRouting::class);
        $health->record('scheduler');
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->assertSame(['notices_created' => 1, 'external_actions' => false], $routing->run(1));
        $this->assertSame(0, $routing->run(1)['notices_created']);
        $this->assertSame(1, InboxNotification::visibleTo($admin)->where('kind', 'operations.incident.review')->count());
        $this->assertSame(0, InboxNotification::visibleTo($other)->where('kind', 'operations.incident.review')->count());
        $this->putJson($url, ['enabled' => false, 'expected_revision' => '1'])->assertOk()->assertJsonPath('consent_current', false);
        $health->record('scheduler');
        $scanner->scan($health);
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->assertSame(0, $routing->run()['notices_created']);
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '2'])->assertOk();
        $this->assertSame(1, $routing->run()['notices_created']);
        $this->assertSame(0, $routing->run()['notices_created']);
        DB::table('users')->where('id', $admin->id)->increment('auth_epoch');
        $this->assertSame(0, InboxNotification::visibleTo($admin)->where('kind', 'operations.incident.review')->count());
        $this->assertSame(0, $routing->run()['notices_created']);
        $this->assertDatabaseCount('operational_incident_alert_receipts', 2);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        Mail::assertNothingSent();
    }

    public function test_local_alerts_do_not_trigger_email_even_with_independent_email_consent_and_stale_scans_do_not_route(): void
    {
        config(['operational_health.enabled' => true, 'notification_email.enabled' => true,
            'app.url' => 'https://platform.example', 'mail.default' => 'array', 'mail.from.address' => 'notices@example.test']);
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/notifications/email', [
            'enabled' => true, 'confirmed' => true, 'expected_revision' => '0',
        ])->assertOk();
        $this->putJson('/api/admin/operational-health/alert-preference', ['enabled' => true, 'expected_revision' => '0'])->assertOk();
        $health = app(OperationalHealth::class);
        $scanner = app(OperationalIncidents::class);
        $routing = app(IncidentAlertRouting::class);
        $health->record('scheduler');
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->travel(151)->seconds();
        $this->assertSame(0, $routing->run()['notices_created']);
        $scanner->scan($health);
        $this->assertSame(1, $routing->run()['notices_created']);
        $email = app(EmailNotices::class);
        $this->assertSame(0, $email->prepare());
        $this->assertDatabaseCount('notification_email_outbox', 0);
        Mail::assertNothingSent();
        InboxNotification::create(['user_id' => $admin->id, 'kind' => 'other.account_event']);
        $this->assertSame(1, $email->prepare());
    }

    public function test_separate_incident_email_scope_requires_explicit_current_consent_and_never_replays_old_alerts(): void
    {
        config(['operational_health.enabled' => true, 'notification_email.enabled' => true,
            'notification_email.incident_enabled' => true, 'app.url' => 'https://platform.example',
            'mail.default' => 'array', 'mail.from.address' => 'notices@example.test']);
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $generic = '/api/notifications/email';
        $local = '/api/admin/operational-health/alert-preference';
        $this->actingAs(User::factory()->create())->putJson($generic, [
            'enabled' => true, 'confirmed' => true, 'expected_revision' => '0', 'incident_enabled' => true,
        ])->assertConflict();
        $this->actingAs($admin)->putJson($generic, [
            'enabled' => true, 'confirmed' => true, 'expected_revision' => '0', 'incident_enabled' => true,
        ])->assertConflict();
        $this->putJson($generic, ['enabled' => true, 'confirmed' => true, 'expected_revision' => '0'])
            ->assertOk()->assertJsonPath('incident_consent_current', false);
        $this->putJson($local, ['enabled' => true, 'expected_revision' => '0'])->assertOk();
        $this->putJson($generic, ['enabled' => true, 'confirmed' => true, 'expected_revision' => '1', 'incident_enabled' => true])
            ->assertOk()->assertJsonPath('revision', '2')->assertJsonPath('incident_consent_current', true);
        $health = app(OperationalHealth::class);
        $scanner = app(OperationalIncidents::class);
        $routing = app(IncidentAlertRouting::class);
        $email = app(EmailNotices::class);
        $health->record('scheduler');
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->assertSame(1, $routing->run()['notices_created']);
        $this->assertSame(1, $email->prepare());
        $old = DB::table('notification_email_outbox')->where('user_id', $admin->id)->first();
        DB::table('operational_incident_alert_preferences')->where('user_id', $admin->id)->update(['delivery_mode' => 'invalid']);
        $this->getJson($generic)->assertOk()->assertJsonPath('incident_consent_current', false);
        $this->assertSame('cancelled', $email->deliver($old->id));
        Mail::assertNothingSent();
        DB::table('operational_incident_alert_preferences')->where('user_id', $admin->id)->update(['delivery_mode' => 'all_open']);
        $this->putJson($local, ['enabled' => false, 'expected_revision' => '1'])->assertOk();
        $this->putJson($local, ['enabled' => true, 'expected_revision' => '2'])->assertOk();
        $this->getJson($generic)->assertOk()->assertJsonPath('incident_consent_current', false);
        $this->assertSame('not_attempted', $email->deliver($old->id));
        Mail::assertNothingSent();
        $this->putJson($generic, ['enabled' => true, 'confirmed' => true, 'expected_revision' => '2', 'incident_enabled' => true])
            ->assertOk()->assertJsonPath('revision', '3')->assertJsonPath('incident_consent_current', true);
        $this->assertSame(0, $email->prepare());
        $health->record('scheduler');
        $scanner->scan($health);
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->assertSame(1, $routing->run()['notices_created']);
        $this->assertSame(1, $email->prepare());
        $fresh = DB::table('notification_email_outbox')->where('user_id', $admin->id)->where('state', 'queued')->first();
        $this->assertSame('handed_off', $email->deliver($fresh->id));
        $this->assertSame('not_attempted', $email->deliver($fresh->id));
        Mail::assertSent(GenericInboxNotice::class, 1);
        $this->getJson($generic.'/history')->assertOk()->assertJsonPath('delivery_confirmed', false);
        $this->assertDatabaseHas('notification_email_preferences', ['user_id' => $admin->id, 'incident_consent_revision' => 3]);
        $this->travel(16)->minutes();
        $health->record('scheduler');
        $scanner->scan($health);
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->assertSame(1, $routing->run()['notices_created']);
        $this->assertSame(1, $email->prepare());
        $paused = DB::table('notification_email_outbox')->where('user_id', $admin->id)->where('state', 'queued')->first();
        config(['notification_email.incident_enabled' => false]);
        $this->assertSame('cancelled', $email->deliver($paused->id));
        Mail::assertSent(GenericInboxNotice::class, 1);
        InboxNotification::create(['user_id' => $admin->id, 'kind' => 'other.account_event']);
        $this->assertSame(1, $email->prepare());
        $genericReceipt = DB::table('notification_email_outbox')->where('user_id', $admin->id)->where('state', 'queued')->first();
        $this->assertSame('handed_off', $email->deliver($genericReceipt->id));
        Mail::assertSent(GenericInboxNotice::class, 2);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_payments', 0);
    }

    public function test_acknowledged_incident_and_disabled_monitoring_do_not_route(): void
    {
        config(['operational_health.enabled' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/admin/operational-health/alert-preference', ['enabled' => true, 'expected_revision' => '0'])->assertOk();
        $health = app(OperationalHealth::class);
        $health->record('scheduler');
        $this->travel(180)->seconds();
        app(OperationalIncidents::class)->scan($health);
        $this->postJson('/api/admin/operational-health/acknowledge', [
            'condition_key' => 'scheduler_stale', 'transition_revision' => 1,
        ])->assertOk();
        $this->assertSame(0, app(IncidentAlertRouting::class)->run()['notices_created']);
        config(['operational_health.enabled' => false]);
        $this->assertSame(0, app(IncidentAlertRouting::class)->run()['notices_created']);
        $this->assertDatabaseCount('operational_incident_alert_receipts', 0);
    }

    public function test_fresh_scan_with_missing_condition_evidence_does_not_route_old_open_occurrence(): void
    {
        config(['operational_health.enabled' => true]);
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/admin/operational-health/alert-preference', ['enabled' => true, 'expected_revision' => '0'])->assertOk();
        $health = app(OperationalHealth::class);
        $scanner = app(OperationalIncidents::class);
        $routing = app(IncidentAlertRouting::class);
        $health->record('scheduler');
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->assertDatabaseHas('operational_incident_states', [
            'condition_key' => 'scheduler_stale', 'state' => 'open', 'transitions' => 1,
        ]);
        $this->assertSame(['scheduler_stale' => 1], $scanner->observedOpenConditions(
            DB::table('operational_incident_scan_locks')->where('id', 1)->first()
        ));

        $this->assertSame('observed_open', $scanner->summary()['open'][0]->condition_observation);
        $this->travel(151)->seconds();
        $this->assertSame('not_currently_observed', $scanner->summary()['open'][0]->condition_observation);
        DB::table('operational_heartbeats')->delete();
        $scanner->scan($health);
        $this->assertSame('recent', $scanner->summary()['scanner']['state']);
        $this->assertSame('not_currently_observed', $scanner->summary()['open'][0]->condition_observation);
        $this->assertSame([], $scanner->observedOpenConditions(
            DB::table('operational_incident_scan_locks')->where('id', 1)->first()
        ));
        $this->assertSame(0, $routing->run()['notices_created']);
        $this->assertDatabaseHas('operational_incident_states', [
            'condition_key' => 'scheduler_stale', 'state' => 'open', 'transitions' => 1,
        ]);
        $this->assertDatabaseCount('operational_incident_alert_receipts', 0);

        $health->record('scheduler');
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->assertSame(1, $routing->run()['notices_created']);
        $this->assertSame(0, $routing->run()['notices_created']);
        $this->assertDatabaseCount('operational_incident_alert_receipts', 1);
        $this->assertSame('observed_open', $scanner->summary()['open'][0]->condition_observation);
        Mail::assertNothingSent();
    }

    public function test_overdue_only_delivery_waits_for_exact_current_review_target_without_starving_other_admins(): void
    {
        config(['operational_health.enabled' => true, 'operational_health.review_due_minutes' => '5']);
        $overdue = User::factory()->create(['role' => 'admin']);
        $immediate = User::factory()->create(['role' => 'admin']);
        $url = '/api/admin/operational-health/alert-preference';
        $this->actingAs($overdue)->putJson($url, ['enabled' => true, 'expected_revision' => '0', 'delivery_mode' => 'unknown'])->assertUnprocessable();
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '0', 'delivery_mode' => 'overdue_only'])
            ->assertOk()->assertJsonPath('revision', '1')->assertJsonPath('delivery_mode', 'overdue_only');
        $this->actingAs($immediate)->putJson($url, ['enabled' => true, 'expected_revision' => '0'])
            ->assertOk()->assertJsonPath('delivery_mode', 'all_open');
        $health = app(OperationalHealth::class);
        $scanner = app(OperationalIncidents::class);
        $routing = app(IncidentAlertRouting::class);
        $health->record('scheduler');
        $this->travel(180)->seconds();
        $scanner->scan($health);
        $this->assertSame(1, $routing->run(1)['notices_created']);
        $this->assertSame(0, InboxNotification::visibleTo($overdue)->count());
        $this->assertSame(1, InboxNotification::visibleTo($immediate)->count());
        $this->travel(299)->seconds();
        $scanner->scan($health);
        $this->assertSame(0, $routing->run(1)['notices_created']);
        $this->travel(1)->seconds();
        $scanner->scan($health);
        config(['operational_health.review_due_minutes' => 'invalid']);
        $this->assertSame(0, $routing->run(1)['notices_created']);
        config(['operational_health.review_due_minutes' => '5']);
        $this->assertSame(1, $routing->run(1)['notices_created']);
        $this->assertSame(1, InboxNotification::visibleTo($overdue)->count());
        $this->assertSame(0, $routing->run(1)['notices_created']);
        $this->actingAs($overdue)->putJson($url, ['enabled' => true, 'expected_revision' => '1', 'delivery_mode' => 'all_open'])
            ->assertOk()->assertJsonPath('revision', '2')->assertJsonPath('delivery_mode', 'all_open');
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '1', 'delivery_mode' => 'overdue_only'])->assertConflict();
        $this->assertSame(0, $routing->run()['notices_created']);
    }

    public function test_stale_alert_preference_cannot_restore_revoked_consent(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $url = '/api/admin/operational-health/alert-preference';
        $this->actingAs($admin)->getJson('/api/admin/operational-health')
            ->assertOk()->assertJsonPath('alert_preferences.revision', '0');
        $this->putJson($url, ['enabled' => true])->assertUnprocessable();
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '00'])->assertUnprocessable();
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '0'])
            ->assertOk()->assertJsonPath('revision', '1');
        $this->putJson($url, ['enabled' => false, 'expected_revision' => '1'])
            ->assertOk()->assertJsonPath('revision', '2');
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '0'])->assertConflict();
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '1'])->assertConflict();
        $this->assertDatabaseHas('operational_incident_alert_preferences', [
            'user_id' => $admin->id, 'enabled' => false, 'revision' => 2,
        ]);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'operations.alerts_opt_in')->count());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'operations.alerts_opt_out')->count());
        $this->putJson($url, ['enabled' => false, 'expected_revision' => '2'])
            ->assertOk()->assertJsonPath('revision', '2');
        $this->putJson($url, ['enabled' => true, 'expected_revision' => '2'])
            ->assertOk()->assertJsonPath('revision', '3');
    }

    public function test_legacy_malformed_or_wrong_revision_scan_evidence_cannot_authorize_alert(): void
    {
        config(['operational_health.enabled' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/admin/operational-health/alert-preference', ['enabled' => true, 'expected_revision' => '0'])->assertOk();
        $health = app(OperationalHealth::class);
        $scanner = app(OperationalIncidents::class);
        $routing = app(IncidentAlertRouting::class);
        $health->record('scheduler');
        $this->travel(180)->seconds();
        $scanner->scan($health);
        foreach ([null, 'invalid', '{"scheduler_stale":2}', '{"scheduler_stale":"1"}',
            '{"scheduler_stale":1,"scheduler_stale":1}', '{"unknown":1}', '{"scheduler_stale":0}'] as $invalid) {
            DB::table('operational_incident_scan_locks')->where('id', 1)
                ->update(['observed_open_conditions' => $invalid]);
            $this->assertSame(0, $routing->run()['notices_created']);
        }
        $this->assertDatabaseCount('operational_incident_alert_receipts', 0);
        $scanner->scan($health);
        $this->assertSame(1, $routing->run()['notices_created']);
    }

    public function test_incident_visibility_requires_exact_persisted_notification_receipt(): void
    {
        config(['operational_health.enabled' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/admin/operational-health/alert-preference', [
            'enabled' => true, 'expected_revision' => '0',
        ])->assertOk();
        $health = app(OperationalHealth::class);
        $health->record('scheduler');
        $this->travel(180)->seconds();
        app(OperationalIncidents::class)->scan($health);
        $this->assertSame(1, app(IncidentAlertRouting::class)->run()['notices_created']);
        $notice = InboxNotification::visibleTo($admin)->where('kind', 'operations.incident.review')->sole();
        InboxNotification::create(['user_id' => $admin->id, 'kind' => $notice->kind, 'metadata' => $notice->metadata]);
        $this->assertSame(1, InboxNotification::visibleTo($admin)->where('kind', $notice->kind)->count());
        $metadata = $notice->metadata;
        $notice->update(['metadata' => array_replace($metadata, ['transition_revision' => 999])]);
        $this->assertSame(0, InboxNotification::visibleTo($admin)->where('kind', $notice->kind)->count());
        foreach ([
            array_replace($metadata, ['transition_revision' => (string) $metadata['transition_revision']]),
            array_replace($metadata, ['consent_epoch' => (int) $metadata['consent_epoch']]),
            $metadata + ['private_payload' => 'PRIVATE-UNBOUND-DATA'],
            ['source' => $metadata['source']],
            [],
        ] as $invalid) {
            $notice->update(['metadata' => $invalid]);
            $this->assertSame(0, InboxNotification::visibleTo($admin)->where('kind', $notice->kind)->count());
            $this->getJson('/api/notifications/summary')->assertOk()->assertJsonPath('unread_count', 0);
            $this->postJson('/api/notifications/read-through', ['through_id' => $notice->id])
                ->assertOk()->assertJsonPath('marked_read', 0);
            $this->postJson('/api/notifications/'.$notice->id.'/unread')->assertNotFound();
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::table('inbox_notifications')->where('id', $notice->id)->update([
                'metadata' => '{"condition_key":"scheduler_stale","transition_revision":1,"consent_epoch":"0","source":"local_operational_observation","source":"other"}',
            ]);
            $this->assertSame(0, InboxNotification::visibleTo($admin)->where('kind', $notice->kind)->count());
            DB::table('inbox_notifications')->where('id', $notice->id)->update(['metadata' => '{']);
            $this->assertSame(0, InboxNotification::visibleTo($admin)->where('kind', $notice->kind)->count());
        }
        $notice->update(['metadata' => $metadata]);
        $this->assertSame(1, InboxNotification::visibleTo($admin)->where('kind', $notice->kind)->count());
        $this->getJson('/api/notifications/summary')->assertOk()->assertJsonPath('unread_count', 1);
        $this->postJson('/api/notifications/read-through', ['through_id' => $notice->id])
            ->assertOk()->assertJsonPath('marked_read', 1);
        $this->postJson('/api/notifications/'.$notice->id.'/unread')->assertOk();
        DB::table('operational_incident_alert_receipts')->where('user_id', $admin->id)->update(['notification_id' => null]);
        $this->assertSame(0, InboxNotification::visibleTo($admin)->where('kind', $notice->kind)->count());
    }
}
