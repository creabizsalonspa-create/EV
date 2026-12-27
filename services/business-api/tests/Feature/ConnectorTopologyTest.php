<?php

namespace Tests\Feature;

use App\Models\ChargerCommand;
use App\Models\Charging\SessionLink;
use App\Models\ChargingSession;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorConnector;
use App\Models\VendorOps\VendorSite;
use App\Services\Charging\ConnectorTopology;
use App\Services\Charging\FaultMonitor;
use App\Services\Charging\SessionBridge;
use App\Services\CsmsDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AcceptsPrechargePricing;
use Tests\TestCase;

class ConnectorTopologyTest extends TestCase
{
    use AcceptsPrechargePricing;
    use RefreshDatabase;

    private function topology(?string $protocol = null): array
    {
        config(['csms.session_bridge_enabled' => true, 'csms.simulator_enabled' => true]);
        Http::preventStrayRequests();
        $owner = User::factory()->create(['role' => 'vendor']);
        $customer = User::factory()->create();
        $station = Station::create(['vendor_id' => $owner->id, 'name' => 'Canonical fixture', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55, 'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50]);
        $company = VendorCompany::create(['owner_id' => $owner->id, 'legal_name' => 'Synthetic topology', 'country' => 'AE', 'trade_license_number' => 'PRIVATE', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'approved']);
        $site = VendorSite::create(['company_id' => $company->id, 'station_id' => $station->id, 'name' => 'Canonical site', 'country' => 'AE', 'timezone' => 'Asia/Dubai', 'address' => 'Synthetic', 'latitude' => 25, 'longitude' => 55]);
        $charger = VendorCharger::create(['company_id' => $company->id, 'site_id' => $site->id, 'asset_reference' => 'CANONICAL', 'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'simulator', 'ocpp_protocol' => $protocol]);
        $base = '/api/vendor-ops/companies/'.$company->id.'/chargers/'.$charger->id;
        $binding = $protocol ? DB::table('csms_bindings')->insertGetId(['station_id' => $station->id, 'vendor_charger_id' => $charger->id, 'identifier' => 'ev-test-canonical', 'protocol' => $protocol, 'created_at' => now(), 'updated_at' => now()]) : null;
        $evses = [];
        $maps = [];
        $connectors = [];
        for ($i = 1; $i <= 2; $i++) {
            $evses[] = $this->actingAs($owner)->postJson($base.'/evses', ['number' => $i, 'mode' => $protocol ? 'csms' : 'application', 'binding_id' => $binding, 'source_evse_number' => $protocol === '2.0.1' ? $i + 4 : 0])->assertCreated()->json();
        }
        for ($i = 1; $i <= 3; $i++) {
            $connector = VendorConnector::create(['charger_id' => $charger->id, 'connector_number' => $i, 'connector_type' => 'CCS2', 'max_power_kw' => 50]);
            $connectors[] = $connector;
            $evse = $evses[$i === 3 ? 1 : 0];
            $maps[] = $this->postJson($base.'/evses/'.$evse['id'].'/connectors/'.$connector->id.'/mapping', ['source_connector_number' => $protocol ? $i + 6 : null])->assertCreated()->json();
        }
        $this->actingAs($customer);

        return compact('owner', 'customer', 'station', 'company', 'charger', 'connectors', 'evses', 'maps', 'base', 'binding');
    }

    private function book(array $f, int $index, string $key): array
    {
        return ['station_id' => $f['station']->id, 'connector_mapping_id' => $f['maps'][$index]['id'], 'starts_at' => now()->startOfHour()->addHour()->format('Y-m-d\TH:i:s\Z'), 'idempotency_key' => $key];
    }

    public function test_parallel_evse_bookings_shared_connector_capacity_and_payload_bound_replay(): void
    {
        $f = $this->topology();
        $body = $this->book($f, 0, 'first');
        $r = $this->postJson('/api/reservations', $body)->assertCreated()->json();
        $this->postJson('/api/reservations', $this->book($f, 2, 'parallel'))->assertCreated();
        $this->postJson('/api/reservations', $this->book($f, 1, 'sibling'))->assertConflict();
        $this->postJson('/api/reservations', array_replace($body, ['connector_mapping_id' => $f['maps'][1]['id']]))->assertConflict();
        $f['connectors'][0]->update(['maintenance_blocked' => true]);
        $this->postJson('/api/reservations', $body)->assertOk()->assertJsonPath('id', $r['id']);
        $without = $this->book($f, 2, 'missing');
        unset($without['connector_mapping_id']);
        $this->postJson('/api/reservations', $without)->assertConflict();
        $this->deleteJson('/api/reservations/'.$r['id'])->assertOk();
        $this->postJson('/api/reservations', $this->book($f, 1, 'reuse'))->assertCreated();
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_public_choices_do_not_leak_sources_or_maintenance_reasons_and_scope_remains_enforced(): void
    {
        $f = $this->topology('2.0.1');
        $f['connectors'][0]->update(['maintenance_blocked' => true, 'maintenance_reason' => 'PRIVATE-MAINTENANCE']);
        $r = $this->getJson('/api/stations/'.$f['station']->id.'/connectors')->assertOk()->assertJsonPath('data.0.reservable', false)->assertJsonPath('data.2.reservable', true)->assertJsonPath('data.2.evse_number', 2);
        foreach (['PRIVATE', 'ev-test-canonical', 'binding_id', 'source_target_key'] as $secret) {
            $this->assertStringNotContainsString($secret, $r->getContent());
        }
        $this->getJson('/api/stations?q=Canonical')->assertJsonPath('data.0.reservation_policy', 'canonical')->assertJsonPath('data.0.reservable', false);
        $this->postJson($f['base'].'/evses', ['number' => 9, 'mode' => 'application', 'source_evse_number' => 0])->assertNotFound();
        $this->postJson('/api/reservations', $this->book($f, 0, 'blocked'))->assertConflict();
        $f['company']->update(['status' => 'suspended']);
        $this->postJson('/api/reservations', $this->book($f, 2, 'suspended'))->assertConflict();
    }

    #[DataProvider('protocols')]
    public function test_corrupted_source_mapping_digest_cannot_advertise_freshness_or_admit_reservation(string $protocol): void
    {
        $f = $this->topology($protocol);
        $this->freezeTime();
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $evse = $protocol === '1.6' ? 0 : 5;
        $mapId = $f['maps'][0]['id'];
        $digest = hash('sha256', $binding->id.':'.$evse.':7');
        DB::table('charging_status_observations')->insert([
            'binding_id' => $binding->id, 'source_generation' => FaultMonitor::generation($binding),
            'source_event_id' => 1, 'fingerprint' => str_repeat('c', 64),
            'evse_number' => $evse, 'connector_number' => 7,
            'status' => 'Available', 'error_code' => 'NoError',
            'occurred_at' => now(), 'created_at' => now(),
        ]);
        $path = '/api/stations/'.$f['station']->id.'/connectors';
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.reservable', true)
            ->assertJsonPath('data.0.status_freshness.state', 'recent');
        foreach ([null, str_repeat('f', 64), strtoupper($digest)] as $invalid) {
            DB::table('charging_connector_mappings')->where('id', $mapId)
                ->update(['source_target_key' => $invalid]);
            $this->getJson($path)->assertOk()->assertJsonPath('data.0.reservable', false)
                ->assertJsonPath('data.0.status_freshness.state', 'unknown')
                ->assertJsonPath('data.0.status_freshness.reported_status', null);
            $this->postJson('/api/reservations', $this->book($f, 0, 'digest-recovery'))->assertConflict();
            $this->assertDatabaseCount('reservations', 0);
        }
        DB::table('charging_connector_mappings')->where('id', $mapId)
            ->update(['source_target_key' => $digest]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.reservable', true)
            ->assertJsonPath('data.0.status_freshness.state', 'recent');
        $this->postJson('/api/reservations', $this->book($f, 0, 'digest-recovery'))->assertCreated();
        $this->assertDatabaseCount('reservations', 1);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[DataProvider('protocols')]
    public function test_pending_start_replay_rejects_corrupted_source_mapping_without_duplicating_command(string $protocol): void
    {
        $f = $this->topology($protocol);
        $body = $this->book($f, 0, 'source-replay');
        $booking = $this->postJson('/api/reservations', $body)->assertCreated()->json();
        $this->travelTo(CarbonImmutable::parse($body['starts_at'])->addMinute());
        $this->acceptPrechargePrice($booking['id']);
        $path = '/api/reservations/'.$booking['id'].'/csms-start';
        $queued = $this->postJson($path)->assertAccepted()->json();
        $map = DB::table('charging_connector_mappings')->where('id', $f['maps'][0]['id']);
        $digest = $map->value('source_target_key');
        foreach ([null, str_repeat('f', 64), strtoupper($digest)] as $invalid) {
            $map->update(['source_target_key' => $invalid]);
            $this->postJson($path)->assertConflict();
            $this->assertDatabaseCount('charging_sessions', 1);
            $this->assertDatabaseCount('charger_commands', 1);
            $this->assertDatabaseCount('finance_invoices', 0);
        }
        $map->update(['source_target_key' => $digest]);
        $this->postJson($path)->assertAccepted()->assertJsonPath('session.id', $queued['session']['id']);
        $this->assertDatabaseCount('charger_commands', 1);
        Http::assertNothingSent();
    }

    #[DataProvider('protocols')]
    public function test_dispatch_rejects_changed_source_mapping_digest_before_any_transport(string $protocol): void
    {
        $f = $this->topology($protocol);
        $body = $this->book($f, 0, 'dispatch-digest-fence');
        $booking = $this->postJson('/api/reservations', $body)->assertCreated()->json();
        $this->travelTo(CarbonImmutable::parse($body['starts_at'])->addMinute());
        $this->acceptPrechargePrice($booking['id']);
        $queued = $this->postJson('/api/reservations/'.$booking['id'].'/csms-start')->assertAccepted()->json();
        $id = $queued['start_command']['id'];
        $mapping = DB::table('charging_connector_mappings')->where('id', $f['maps'][0]['id']);
        $digest = $mapping->value('source_target_key');
        $mapping->update(['source_target_key' => str_repeat('f', 64)]);
        Http::fake();
        $result = app(CsmsDispatcher::class)->dispatch($id);
        $this->assertSame('pending', $result->status);
        $this->assertSame('pre_dispatch_source_lineage_changed', $result->failure_code);
        $mapping->update(['source_target_key' => $digest]);
        $this->assertSame('pending', app(CsmsDispatcher::class)->dispatch($id)->status);
        Http::assertNothingSent();
        $this->assertDatabaseCount('charger_commands', 1);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[DataProvider('protocols')]
    public function test_all_recent_source_searches_require_exact_mapping_and_consistent_source_order(string $protocol): void
    {
        $this->freezeTime();
        $f = $this->topology($protocol);
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $evse = $protocol === '1.6' ? 0 : 5;
        $mapId = $f['maps'][0]['id'];
        $digest = hash('sha256', $binding->id.':'.$evse.':7');
        $admin = User::factory()->create(['role' => 'admin']);
        $assertSearches = function (int $available) use ($f, $admin): void {
            $this->actingAs($f['customer']);
            foreach (['/api/stations', '/api/v1/stations', '/api/discovery/search', '/api/v1/discovery/search'] as $endpoint) {
                $this->getJson($endpoint.'?recent_source_status=Available')->assertOk()->assertJsonPath('total', $available);
            }
            $this->actingAs($admin)->getJson('/api/admin/operations/map?recent_source_status=Available')
                ->assertOk()->assertJsonPath('total', $available);
            $this->actingAs($f['customer']);
        };
        $row = [
            'binding_id' => $binding->id, 'source_generation' => FaultMonitor::generation($binding),
            'source_event_id' => 1, 'fingerprint' => str_repeat('c', 64),
            'evse_number' => $evse, 'connector_number' => 7, 'status' => 'Available',
            'error_code' => null, 'occurred_at' => now()->subSeconds(10), 'created_at' => now(),
        ];
        DB::table('charging_status_observations')->insert($row);
        $assertSearches($protocol === '1.6' ? 0 : 1);
        DB::table('charging_status_observations')->where('binding_id', $binding->id)
            ->where('source_event_id', 1)->update(['error_code' => 'NoError']);
        $assertSearches(1);
        foreach ([null, str_repeat('f', 64), strtoupper($digest)] as $invalid) {
            DB::table('charging_connector_mappings')->where('id', $mapId)->update(['source_target_key' => $invalid]);
            $assertSearches(0);
        }
        DB::table('charging_connector_mappings')->where('id', $mapId)->update(['source_target_key' => $digest]);
        $assertSearches(1);
        // A higher source ID with an older clock must suppress the previously
        // visible latest-by-time receipt on all discovery surfaces.
        DB::table('charging_status_observations')->insert(array_replace($row, [
            'source_event_id' => 2, 'status' => 'Faulted', 'error_code' => 'GroundFailure',
            'occurred_at' => now()->subSeconds(20),
        ]));
        $assertSearches(0);
        DB::table('charging_status_observations')->insert(array_replace($row, [
            'source_event_id' => 3, 'error_code' => 'NoError', 'occurred_at' => now(),
        ]));
        $assertSearches(1);
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[DataProvider('protocols')]
    public function test_mapping_writer_hashes_validated_integer_not_request_spelling(string $protocol): void
    {
        $f = $this->topology($protocol);
        $this->actingAs($f['owner']);
        $evse = $f['evses'][0];
        $connector = VendorConnector::create([
            'charger_id' => $f['charger']->id, 'connector_number' => 4,
            'connector_type' => 'CCS2', 'max_power_kw' => 50,
        ]);
        $path = $f['base'].'/evses/'.$evse['id'].'/connectors/'.$connector->id.'/mapping';
        $response = $this->postJson($path, ['source_connector_number' => '+10'])->assertCreated();
        $id = $response->json('id');
        $digest = hash('sha256', $f['binding'].':'.$evse['source_evse_number'].':10');
        $this->assertDatabaseHas('charging_connector_mappings', [
            'id' => $id, 'source_connector_number' => 10, 'source_target_key' => $digest,
        ]);

        $duplicate = VendorConnector::create([
            'charger_id' => $f['charger']->id, 'connector_number' => 5,
            'connector_type' => 'CCS2', 'max_power_kw' => 50,
        ]);
        $duplicatePath = $f['base'].'/evses/'.$evse['id'].'/connectors/'.$duplicate->id.'/mapping';
        $this->postJson($duplicatePath, ['source_connector_number' => 10])->assertConflict();
        $this->postJson($duplicatePath, ['source_connector_number' => '+10'])->assertConflict();
        $this->assertDatabaseCount('charging_connector_mappings', 4);

        $this->actingAs($f['customer']);
        $this->getJson('/api/stations/'.$f['station']->id.'/connectors')->assertOk()
            ->assertJsonPath('data.3.id', $id)->assertJsonPath('data.3.reservable', true);
        $f['maps'][] = ['id' => $id];
        $this->postJson('/api/reservations', $this->book($f, 3, 'normalized-connector'))->assertCreated();
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_application_mapping_cannot_carry_csms_target_metadata(): void
    {
        $f = $this->topology();
        $mapId = $f['maps'][0]['id'];
        $path = '/api/stations/'.$f['station']->id.'/connectors';
        foreach ([
            ['source_connector_number' => 7, 'source_target_key' => null],
            ['source_connector_number' => null, 'source_target_key' => str_repeat('a', 64)],
        ] as $metadata) {
            DB::table('charging_connector_mappings')->where('id', $mapId)->update($metadata);
            $this->getJson($path)->assertOk()->assertJsonPath('data.0.reservable', false)
                ->assertJsonPath('data.0.status_freshness.state', 'unknown');
            $this->postJson('/api/reservations', $this->book($f, 0, 'application-lineage'))->assertConflict();
        }
        DB::table('charging_connector_mappings')->where('id', $mapId)
            ->update(['source_connector_number' => null, 'source_target_key' => null]);
        $this->postJson('/api/reservations', $this->book($f, 0, 'application-lineage'))->assertCreated();
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[DataProvider('protocols')]
    public function test_detached_csms_mapping_cannot_be_reinterpreted_as_application_reservation(string $protocol): void
    {
        $f = $this->topology($protocol);
        $body = $this->book($f, 0, 'detached-source');
        $booking = $this->postJson('/api/reservations', $body)->assertCreated()->json();
        $reservation = Reservation::findOrFail($booking['id']);
        $topology = app(ConnectorTopology::class);
        $evse = DB::table('charging_evses')->where('id', $f['evses'][0]['id']);
        $this->assertSame($f['binding'], $topology->binding($reservation)->id);
        $evse->update(['binding_id' => null]);
        try {
            $topology->binding($reservation);
            $this->fail('A detached CSMS reservation was treated as application inventory.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->travelTo(CarbonImmutable::parse($body['starts_at'])->addMinute());
        $this->postJson('/api/reservations/'.$booking['id'].'/csms-start')->assertConflict();
        $this->postJson('/api/reservations/'.$booking['id'].'/simulate-start')->assertConflict();
        $this->assertDatabaseCount('charging_sessions', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        Http::assertNothingSent();
        $evse->update(['binding_id' => $f['binding']]);
        $this->assertSame($f['binding'], $topology->binding($reservation)->id);
    }

    public function test_unbound_application_reservation_requires_empty_source_metadata(): void
    {
        $f = $this->topology();
        $booking = $this->postJson('/api/reservations', $this->book($f, 0, 'application-identity'))->assertCreated()->json();
        $reservation = Reservation::findOrFail($booking['id']);
        $topology = app(ConnectorTopology::class);
        $map = DB::table('charging_connector_mappings')->where('id', $f['maps'][0]['id']);
        $this->assertNull($topology->binding($reservation));
        $map->update(['source_connector_number' => 7]);
        try {
            $topology->binding($reservation);
            $this->fail('Application reservation retained unexpected source metadata.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $map->update(['source_connector_number' => null]);
        $this->assertNull($topology->binding($reservation));
        $this->assertDatabaseCount('charging_sessions', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        Http::assertNothingSent();
    }

    public function test_application_sessions_are_parallel_across_evses_but_unresolved_prior_slot_blocks_same_evse(): void
    {
        $f = $this->topology();
        $start = now()->startOfHour()->addHour();
        $one = $this->postJson('/api/reservations', $this->book($f, 0, 'a'))->assertCreated()->json();
        $two = $this->postJson('/api/reservations', $this->book($f, 2, 'b'))->assertCreated()->json();
        $later = $this->book($f, 1, 'later');
        $later['starts_at'] = $start->copy()->addMinutes(30)->format('Y-m-d\TH:i:s\Z');
        $three = $this->postJson('/api/reservations', $later)->assertCreated()->json();
        $this->travelTo($start->copy()->addMinutes(1));
        $this->acceptPrechargePrice($one['id']);
        $this->postJson('/api/reservations/'.$one['id'].'/simulate-start')->assertCreated();
        $this->acceptPrechargePrice($two['id']);
        $this->postJson('/api/reservations/'.$two['id'].'/simulate-start')->assertCreated();
        $this->travelTo($start->copy()->addMinutes(31));
        $this->postJson('/api/reservations/'.$three['id'].'/simulate-start')->assertConflict();
        $this->assertSame(2, ChargingSession::where('status', 'charging')->count());
    }

    public function test_connector_freshness_is_scoped_to_current_binding_generation_and_expires_inclusively(): void
    {
        $f = $this->topology('2.0.1');
        $this->freezeTime();
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $path = '/api/stations/'.$f['station']->id.'/connectors';
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.status_freshness.state', 'unknown');
        $observation = ['binding_id' => $binding->id, 'source_generation' => FaultMonitor::generation($binding), 'source_event_id' => 1, 'fingerprint' => str_repeat('a', 64), 'evse_number' => 5, 'connector_number' => 7, 'status' => 'Available', 'error_code' => 'NoError', 'occurred_at' => now(), 'created_at' => now()];
        DB::table('charging_status_observations')->insert($observation);
        $reply = $this->getJson($path)->assertOk()->assertJsonPath('data.0.status_freshness.reported_status', 'Available')
            ->assertJsonPath('data.0.status_freshness.state', 'recent')->assertJsonPath('data.1.status_freshness.state', 'unknown')
            ->assertJsonPath('data.0.availability', 'unknown')->assertJsonPath('data.0.reservable', true)
            ->assertJsonPath('data.0.status_freshness.physical_availability_verified', false);
        foreach (['checked_at', 'observed_at', 'valid_until'] as $field) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/D', $reply->json('data.0.status_freshness.'.$field));
        }
        $this->assertStringNotContainsString($observation['source_generation'], $reply->getContent());
        $this->travel(300)->seconds();
        $this->getJson($path)->assertJsonPath('data.0.status_freshness.state', 'stale')->assertJsonPath('data.0.status_freshness.reported_status', null);
        DB::table('csms_bindings')->where('id', $binding->id)->update(['identifier' => 'ev-test-changed']);
        $this->getJson($path)->assertJsonPath('data.0.status_freshness.state', 'unknown')->assertJsonPath('data.0.status_freshness.observed_at', null);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public function test_conflicting_future_and_faulted_source_reports_never_imply_available(): void
    {
        $f = $this->topology('1.6');
        $this->freezeTime();
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $path = '/api/stations/'.$f['station']->id.'/connectors';
        $row = ['binding_id' => $binding->id, 'source_generation' => FaultMonitor::generation($binding), 'source_event_id' => 1, 'fingerprint' => str_repeat('b', 64), 'evse_number' => 0, 'connector_number' => 7, 'status' => 'Available', 'error_code' => 'GroundFailure', 'occurred_at' => now(), 'created_at' => now()];
        DB::table('charging_status_observations')->insert($row);
        $this->getJson($path)->assertJsonPath('data.0.status_freshness.reported_status', 'Faulted');
        DB::table('charging_status_observations')->insert(array_replace($row, ['source_event_id' => 2, 'status' => 'Charging']));
        $this->getJson($path)->assertJsonPath('data.0.status_freshness.state', 'unknown')->assertJsonPath('data.0.status_freshness.reported_status', null);
        DB::table('charging_status_observations')->insert(array_replace($row, ['source_event_id' => 3, 'occurred_at' => now()->addSecond(), 'error_code' => null]));
        $this->getJson($path)->assertJsonPath('data.0.status_freshness.state', 'unknown');
    }

    public function test_source_status_freshness_index_exists_on_both_supported_databases(): void
    {
        $indexName = 'charging_observation_event_freshness';
        $indexes = DB::getDriverName() === 'pgsql'
            ? DB::select('SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?', ['charging_status_observations'])
            : DB::select("PRAGMA index_list('charging_status_observations')");
        $names = array_map(static fn ($index) => $index->name, $indexes);
        $this->assertContains($indexName, $names);
    }

    public function test_reordered_persisted_source_event_never_reuses_older_available_status(): void
    {
        $f = $this->topology('2.0.1');
        $this->freezeTime();
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $path = '/api/stations/'.$f['station']->id.'/connectors';
        $base = [
            'binding_id' => $binding->id,
            'source_generation' => FaultMonitor::generation($binding),
            'fingerprint' => str_repeat('f', 64),
            'evse_number' => 5,
            'connector_number' => 7,
            'error_code' => 'NoError',
            'created_at' => now(),
        ];

        DB::table('charging_status_observations')->insert($base + [
            'source_event_id' => 1,
            'status' => 'Available',
            'occurred_at' => now()->subSeconds(10),
        ]);
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.0.status_freshness.state', 'recent')
            ->assertJsonPath('data.0.status_freshness.reported_status', 'Available');

        // A more recent authenticated source ID contradicts the old clock.
        // Source ID order must win over a misleading earlier "Available" time.
        DB::table('charging_status_observations')->insert($base + [
            'source_event_id' => 2,
            'status' => 'Faulted',
            'occurred_at' => now()->subSeconds(20),
        ]);
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.0.status_freshness.state', 'unknown')
            ->assertJsonPath('data.0.status_freshness.reported_status', null)
            ->assertJsonPath('data.0.status_freshness.physical_availability_verified', false);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[DataProvider('protocols')]
    public function test_recent_source_search_quarantines_regressed_source_ids_across_web_native_and_admin(string $protocol): void
    {
        $this->freezeTime();
        $f = $this->topology($protocol);
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $admin = User::factory()->create(['role' => 'admin']);
        $row = [
            'binding_id' => $binding->id,
            'source_generation' => FaultMonitor::generation($binding),
            'fingerprint' => str_repeat('e', 64),
            'evse_number' => $protocol === '1.6' ? 0 : 5,
            'connector_number' => 7,
            'error_code' => 'NoError',
            'created_at' => now(),
        ];
        $check = function (int $available) use ($f, $admin) {
            $this->actingAs($f['customer']);
            foreach (['/api/stations', '/api/v1/stations', '/api/discovery/search', '/api/v1/discovery/search'] as $route) {
                $this->getJson($route.'?recent_source_status=Available')->assertOk()->assertJsonPath('total', $available);
                $this->getJson($route.'?recent_source_status=Charging')->assertOk()->assertJsonPath('total', 0);
            }
            $this->actingAs($admin)->getJson('/api/admin/operations/map?recent_source_status=Available')->assertOk()->assertJsonPath('total', $available);
            $this->getJson('/api/admin/operations/map?recent_source_status=Charging')->assertOk()->assertJsonPath('total', 0);
        };

        DB::table('charging_status_observations')->insert($row + [
            'source_event_id' => 1, 'status' => 'Available', 'occurred_at' => now()->subSeconds(10),
        ]);
        $check(1);
        DB::table('charging_status_observations')->insert($row + [
            'source_event_id' => 2, 'status' => 'Charging', 'occurred_at' => now()->subSeconds(20),
        ]);
        $check(0);
        // A later coherent report may restore the reported status; it still
        // cannot imply physical availability or a booking/command entitlement.
        DB::table('charging_status_observations')->insert($row + [
            'source_event_id' => 3, 'status' => 'Available', 'occurred_at' => now()->subSecond(),
        ]);
        $check(1);
        // Source event IDs are global to a binding, not to a connector.
        // A newer sibling event must not invalidate an independent component.
        DB::table('charging_status_observations')->insert(array_replace($row, [
            'source_event_id' => 4, 'connector_number' => 8, 'status' => 'Unavailable', 'occurred_at' => now(),
        ]));
        $check(1);
        $this->actingAs($f['customer'])->getJson('/api/stations/'.$f['station']->id.'/connectors')->assertOk()
            ->assertJsonPath('data.0.status_freshness.state', 'recent')
            ->assertJsonPath('data.0.status_freshness.reported_status', 'Available')
            ->assertJsonPath('data.1.status_freshness.reported_status', 'Unavailable')
            ->assertJsonPath('data.0.status_freshness.physical_availability_verified', false);
        $this->getJson('/api/stations?recent_source_status=Available')->assertOk()
            ->assertJsonPath('data.0.availability', 'unknown')->assertJsonPath('data.0.remote_control', false);
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[DataProvider('protocols')]
    public function test_recent_source_filter_uses_the_exact_current_connector_before_pagination(string $protocol): void
    {
        $this->freezeTime();
        $f = $this->topology($protocol);
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $path = '/api/stations?recent_source_status=Available';
        $this->getJson($path)->assertOk()->assertJsonPath('total', 0);
        $row = ['binding_id' => $binding->id, 'source_generation' => FaultMonitor::generation($binding), 'source_event_id' => 1, 'fingerprint' => str_repeat('a', 64), 'evse_number' => $protocol === '1.6' ? 0 : 5, 'connector_number' => 7, 'status' => 'Available', 'error_code' => 'NoError', 'occurred_at' => now(), 'created_at' => now()];
        DB::table('charging_status_observations')->insert($row);
        foreach (['/api/stations', '/api/v1/stations', '/api/discovery/search', '/api/v1/discovery/search'] as $endpoint) {
            $this->getJson($endpoint.'?recent_source_status=Available')->assertOk()->assertJsonPath('total', 1);
        }
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/admin/operations/map?recent_source_status=Available')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.availability', 'unknown')->assertJsonPath('data.0.remote_control', false);
        $this->actingAs($f['customer']);
        $this->getJson($path)->assertJsonPath('data.0.availability', 'unknown')->assertJsonPath('data.0.reservable', false);
        $f['connectors'][1]->update(['connector_type' => 'Type2', 'max_power_kw' => 100]);
        $this->getJson($path.'&connector_type=Type2')->assertJsonPath('total', 0);
        $this->getJson($path.'&min_power_kw=60')->assertJsonPath('total', 0);
        $this->getJson('/api/discovery/search?recent_source_status=Available&connector=Type2')->assertJsonPath('total', 0);
        DB::table('csms_bindings')->where('id', $binding->id)->update(['identifier' => 'ev-test-filter-rebound']);
        $this->getJson($path)->assertJsonPath('total', 0);
        $this->actingAs($admin)->getJson('/api/admin/operations/map?recent_source_status=Available')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($f['customer']);
        $binding = DB::table('csms_bindings')->find($binding->id);
        DB::table('charging_status_observations')->insert(array_replace($row, ['source_event_id' => 2, 'source_generation' => FaultMonitor::generation($binding)]));
        $this->getJson($path)->assertJsonPath('total', 1);
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_recent_report_filter_rejects_stale_future_conflicting_and_faulted_available_claims(): void
    {
        $this->freezeTime();
        $f = $this->topology('2.0.1');
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $path = '/api/stations?recent_source_status=Available';
        $row = ['binding_id' => $binding->id, 'source_generation' => FaultMonitor::generation($binding), 'source_event_id' => 1, 'fingerprint' => str_repeat('b', 64), 'evse_number' => 5, 'connector_number' => 7, 'status' => 'Available', 'error_code' => null, 'occurred_at' => now()->subSeconds(300), 'created_at' => now()];
        DB::table('charging_status_observations')->insert($row);
        $this->getJson($path)->assertOk()->assertJsonPath('total', 0);
        DB::table('charging_status_observations')->insert(array_replace($row, ['source_event_id' => 2, 'occurred_at' => now()->subSeconds(299)]));
        $this->getJson($path)->assertJsonPath('total', 1);
        DB::table('charging_status_observations')->insert(array_replace($row, ['source_event_id' => 3, 'occurred_at' => now()->addSecond()]));
        $this->getJson($path)->assertJsonPath('total', 0);
        $this->travel(2)->seconds();
        $this->getJson($path)->assertJsonPath('total', 1);
        DB::table('charging_status_observations')->insert(array_replace($row, ['source_event_id' => 4, 'occurred_at' => now()->subSecond(), 'status' => 'Charging']));
        $this->getJson($path)->assertJsonPath('total', 0);
        $this->getJson('/api/stations?recent_source_status=Charging')->assertJsonPath('total', 0);
        DB::table('charging_status_observations')->insert(array_replace($row, ['source_event_id' => 5, 'occurred_at' => now(), 'error_code' => 'GroundFailure']));
        $this->getJson($path)->assertJsonPath('total', 0);
        $this->getJson('/api/stations?recent_source_status=Faulted')->assertJsonPath('total', 1);
        DB::table('charging_status_observations')->insert(array_replace($row, ['source_event_id' => 6, 'occurred_at' => now(), 'created_at' => now()->addSecond()]));
        $this->getJson($path)->assertJsonPath('total', 0);
        $this->getJson('/api/stations?recent_source_status=LIVE')->assertUnprocessable();
    }

    #[DataProvider('protocols')]
    public function test_available_filter_requires_explicit_ocpp16_fault_clear_but_not_ocpp201(string $protocol): void
    {
        $this->freezeTime();
        $f = $this->topology($protocol);
        $binding = DB::table('csms_bindings')->find($f['binding']);
        $admin = User::factory()->create(['role' => 'admin']);
        $row = [
            'binding_id' => $binding->id,
            'source_generation' => FaultMonitor::generation($binding),
            'fingerprint' => str_repeat('d', 64),
            'evse_number' => $protocol === '1.6' ? 0 : 5,
            'connector_number' => 7,
            'status' => 'Available',
            'created_at' => now(),
        ];
        $check = function (int $matches) use ($f, $admin) {
            $this->actingAs($f['customer']);
            foreach (['/api/stations', '/api/v1/stations', '/api/discovery/search', '/api/v1/discovery/search'] as $route) {
                $this->getJson($route.'?recent_source_status=Available')->assertOk()->assertJsonPath('total', $matches);
            }
            $this->getJson('/api/stations/'.$f['station']->id.'/connectors')->assertOk()
                ->assertJsonPath('data.0.status_freshness.reported_status', $matches ? 'Available' : null)
                ->assertJsonPath('data.0.status_freshness.physical_availability_verified', false);
            $this->actingAs($admin)->getJson('/api/admin/operations/map?recent_source_status=Available')
                ->assertOk()->assertJsonPath('total', $matches);
        };
        DB::table('charging_status_observations')->insert($row + [
            'source_event_id' => 1, 'error_code' => null, 'occurred_at' => now()->subSecond(),
        ]);
        $check($protocol === '1.6' ? 0 : 1);
        DB::table('charging_status_observations')->insert($row + [
            'source_event_id' => 2, 'error_code' => 'NoError', 'occurred_at' => now(),
        ]);
        $check(1);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('reservations', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_report_filter_preserves_canonical_ownership_approval_and_local_license_boundaries(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-14T19:59:58Z'));
        $f = $this->topology('1.6');
        $binding = DB::table('csms_bindings')->find($f['binding']);
        DB::table('charging_status_observations')->insert(['binding_id' => $binding->id, 'source_generation' => FaultMonitor::generation($binding), 'source_event_id' => 1, 'fingerprint' => str_repeat('c', 64), 'evse_number' => 0, 'connector_number' => 7, 'status' => 'Available', 'error_code' => 'NoError', 'occurred_at' => now(), 'created_at' => now()]);
        $path = '/api/stations?recent_source_status=Available';
        $this->getJson($path)->assertJsonPath('total', 1);
        foreach ([[$f['company'], 'status', 'suspended'], [$f['connectors'][0], 'maintenance_blocked', true], [$f['station'], 'vendor_id', User::factory()->create(['role' => 'vendor'])->id], [$f['charger'], 'ocpp_protocol', '2.0.1']] as [$model, $field, $value]) {
            $original = $model->{$field};
            $model->update([$field => $value]);
            $this->getJson($path)->assertJsonPath('total', 0);
            $model->update([$field => $original]);
        }
        $f['company']->update(['license_expires_on' => '2026-11-14']);
        $this->getJson($path)->assertJsonPath('total', 1);
        $this->travel(2)->seconds();
        $this->getJson($path)->assertJsonPath('total', 0);
    }

    public static function protocols(): array
    {
        return [['1.6'], ['2.0.1']];
    }

    #[DataProvider('protocols')]
    public function test_csms_dispatch_targets_selected_source_and_parallel_evses(string $protocol): void
    {
        $f = $this->topology($protocol);
        $start = now()->startOfHour()->addHour();
        $bookings = [];
        foreach ([0, 2] as $i) {
            $bookings[] = $this->postJson('/api/reservations', $this->book($f, $i, 'mapped-'.$i))->assertCreated()->json();
        }
        $this->travelTo($start->addMinute());
        Http::fake(['*/dev/token' => Http::response(['accessToken' => 'synthetic']), '*/ocpp/*' => Http::response([['success' => true]])]);
        foreach ($bookings as $index => $booking) {
            $this->postJson('/api/reservations/'.$booking['id'].'/simulate-start')->assertConflict();
            $this->acceptPrechargePrice($booking['id']);
            $queued = $this->postJson('/api/reservations/'.$booking['id'].'/csms-start')->assertAccepted()->json();
            $this->assertSame('submitted', app(CsmsDispatcher::class)->dispatch($queued['start_command']['id'])->status);
            $expected = $protocol === '1.6' ? ($index === 0 ? 7 : 9) : ($index === 0 ? 5 : 6);
            Http::assertSent(fn ($r) => str_contains($r->url(), '/ocpp/') && $r[$protocol === '1.6' ? 'connectorId' : 'evseId'] === $expected);
            $this->postJson('/api/reservations/'.$booking['id'].'/simulate-start')->assertOk()->assertJsonPath('id', $queued['session']['id']);
        }
        $this->assertDatabaseCount('csms_session_links', 2);
        Http::assertSentCount(4);
    }

    public function test_source_inbox_requires_the_exact_canonical_target_before_accepting_energy(): void
    {
        $f = $this->topology('1.6');
        $start = now()->startOfHour()->addHour();
        $booking = $this->postJson('/api/reservations', $this->book($f, 0, 'source'))->assertCreated()->json();
        $this->travelTo($start->addMinute());
        $this->acceptPrechargePrice($booking['id']);
        $queued = $this->postJson('/api/reservations/'.$booking['id'].'/csms-start')->assertAccepted()->json();
        $event = ['event_id' => 'target-proof', 'session_id' => $queued['session']['id'], 'identifier' => 'ev-test-canonical', 'protocol' => '1.6', 'transaction_id' => '333', 'type' => 'started', 'sequence' => 0, 'meter_wh' => 1000, 'occurred_at' => now()->toISOString(), 'source_evse_number' => 0, 'source_connector_number' => 9];
        try {
            app(SessionBridge::class)->ingest($event);
            $this->fail('Wrong source must not be accepted.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertDatabaseCount('csms_inbox_events', 0);
        $event['source_connector_number'] = 7;
        app(SessionBridge::class)->ingest($event);
        $this->assertSame('charging', ChargingSession::findOrFail($queued['session']['id'])->status);
    }

    #[DataProvider('protocols')]
    public function test_mapped_meter_settlement_requires_current_reservation_and_owned_binding_but_not_new_start_policy(string $protocol): void
    {
        $f = $this->topology($protocol);
        $start = now()->startOfHour()->addHour();
        $booking = $this->postJson('/api/reservations', $this->book($f, 0, 'source-settlement'))->assertCreated()->json();
        $this->travelTo($start->addMinute());
        $this->acceptPrechargePrice($booking['id']);
        $queued = $this->postJson('/api/reservations/'.$booking['id'].'/csms-start')->assertAccepted()->json();
        $session = ChargingSession::findOrFail($queued['session']['id']);
        $event = ['event_id' => 'settlement-start', 'session_id' => $session->id,
            'identifier' => 'ev-test-canonical', 'protocol' => $protocol,
            'transaction_id' => '333', 'type' => 'started', 'sequence' => 0,
            'meter_wh' => 1000, 'occurred_at' => now()->toISOString(),
            'source_evse_number' => $protocol === '1.6' ? 0 : 5, 'source_connector_number' => 7];
        $bridge = app(SessionBridge::class);
        $bridge->ingest($event);
        $end = array_replace($event, ['event_id' => 'settlement-end', 'type' => 'ended',
            'sequence' => 1, 'meter_wh' => 2000, 'occurred_at' => now()->addSecond()->toISOString()]);
        $reject = function () use ($bridge, $end, $session) {
            try {
                $bridge->ingest($end);
                $this->fail('Changed canonical target settled energy.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
            $this->assertSame('charging', $session->fresh()->status);
            $this->assertSame(0, (int) $session->fresh()->energy_wh);
            $this->assertDatabaseCount('csms_inbox_events', 1);
            $this->assertDatabaseCount('finance_invoices', 0);
        };
        DB::table('reservations')->where('id', $booking['id'])->update(['connector_mapping_id' => $f['maps'][1]['id']]);
        $reject();
        DB::table('reservations')->where('id', $booking['id'])->update(['connector_mapping_id' => $f['maps'][0]['id']]);
        DB::table('csms_bindings')->where('id', $f['binding'])->update(['vendor_charger_id' => null]);
        $reject();
        DB::table('csms_bindings')->where('id', $f['binding'])->update(['vendor_charger_id' => $f['charger']->id]);
        // New-start policy changes must not strand the genuine active session.
        $f['connectors'][0]->update(['maintenance_blocked' => true]);
        $this->assertSame('applied', $bridge->ingest($end)['outcome']);
        $this->assertSame('duplicate', $bridge->ingest($end)['outcome']);
        $this->assertSame('stopped', $session->fresh()->status);
        $this->assertSame(1000, (int) $session->fresh()->energy_wh);
        $this->assertDatabaseCount('csms_inbox_events', 2);
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('charger_commands', 1);
        Http::assertNothingSent();
    }

    public function test_activation_preserves_legacy_bookings_and_rejects_uncorrelated_outbox_history(): void
    {
        $f = $this->topology();
        DB::table('charging_connector_mappings')->delete();
        $legacy = Reservation::create(['user_id' => $f['customer']->id, 'station_id' => $f['station']->id, 'starts_at' => now()->addHour()->format('Y-m-d H:i:s'), 'idempotency_key' => 'legacy']);
        $url = $f['base'].'/evses/'.$f['evses'][0]['id'].'/connectors/'.$f['connectors'][0]->id.'/mapping';
        $this->actingAs($f['owner'])->postJson($url, [])->assertConflict();
        $this->assertNull($legacy->fresh()->connector_mapping_id);
        $this->actingAs($f['customer'])->deleteJson('/api/reservations/'.$legacy->id)->assertOk();
        $command = ChargerCommand::create(['consent_auth_epoch' => 0, 'actor_id' => $f['owner']->id, 'station_id' => $f['station']->id, 'action' => 'start', 'idempotency_key' => 'legacy-direct', 'payload_hash' => str_repeat('a', 64), 'payload' => []]);
        $this->actingAs($f['owner'])->postJson($url, [])->assertConflict();
        $command->update(['status' => 'cancelled']);
        $this->postJson($url, [])->assertCreated();
        $this->postJson($url, [])->assertConflict();
    }

    public function test_multiple_charge_points_use_their_own_source_binding_not_first_station_match(): void
    {
        $f = $this->topology('2.0.1');
        $charger = VendorCharger::create(['company_id' => $f['company']->id, 'site_id' => $f['charger']->site_id, 'asset_reference' => 'SECOND', 'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'simulator', 'ocpp_protocol' => '2.0.1']);
        $admin = User::factory()->create(['role' => 'admin']);
        $binding = $this->actingAs($admin)->postJson('/api/stations/'.$f['station']->id.'/csms-binding', ['identifier' => 'ev-test-second', 'protocol' => '2.0.1', 'vendor_charger_id' => $charger->id])->assertCreated()->json();
        $base = '/api/vendor-ops/companies/'.$f['company']->id.'/chargers/'.$charger->id;
        $evse = $this->actingAs($f['owner'])->postJson($base.'/evses', ['number' => 1, 'mode' => 'csms', 'binding_id' => $binding['id'], 'source_evse_number' => 8])->assertCreated()->json();
        $this->postJson($base.'/evses', ['number' => 2, 'mode' => 'csms', 'binding_id' => $binding['id'], 'source_evse_number' => 8])->assertConflict();
        $connector = VendorConnector::create(['charger_id' => $charger->id, 'connector_number' => 1, 'connector_type' => 'CCS2', 'max_power_kw' => 50]);
        $map = $this->postJson($base.'/evses/'.$evse['id'].'/connectors/'.$connector->id.'/mapping', ['source_connector_number' => 2])->assertCreated()->json();
        $body = $this->book($f, 0, 'second-source');
        $body['connector_mapping_id'] = $map['id'];
        $booking = $this->actingAs($f['customer'])->postJson('/api/reservations', $body)->assertCreated()->json();
        $this->travelTo(CarbonImmutable::parse($body['starts_at'])->addMinute());
        $this->acceptPrechargePrice($booking['id']);
        $queued = $this->postJson('/api/reservations/'.$booking['id'].'/csms-start')->assertAccepted()->json();
        Http::fake(['*/dev/token' => Http::response(['accessToken' => 'synthetic']), '*/ocpp/*' => Http::response([['success' => true]])]);
        $this->assertSame('submitted', app(CsmsDispatcher::class)->dispatch($queued['start_command']['id'])->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'identifier=ev-test-second') && $r['evseId'] === 8);
        $this->assertSame($binding['id'], SessionLink::findOrFail($queued['link']['id'])->binding_id);
    }

    public function test_catalog_filters_use_actual_mapped_connector_capabilities(): void
    {
        $f = $this->topology();
        foreach ($f['connectors'] as $connector) {
            $connector->update(['connector_type' => 'Type2', 'max_power_kw' => 22]);
        }
        $this->getJson('/api/stations?q=Canonical&connector_type=Type2&min_power_kw=22')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/stations?q=Canonical&connector_type=CCS2')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/stations?q=Canonical&min_power_kw=50')->assertOk()->assertJsonPath('total', 0);
        $f['connectors'][2]->update(['connector_type' => 'CCS2', 'max_power_kw' => 100]);
        $this->getJson('/api/stations?q=Canonical&connector_type=Type2&min_power_kw=50')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_owned_vehicle_matches_canonical_connector_and_is_part_of_the_replay_identity(): void
    {
        $f = $this->topology();
        $f['connectors'][0]->update(['connector_type' => 'Type2']);
        $make = fn ($owner, $type, $name = 'Private garage name') => Vehicle::create(['user_id' => $owner->id, 'name' => $name, 'connector_type' => $type]);
        $correct = $make($f['customer'], 'Type2');
        $wrong = $make($f['customer'], 'CCS2');
        $foreign = $make(User::factory()->create(), 'Type2');
        $body = $this->book($f, 0, 'vehicle-request');
        $this->postJson('/api/reservations', $body + ['vehicle_id' => $wrong->id])->assertUnprocessable();
        $this->postJson('/api/reservations', $body + ['vehicle_id' => $foreign->id])->assertNotFound();
        foreach (['CCS2', null, []] as $forged) {
            $this->postJson('/api/reservations', $body + ['vehicle_id' => $correct->id, 'vehicle_connector_type' => $forged])->assertUnprocessable();
        }
        $this->assertDatabaseCount('reservations', 0);
        $booking = $this->postJson('/api/reservations', $body + ['vehicle_id' => $correct->id])->assertCreated()->assertJsonPath('vehicle_connector_type', 'Type2')->json();
        $this->postJson('/api/reservations', $body + ['vehicle_id' => $correct->id])->assertOk()->assertJsonPath('id', $booking['id']);
        $other = $make($f['customer'], 'Type2', 'Another own EV');
        $this->postJson('/api/reservations', $body + ['vehicle_id' => $other->id])->assertConflict();
        $this->getJson('/api/reservations')->assertJsonPath('data.0.vehicle_label', 'Private garage name');
        $this->getJson('/api/vehicles?connector_type=Type2')->assertJsonCount(2, 'data');
        $this->postJson('/api/reservations', $this->book($f, 2, 'legacy-booking'))->assertCreated()->assertJsonPath('vehicle_id', null);
        $this->actingAs($f['owner'])->getJson('/api/reservations')->assertOk()->assertJsonMissingPath('data.0.vehicle_label')->assertJsonMissingPath('data.0.vehicle_id')->assertJsonMissingPath('data.1.vehicle_id')->assertJsonMissingPath('data.1.vehicle_label')->assertJsonPath('data.1.vehicle_connector_type', 'Type2');
        $this->actingAs(User::factory()->create())->getJson('/api/reservations')->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('reservations', 2);
    }

    public function test_vehicle_schema_changes_preserve_active_slot_indexes_and_existing_bookings(): void
    {
        $f = $this->topology();
        $booking = $this->postJson('/api/reservations', $this->book($f, 0, 'before-schema'))->assertCreated()->json();
        $indexes = fn () => DB::getDriverName() === 'pgsql'
            ? DB::table('pg_indexes')->where('schemaname', DB::raw('current_schema()'))->where('tablename', 'reservations')->orderBy('indexname')->pluck('indexdef', 'indexname')->all()
            : DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', 'reservations')->whereNotNull('sql')->orderBy('name')->pluck('sql', 'name')->all();
        $before = $indexes();
        $migration = require database_path('migrations/2026_11_13_000001_link_reservation_vehicles.php');
        $migration->down();
        $migration->up();
        $this->assertSame($before, $indexes());
        $this->assertDatabaseHas('reservations', ['id' => $booking['id'], 'status' => 'confirmed']);
        $this->postJson('/api/reservations', $this->book($f, 1, 'same-evse'))->assertConflict();
        $this->postJson('/api/reservations', $this->book($f, 2, 'parallel-evse'))->assertCreated();
    }

    public function test_rollback_cannot_erase_vehicle_linked_history(): void
    {
        $f = $this->topology();
        $vehicle = Vehicle::create(['user_id' => $f['customer']->id, 'name' => 'EV', 'connector_type' => 'CCS2']);
        $booking = $this->postJson('/api/reservations', $this->book($f, 0, 'linked') + ['vehicle_id' => $vehicle->id])->assertCreated()->json();
        $migration = require database_path('migrations/2026_11_13_000001_link_reservation_vehicles.php');
        try {
            $migration->down();
            $this->fail('Rollback must retain the historical vehicle link.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Retain vehicle-linked booking history', $e->getMessage());
        }
        $this->assertDatabaseHas('reservations', ['id' => $booking['id'], 'vehicle_id' => $vehicle->id, 'vehicle_connector_type' => 'CCS2']);
    }
}
