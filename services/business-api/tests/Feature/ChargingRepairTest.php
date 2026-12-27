<?php

namespace Tests\Feature;

use App\Models\InboxNotification;
use App\Models\Station;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorCompanyStaff;
use App\Models\VendorOps\VendorSite;
use App\Services\Charging\FaultMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ChargingRepairTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $protocol = '1.6'): array
    {
        Http::preventStrayRequests();
        config(['csms.session_bridge_enabled' => true, 'csms.graphql_secret' => str_repeat('s', 32), 'csms.graphql_url' => 'https://source.test/graphql']);
        $owner = User::factory()->create(['role' => 'vendor']);
        $station = Station::create(['vendor_id' => $owner->id, 'name' => 'Diagnostics fixture', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55, 'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50]);
        $company = VendorCompany::create(['owner_id' => $owner->id, 'legal_name' => 'Fixture', 'country' => 'AE', 'trade_license_number' => 'SYNTHETIC', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'approved']);
        $site = VendorSite::create(['company_id' => $company->id, 'station_id' => $station->id, 'name' => 'Fixture', 'country' => 'AE', 'timezone' => 'Asia/Dubai', 'address' => 'Fixture', 'latitude' => 25, 'longitude' => 55]);
        $charger = VendorCharger::create(['company_id' => $company->id, 'site_id' => $site->id, 'asset_reference' => 'DIAGNOSTICS', 'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'simulator', 'ocpp_protocol' => $protocol]);
        DB::table('csms_bindings')->insert(['station_id' => $station->id, 'vendor_charger_id' => $charger->id, 'identifier' => 'ev-test-diagnostics-'.$charger->id, 'protocol' => $protocol, 'created_at' => now(), 'updated_at' => now()]);

        return [$owner, $company, $charger, '/api/vendor-ops/companies/'.$company->id.'/chargers/'.$charger->id.'/source-diagnostics'];
    }

    private function repairFixture(): array
    {
        [$owner, $company, $charger, $url] = $this->fixture();
        $binding = DB::table('csms_bindings')->where('vendor_charger_id', $charger->id)->first();
        app(FaultMonitor::class)->ingest($binding, ['source_generation' => FaultMonitor::generation($binding), 'events' => [['id' => 10, 'evseId' => 1, 'connectorId' => 1, 'connectorStatus' => 'Faulted', 'errorCode' => 'GroundFailure', 'timestamp' => now()->subMinute()->toISOString()]]]);
        $alert = DB::table('charging_fault_alerts')->first()->id;

        return [$owner, $company, $charger, str_replace('source-diagnostics', 'repair-orders', $url), $alert, $binding];
    }

    private function intent(int $alert, int $version, string $state): array
    {
        return ['request_key' => (string) Str::uuid(), 'alert_id' => $alert, 'expected_version' => $version, 'state' => $state, 'note' => 'PRIVATE repair inspection note'];
    }

    public function test_versioned_lifecycle_requires_recovery_and_preserves_immutable_encrypted_history(): void
    {
        [$owner, , , $url, $alert, $binding] = $this->repairFixture();
        $this->actingAs($owner);
        $alertsUrl = str_replace('repair-orders', 'fault-alerts', $url);
        $this->getJson($alertsUrl)->assertOk()->assertJsonPath('data.0.id', $alert)->assertJsonPath('data.0.repair_review_closed_at', null);
        $create = $this->intent($alert, 0, 'open');
        $id = $this->postJson($url, $create)->assertOk()->assertJsonPath('version', 1)->json('id');
        $this->postJson($url, $create)->assertOk()->assertJsonPath('replayed', true);
        $this->postJson($url, $create + [])->assertOk();
        $changed = $create;
        $changed['note'] = 'Another different repair note';
        $this->postJson($url, $changed)->assertConflict();
        $this->postJson($url, $this->intent($alert, 0, 'open'))->assertConflict();
        $this->postJson($url, $this->intent($alert, 1, 'closed'))->assertConflict();
        $this->postJson($url, $this->intent($alert, 1, 'in_progress'))->assertOk()->assertJsonPath('version', 2);
        $this->postJson($url, $this->intent($alert, 2, 'review'))->assertOk();
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertConflict();
        app(FaultMonitor::class)->ingest($binding, ['source_generation' => FaultMonitor::generation($binding), 'events' => [['id' => 11, 'evseId' => 1, 'connectorId' => 1, 'connectorStatus' => 'Available', 'errorCode' => 'NoError', 'timestamp' => now()->toISOString()]]]);
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertOk()->assertJsonPath('capacity_changed', false)->assertJsonPath('commands_sent', false);
        $closed = $this->getJson($alertsUrl)->assertOk()->assertJsonPath('data.0.id', $alert)
            ->assertJsonPath('physical_charging_verified', false)->assertJsonMissingPath('data.0.note_ciphertext')
            ->json('data.0.repair_review_closed_at');
        $this->assertNotEmpty($closed);
        $this->getJson(str_replace('/api/', '/api/v1/', $alertsUrl))->assertOk()->assertJsonPath('data.0.repair_review_closed_at', $closed);

        app(FaultMonitor::class)->ingest($binding, ['source_generation' => FaultMonitor::generation($binding), 'events' => [[
            'id' => 12, 'evseId' => 1, 'connectorId' => 1, 'connectorStatus' => 'Faulted',
            'errorCode' => 'GroundFailure', 'timestamp' => now()->toISOString(),
        ]]]);
        $this->getJson($alertsUrl)->assertOk()->assertJsonPath('data.0.source_event_id', 12)->assertJsonPath('data.0.repair_review_closed_at', null)
            ->assertJsonPath('data.1.repair_review_closed_at', $closed);

        $this->postJson($url, $this->intent($alert, 4, 'open'))->assertOk();
        $this->getJson($alertsUrl)->assertOk()->assertJsonPath('data.1.repair_review_closed_at', null);
        $list = $this->getJson($url)->assertOk()->assertJsonPath('data.0.state', 'open')->assertJsonPath('physical_repair_verified', false);
        $this->assertStringNotContainsString('PRIVATE repair', $list->getContent());
        $this->assertStringContainsString('no-store', $list->headers->get('Cache-Control'));
        $this->getJson($url.'/'.$id.'/history')->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('data.0.note', $create['note']);
        $this->assertDatabaseCount('charging_repair_events', 5);
        $this->assertStringNotContainsString('PRIVATE repair', DB::table('charging_repair_events')->first()->note_ciphertext);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        Http::assertNothingSent();
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_repair_review_cannot_close_on_historical_recovery_after_new_fault_until_source_clears(string $protocol): void
    {
        [$owner, $company, $charger, $diagnostics] = $this->fixture($protocol);
        $binding = DB::table('csms_bindings')->where('vendor_charger_id', $charger->id)->firstOrFail();
        $generation = FaultMonitor::generation($binding);
        $monitor = app(FaultMonitor::class);
        $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
            'id' => 10, 'evseId' => 1, 'connectorId' => 1,
            'connectorStatus' => 'Faulted', 'errorCode' => 'GroundFailure',
            'timestamp' => now()->subMinutes(4)->toISOString(),
        ]]]);
        $alert = DB::table('charging_fault_alerts')->value('id');
        $url = str_replace('source-diagnostics', 'repair-orders', $diagnostics);
        $this->actingAs($owner);
        $this->postJson($url, $this->intent($alert, 0, 'open'))->assertOk();
        $this->postJson($url, $this->intent($alert, 1, 'in_progress'))->assertOk();
        $this->postJson($url, $this->intent($alert, 2, 'review'))->assertOk();

        $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
            'id' => 11, 'evseId' => 1, 'connectorId' => 1,
            'connectorStatus' => 'Available', 'errorCode' => 'NoError',
            'timestamp' => now()->subMinutes(3)->toISOString(),
        ]]]);
        $this->assertNotNull(DB::table('charging_fault_alerts')->where('id', $alert)->value('recovery_observation_id'));
        $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
            'id' => 12, 'evseId' => 1, 'connectorId' => 1,
            'connectorStatus' => 'Faulted', 'errorCode' => 'GroundFailure',
            'timestamp' => now()->subMinutes(2)->toISOString(),
        ]]]);
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertConflict();
        $this->assertDatabaseHas('charging_repair_orders', [
            'alert_id' => $alert, 'state' => 'review', 'version' => 3,
        ]);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);

        $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
            'id' => 13, 'evseId' => 1, 'connectorId' => 1,
            'connectorStatus' => 'Available', 'errorCode' => 'NoError',
            'timestamp' => now()->subMinute()->toISOString(),
        ]]]);
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertOk()
            ->assertJsonPath('state', 'closed')
            ->assertJsonPath('capacity_changed', false)
            ->assertJsonPath('commands_sent', false);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public function test_repair_review_never_trusts_wrong_connector_recovery_or_regressed_source_clock(): void
    {
        [$owner, , , $url, $alert, $binding] = $this->repairFixture();
        $this->actingAs($owner);
        $this->postJson($url, $this->intent($alert, 0, 'open'))->assertOk();
        $this->postJson($url, $this->intent($alert, 1, 'in_progress'))->assertOk();
        $this->postJson($url, $this->intent($alert, 2, 'review'))->assertOk();
        $generation = FaultMonitor::generation($binding);
        $monitor = app(FaultMonitor::class);
        $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
            'id' => 11, 'evseId' => 1, 'connectorId' => 1,
            'connectorStatus' => 'Available', 'errorCode' => 'NoError',
            'timestamp' => now()->subSeconds(20)->toISOString(),
        ]]]);
        $valid = DB::table('charging_fault_alerts')->where('id', $alert)->value('recovery_observation_id');
        $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
            'id' => 12, 'evseId' => 2, 'connectorId' => 1,
            'connectorStatus' => 'Available', 'errorCode' => 'NoError',
            'timestamp' => now()->subSeconds(10)->toISOString(),
        ]]]);
        $other = DB::table('charging_status_observations')
            ->where('source_generation', $generation)->where('source_event_id', 12)->value('id');
        DB::table('charging_fault_alerts')->where('id', $alert)
            ->update(['recovery_observation_id' => $other]);
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertConflict();

        DB::table('charging_fault_alerts')->where('id', $alert)
            ->update(['recovery_observation_id' => $valid]);
        $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
            'id' => 13, 'evseId' => 1, 'connectorId' => 1,
            'connectorStatus' => 'Available', 'errorCode' => 'NoError',
            'timestamp' => now()->subMinutes(3)->toISOString(),
        ]]]);
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertConflict();
        $this->assertDatabaseHas('charging_repair_orders', [
            'alert_id' => $alert, 'state' => 'review', 'version' => 3,
        ]);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_closed_repair_history_pins_source_evidence_and_never_invents_legacy_proof(string $protocol): void
    {
        [$owner, , $charger, $diagnostics] = $this->fixture($protocol);
        $binding = DB::table('csms_bindings')->where('vendor_charger_id', $charger->id)->firstOrFail();
        $generation = FaultMonitor::generation($binding);
        $monitor = app(FaultMonitor::class);
        $evse = $protocol === '1.6' ? 0 : 1;
        foreach ([
            [10, 'Faulted', 'GroundFailure', now()->subMinutes(3)],
            [11, 'Available', 'NoError', now()->subMinutes(2)],
            [12, 'Available', 'NoError', now()->subMinute()],
        ] as [$eventId, $status, $code, $at]) {
            $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
                'id' => $eventId, 'evseId' => $evse, 'connectorId' => 1,
                'connectorStatus' => $status, 'errorCode' => $code,
                'timestamp' => $at->toISOString(),
            ]]]);
        }
        $alert = DB::table('charging_fault_alerts')->value('id');
        $url = str_replace('source-diagnostics', 'repair-orders', $diagnostics);
        $this->actingAs($owner);
        $id = $this->postJson($url, $this->intent($alert, 0, 'open'))->assertOk()->json('id');
        $this->postJson($url, $this->intent($alert, 1, 'in_progress'))->assertOk();
        $this->postJson($url, $this->intent($alert, 2, 'review'))->assertOk();
        $close = $this->intent($alert, 3, 'closed');
        $this->postJson($url, $close)->assertOk();
        $this->postJson($url, $close)->assertOk()->assertJsonPath('replayed', true);
        $history = $url.'/'.$id.'/history';
        $proof = $this->getJson($history)->assertOk()
            ->assertJsonPath('data.0.closure_evidence.status', 'source_recovery_recorded')
            ->assertJsonPath('data.0.closure_evidence.fault.source_event_id', 10)
            ->assertJsonPath('data.0.closure_evidence.recovery.source_event_id', 11)
            ->assertJsonPath('data.0.closure_evidence.latest.source_event_id', 12)
            ->assertJsonPath('data.0.closure_evidence.physical_repair_verified', false)
            ->assertJsonMissingPath('data.0.closure_evidence.source_generation')
            ->assertJsonMissingPath('data.0.closure_evidence.latest.fingerprint')
            ->json('data.0.closure_evidence');
        $this->getJson(str_replace('/api/', '/api/v1/', $history))->assertOk()
            ->assertJsonPath('data.0.closure_evidence', $proof);
        $stored = DB::table('charging_repair_events')->where('order_id', $id)->where('version', 4)->value('closure_evidence');
        $this->assertNotNull($stored);

        $monitor->ingest($binding, ['source_generation' => $generation, 'events' => [[
            'id' => 13, 'evseId' => $evse, 'connectorId' => 1,
            'connectorStatus' => 'Faulted', 'errorCode' => 'GroundFailure',
            'timestamp' => now()->toISOString(),
        ]]]);
        $this->postJson($url, $this->intent($alert, 4, 'open'))->assertOk();
        $this->getJson($history)->assertOk()
            ->assertJsonPath('data.0.closure_evidence', null)
            ->assertJsonPath('data.1.closure_evidence', $proof);
        $this->assertSame($stored, DB::table('charging_repair_events')->where('order_id', $id)->where('version', 4)->value('closure_evidence'));
        DB::table('charging_repair_events')->where('order_id', $id)->where('version', 4)->update(['closure_evidence' => null]);
        $this->getJson($history)->assertOk()
            ->assertJsonPath('data.1.closure_evidence.status', 'requires_review')
            ->assertJsonPath('data.1.closure_evidence.physical_repair_verified', false);
        $this->assertDatabaseCount('charging_repair_events', 5);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        Http::assertNothingSent();
    }

    public function test_old_healthy_source_receipt_cannot_close_repair_without_new_fresh_evidence(): void
    {
        [$owner, , , $url, $alert, $binding] = $this->repairFixture();
        $this->actingAs($owner);
        $this->postJson($url, $this->intent($alert, 0, 'open'))->assertOk();
        $this->postJson($url, $this->intent($alert, 1, 'in_progress'))->assertOk();
        $this->postJson($url, $this->intent($alert, 2, 'review'))->assertOk();
        $generation = FaultMonitor::generation($binding);
        app(FaultMonitor::class)->ingest($binding, [
            'source_generation' => $generation,
            'events' => [[
                'id' => 11, 'evseId' => 1, 'connectorId' => 1,
                'connectorStatus' => 'Available', 'errorCode' => 'NoError',
                'timestamp' => now()->toISOString(),
            ]],
        ]);
        $this->assertNotNull(DB::table('charging_fault_alerts')->where('id', $alert)->value('recovery_observation_id'));
        $this->travel(7)->minutes();
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertConflict();
        $this->assertDatabaseHas('charging_repair_orders', [
            'alert_id' => $alert, 'state' => 'review', 'version' => 3,
        ]);
        app(FaultMonitor::class)->ingest($binding, [
            'source_generation' => $generation,
            'events' => [[
                'id' => 12, 'evseId' => 1, 'connectorId' => 1,
                'connectorStatus' => 'Available', 'errorCode' => 'NoError',
                'timestamp' => now()->toISOString(),
            ]],
        ]);
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertOk()
            ->assertJsonPath('capacity_changed', false)
            ->assertJsonPath('commands_sent', false);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_private_scopes_read_only_staff_and_rebinding_fences(): void
    {
        [$owner, $company, $charger, $url, $alert, $binding] = $this->repairFixture();
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();
        $this->actingAs($owner)->postJson($url, $this->intent($alert, 0, 'open'))->assertOk();
        $staff = User::factory()->create();
        VendorCompanyStaff::create(['company_id' => $company->id, 'user_id' => $staff->id, 'email' => $staff->email, 'status' => 'active', 'permissions' => ['inventory.read']]);
        $this->actingAs($staff)->getJson($url)->assertOk()->assertJsonPath('can_manage', false);
        $this->postJson($url, $this->intent($alert, 1, 'in_progress'))->assertNotFound();
        $this->actingAs($owner);
        DB::table('csms_bindings')->where('id', $binding->id)->update(['identifier' => 'ev-test-rebound']);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'/1/history')->assertNotFound();
        $this->postJson($url, $this->intent($alert, 1, 'in_progress'))->assertNotFound();
    }

    public function test_admin_repair_review_and_source_based_closure_notify_owner_once(): void
    {
        [$owner, $company, $charger, $url, $alert, $binding] = $this->repairFixture();
        $admin = User::factory()->create(['role' => 'admin']);
        $outsider = User::factory()->create(['role' => 'vendor']);
        $this->actingAs($admin);

        $open = $this->intent($alert, 0, 'open');
        $this->postJson($url, $open)->assertOk();
        $this->postJson($url, $this->intent($alert, 1, 'in_progress'))->assertOk();
        $review = $this->intent($alert, 2, 'review');
        $this->postJson($url, $review)->assertOk();
        $this->postJson($url, $review)->assertOk()->assertJsonPath('replayed', true);
        $note = InboxNotification::where('kind', 'charging.repair.review_requested.simulated')
            ->firstOrFail();
        $this->assertSame($owner->id, $note->user_id);
        $this->assertSame($company->id, $note->metadata['company_id']);
        $this->assertSame($charger->id, $note->metadata['charger_id']);
        $this->assertSame($alert, $note->metadata['alert_id']);
        $this->assertSame('simulator', $note->metadata['source']);
        $this->assertFalse($note->metadata['physical_verification']);
        $this->assertStringNotContainsString($review['note'], json_encode($note->metadata));
        $this->assertDatabaseCount('inbox_notifications', 3);
        $this->assertSame(1, InboxNotification::where('kind', 'charging.repair.opened.simulated')->count());
        $this->assertSame(1, InboxNotification::where('kind', 'charging.repair.work_started.simulated')->count());

        // A case cannot be closed merely by an operator assertion.
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertConflict();
        $this->assertDatabaseCount('inbox_notifications', 3);
        app(FaultMonitor::class)->ingest($binding, [
            'source_generation' => FaultMonitor::generation($binding),
            'events' => [[
                'id' => 11, 'evseId' => 1, 'connectorId' => 1,
                'connectorStatus' => 'Available', 'errorCode' => 'NoError',
                'timestamp' => now()->toISOString(),
            ]],
        ]);
        $close = $this->intent($alert, 3, 'closed');
        $this->postJson($url, $close)->assertOk();
        $this->postJson($url, $close)->assertOk()->assertJsonPath('replayed', true);
        $closed = InboxNotification::where('kind', 'charging.repair.review_closed.simulated')
            ->firstOrFail();
        $this->assertSame($owner->id, $closed->user_id);
        $this->assertFalse($closed->metadata['physical_verification']);
        $this->assertTrue($closed->metadata['review_only']);
        $this->assertDatabaseCount('inbox_notifications', 4);
        $this->postJson($url, $this->intent($alert, 4, 'open'))
            ->assertOk()->assertJsonPath('state', 'open');
        $this->assertSame(1, InboxNotification::where('kind', 'charging.repair.reopened.simulated')->count());
        $this->assertDatabaseCount('inbox_notifications', 5);
        $this->actingAs($owner)->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 5);
        $this->actingAs($outsider)->getJson('/api/notifications?category=charging')
            ->assertOk()->assertJsonPath('total', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        Http::assertNothingSent();
    }

    public function test_scoped_repair_notification_focus_finds_older_order_page(): void
    {
        [$owner, , , $url, $alert, $binding] = $this->repairFixture();
        $this->actingAs($owner);
        $firstId = $this->postJson($url, $this->intent($alert, 0, 'open'))
            ->assertOk()->json('id');
        // Synthetic historical order rows only. Never create hardware or
        // financial state. Force a real second-page focus target.
        for ($i = 1; $i <= 26; $i++) {
            $observation = DB::table('charging_status_observations')->insertGetId([
                'binding_id' => $binding->id,
                'source_generation' => FaultMonitor::generation($binding),
                'source_event_id' => 100 + $i,
                'fingerprint' => hash('sha256', 'repair-focus-'.$i),
                'evse_number' => 1, 'connector_number' => 1,
                'status' => 'Faulted', 'error_code' => 'GroundFailure',
                'occurred_at' => now()->subMinutes(5), 'created_at' => now(),
            ]);
            $newAlert = DB::table('charging_fault_alerts')->insertGetId([
                'observation_id' => $observation,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('charging_repair_orders')->insert([
                'alert_id' => $newAlert, 'created_by' => $owner->id,
                'state' => 'open', 'version' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->getJson($url.'?focus_order_id='.$firstId)
            ->assertOk()->assertJsonPath('focus_page', 2)
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('total', 27)
            ->assertJsonPath('data.1.id', $firstId);
        $this->getJson(str_replace('/api/', '/api/v1/', $url)
            .'?focus_order_id='.$firstId)
            ->assertOk()->assertJsonPath('focus_page', 2);
        $this->getJson($url.'?focus_order_id=0')->assertUnprocessable();
        $this->getJson($url.'?focus_order_id=not-a-number')->assertUnprocessable();
        $this->getJson($url.'?focus_order_id=900000000')->assertNotFound();
        $outsider = User::factory()->create(['role' => 'vendor']);
        $this->actingAs($outsider)->getJson($url.'?focus_order_id='.$firstId)
            ->assertNotFound();
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        Http::assertNothingSent();
    }

    public function test_owner_repair_updates_do_not_generate_self_notices(): void
    {
        [$owner, , , $url, $alert, $binding] = $this->repairFixture();
        $this->actingAs($owner);
        foreach ([
            [0, 'open'], [1, 'in_progress'], [2, 'review'],
        ] as [$version, $state]) {
            $this->postJson($url, $this->intent($alert, $version, $state))->assertOk();
        }
        app(FaultMonitor::class)->ingest($binding, [
            'source_generation' => FaultMonitor::generation($binding),
            'events' => [[
                'id' => 11, 'evseId' => 1, 'connectorId' => 1,
                'connectorStatus' => 'Available', 'errorCode' => 'NoError',
                'timestamp' => now()->toISOString(),
            ]],
        ]);
        $this->postJson($url, $this->intent($alert, 3, 'closed'))->assertOk();
        $this->assertDatabaseCount('inbox_notifications', 0);
    }

    public function test_native_admin_uses_same_version_and_source_guards(): void
    {
        [, , , $url, $alert] = $this->repairFixture();
        $admin = User::factory()->create(['role' => 'admin']);
        // A real persisted bearer exercises the current-token guard. Sanctum's
        // actingAs helper installs a Mockery token with no database identity.
        $issued = $admin->createToken('repair-native-fixture');
        $this->actingAs($admin->fresh()->withAccessToken($issued->accessToken), 'sanctum');
        $native = str_replace('/api/', '/api/v1/', $url);
        $this->postJson($native, $this->intent($alert, 0, 'open'))->assertForbidden();
        $this->getJson($native)->assertForbidden();
        // The separate browser credential must not retain the native token.
        $this->actingAs($admin->fresh(), 'web')->postJson($url, $this->intent($alert, 0, 'open'))->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('can_manage', true);
        $this->postJson($url, $this->intent($alert, 1, 'review'))->assertConflict();
    }
}
