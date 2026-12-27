<?php

namespace Tests\Feature;

use App\Http\Controllers\ChargerLiveConnectorsController;
use App\Http\Controllers\ChargerResetController;
use App\Http\Controllers\RegisteredChargerFleetController;
use App\Models\Charging\AdmissionProfile;
use App\Models\Charging\ConnectorMapping;
use App\Models\Charging\Evse;
use App\Models\Station;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorConnector;
use App\Models\VendorOps\VendorSite;
use App\Services\Charging\DirectSourceAuthority;
use App\Services\Charging\DirectSourceRegistrationEpoch;
use App\Services\Charging\RemoteSessionAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChargerLiveConnectorsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $protocol = '1.6'): array
    {
        Http::preventStrayRequests();
        config([
            'csms.session_bridge_enabled' => true,
            'csms.graphql_secret' => str_repeat('x', 64),
            'csms.graphql_url' => 'https://source.test/graphql',
        ]);
        $owner = User::factory()->create(['role' => 'vendor']);
        $station = Station::create([
            'vendor_id' => $owner->id, 'name' => 'Live source simulator',
            'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai',
            'latitude' => 25, 'longitude' => 55, 'source' => 'simulator',
            'connector_type' => 'CCS2', 'power_kw' => 50,
        ]);
        $company = VendorCompany::create([
            'owner_id' => $owner->id, 'legal_name' => 'Synthetic owner',
            'country' => 'AE', 'trade_license_number' => 'SYNTHETIC',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'approved',
        ]);
        $site = VendorSite::create([
            'company_id' => $company->id, 'station_id' => $station->id,
            'name' => 'Local', 'country' => 'AE', 'timezone' => 'Asia/Dubai',
            'address' => 'Synthetic', 'latitude' => 25, 'longitude' => 55,
        ]);
        $charger = VendorCharger::create([
            'company_id' => $company->id, 'site_id' => $site->id,
            'asset_reference' => 'LIVE-'.$protocol, 'manufacturer' => 'Synthetic',
            'model' => 'Fixture', 'source' => 'simulator', 'ocpp_protocol' => $protocol,
        ]);
        $binding = DB::table('csms_bindings')->insertGetId([
            'station_id' => $station->id, 'vendor_charger_id' => $charger->id,
            'identifier' => 'ev-test-live-'.$charger->id, 'protocol' => $protocol,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $evse = Evse::create([
            'charger_id' => $charger->id, 'number' => 1, 'mode' => 'csms',
            'binding_id' => $binding,
            'source_evse_number' => $protocol === '1.6' ? 0 : 1,
        ]);
        for ($number = 1; $number <= 2; $number++) {
            $connector = VendorConnector::create([
                'charger_id' => $charger->id, 'connector_number' => $number,
                'connector_type' => 'CCS2', 'max_power_kw' => 50,
            ]);
            ConnectorMapping::create([
                'station_id' => $station->id, 'evse_id' => $evse->id,
                'connector_id' => $connector->id,
                'source_connector_number' => $number,
                'source_target_key' => hash('sha256', $binding.':'.($protocol === '1.6' ? 0 : 1).':'.$number),
            ]);
        }

        return [
            'owner' => $owner, 'company' => $company, 'charger' => $charger,
            'station' => $station,
            'url' => '/api/vendor-ops/companies/'.$company->id.'/chargers/'.$charger->id.'/live-connectors',
            'protocol' => $protocol,
        ];
    }

    private function registeredFixture(string $protocol, bool $reverseReceipt = false, int $sourceStationId = 42): array
    {
        $f = $this->fixture($protocol);
        $f['station']->update(['source' => 'direct_unverified']);
        $f['charger']->update(['source' => 'direct_unverified']);
        config(['csms.registered_live_monitoring_enabled' => true, 'csms.session_bridge_enabled' => false,
            'csms.registered_source_authority_epoch' => 1]);
        app(DirectSourceAuthority::class)->provision('test-direct-source');
        DB::table('charging_connector_mappings')->where('station_id', $f['station']->id)->delete();
        Evse::where('charger_id', $f['charger']->id)->delete();
        $binding = DB::table('csms_bindings')->where('vendor_charger_id', $f['charger']->id)->first();
        $identity = 'DIRECT-'.$f['charger']->id;
        DB::table('csms_bindings')->where('id', $binding->id)->update(['identifier' => $identity]);
        $profile = AdmissionProfile::create(['charger_id' => $f['charger']->id, 'identity' => $identity, 'protocol' => $protocol]);
        $generation = hash('sha256', 'citrineos-v2.1.0-tenant-1|'.config('csms.graphql_url'));
        $payload = hash('sha256', json_encode([$f['company']->id, $f['owner']->id,
            $f['charger']->id, $f['station']->id, $identity, $protocol,
            $f['charger']->manufacturer, $f['charger']->model, $generation], JSON_THROW_ON_ERROR));
        $admin = User::factory()->create(['role' => 'admin']);
        $offline = [
            'id' => $sourceStationId, 'tenantId' => 1, 'ocppConnectionName' => $identity,
            'protocol' => 'ocpp'.$protocol, 'isOnline' => false,
            'chargePointVendor' => $f['charger']->manufacturer, 'chargePointModel' => $f['charger']->model,
        ];
        $f['receipt'] = DB::table('charger_source_registrations')->insertGetId([
            'charger_id' => $f['charger']->id, 'binding_id' => $binding->id, 'profile_id' => $profile->id,
            'actor_id' => $admin->id, 'idempotency_key' => 'direct-live-test', 'payload_hash' => $payload,
            'source_generation' => $generation, 'state' => 'registered', 'source_station_id' => $sourceStationId,
            'source_receipt_hash' => hash('sha256', json_encode($reverseReceipt ? array_reverse($offline, true) : $offline, JSON_THROW_ON_ERROR)), 'verified_at' => now(),
            'attempted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $f['receipt_hash'] = DB::table('charger_source_registrations')->where('id', $f['receipt'])->value('source_receipt_hash');
        app(DirectSourceRegistrationEpoch::class)->reconcile($f['receipt'], $f['receipt_hash'], 'test-registration-review');

        return $f;
    }

    public function test_direct_fleet_lists_only_current_owned_inventory_without_source_reads_or_mapping(): void
    {
        $first = $this->registeredFixture('1.6');
        $second = $this->registeredFixture('2.0.1', sourceStationId: 43);
        $simulator = $this->fixture('1.6');
        Http::fake();
        DB::table('charger_source_registrations')->where('id', $second['receipt'])->update(['state' => 'prepared']);
        $path = '/api/charging-operations/registered-chargers';
        $this->actingAs($first['owner'])->getJson($path)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('scope', 'direct_charger_fleet')
            ->assertJsonPath('evidence', 'INVENTORY_ONLY')
            ->assertJsonPath('chargers.total', 1)
            ->assertJsonPath('chargers.data.0.charger_id', $first['charger']->id)
            ->assertJsonPath('chargers.data.0.state', 'not_inspected')
            ->assertJsonPath('physical_availability_verified', false)
            ->assertJsonPath('remote_control_authorized', false)
            ->assertJsonPath('billing_authority', false)
            ->assertJsonMissingPath('chargers.data.0.identifier')
            ->assertJsonMissingPath('chargers.data.0.source_station_id')
            ->assertJsonMissingPath('chargers.data.0.registration_id');
        $this->getJson($path.'?station_id='.$second['station']->id)->assertNotFound();
        $this->actingAs($second['owner'])->getJson($path)->assertOk()
            ->assertJsonPath('chargers.data.0.state', 'not_inspected')
            ->assertJsonPath('chargers.data.0.protocol', '2.0.1');
        $this->actingAs($simulator['owner'])->getJson($path)->assertOk()->assertJsonPath('chargers.total', 0);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->getJson($path)->assertOk()->assertJsonPath('chargers.total', 2);
        $first['station']->update(['vendor_id' => $second['owner']->id]);
        $this->getJson($path)->assertOk()->assertJsonPath('chargers.total', 1);
        $this->actingAs($first['owner'])->getJson($path)->assertOk()->assertJsonPath('chargers.total', 0);
        $this->actingAs(User::factory()->create())->getJson($path)->assertForbidden();
        Http::assertNothingSent();
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_direct_fleet_filters_local_registration_workflow_before_pagination_without_source_authority(): void
    {
        $first = $this->registeredFixture('1.6');
        $second = $this->registeredFixture('2.0.1', sourceStationId: 43);
        Http::fake();
        DB::table('charger_source_registrations')->where('id', $second['receipt'])->update(['state' => 'requires_inspection']);
        $unprepared = VendorCharger::create(['company_id' => $first['company']->id,
            'site_id' => $first['charger']->site_id, 'asset_reference' => 'NOT-PREPARED',
            'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'direct_unverified',
            'ocpp_protocol' => '2.0.1']);
        $path = '/api/charging-operations/registered-chargers';
        $this->actingAs($first['owner'])->getJson($path.'?registration_state=requires_inspection')
            ->assertOk()->assertJsonPath('chargers.total', 0);
        $this->getJson($path.'?registration_state=not_prepared')->assertOk()
            ->assertJsonPath('chargers.total', 1)->assertJsonPath('chargers.data.0.charger_id', $unprepared->id)
            ->assertJsonPath('chargers.data.0.local_registration_state', 'not_prepared');
        $this->getJson($path.'?registration_state=registered')->assertOk()
            ->assertJsonPath('chargers.total', 1)->assertJsonPath('chargers.data.0.charger_id', $first['charger']->id)
            ->assertJsonPath('chargers.data.0.local_registration_state', 'registered')
            ->assertJsonPath('chargers.data.0.state', 'not_inspected');
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson($path.'?registration_state=requires_inspection')->assertOk()
            ->assertJsonPath('chargers.total', 1)->assertJsonPath('chargers.data.0.charger_id', $second['charger']->id)
            ->assertJsonPath('chargers.data.0.local_registration_state', 'requires_inspection')
            ->assertJsonMissingPath('chargers.data.0.registration_id')
            ->assertJsonMissingPath('chargers.data.0.source_receipt_hash')
            ->assertJsonPath('physical_availability_verified', false)
            ->assertJsonPath('remote_control_authorized', false);
        $this->getJson($path.'?registration_state=online')->assertUnprocessable();
        Http::assertNothingSent();
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_direct_fleet_paginates_before_projection_and_denies_stale_captured_bearer(): void
    {
        $f = $this->registeredFixture('1.6');
        Http::fake();
        for ($i = 1; $i <= 25; $i++) {
            VendorCharger::create(['company_id' => $f['company']->id,
                'site_id' => $f['charger']->site_id, 'asset_reference' => 'PAGE-'.$i,
                'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'direct_unverified',
                'ocpp_protocol' => '2.0.1']);
        }
        $path = '/api/charging-operations/registered-chargers';
        $this->actingAs($f['owner'])->getJson($path)->assertOk()->assertJsonPath('chargers.total', 26)
            ->assertJsonPath('chargers.last_page', 2)->assertJsonCount(25, 'chargers.data');
        $this->getJson($path.'?page=2')->assertOk()->assertJsonCount(1, 'chargers.data');
        $this->getJson($path.'?page=0')->assertUnprocessable();
        $token = $f['owner']->createToken('direct-fleet', ['*'], now()->addHour())->accessToken;
        $snapshot = $f['owner']->fresh()->withAccessToken($token);
        $request = Request::create($path);
        $request->setUserResolver(fn () => $snapshot);
        $token->delete();
        try {
            app(RegisteredChargerFleetController::class)($request);
            $this->fail('Revoked bearer must not receive a private fleet list.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        Http::assertNothingSent();
    }

    public function test_direct_connector_review_routes_reject_overflowing_identifiers_without_source_reads(): void
    {
        $f = $this->registeredFixture('2.0.1');
        $this->actingAs($f['owner']);
        $company = $f['company']->id;
        $charger = $f['charger']->id;
        foreach ([str_repeat('9', 19), '-1', 'not-an-id'] as $invalid) {
            foreach ([
                '/api/vendor-ops/companies/'.$invalid.'/chargers/'.$charger.'/direct-connector-reviews',
                '/api/vendor-ops/companies/'.$company.'/chargers/'.$invalid.'/direct-connector-reviews',
            ] as $path) {
                $this->getJson($path)->assertNotFound();
                $this->postJson($path, [])->assertNotFound();
            }
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('direct_connector_review_receipts', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public static function directReviewProtocols(): array
    {
        return [['1.6'], ['2.0.1']];
    }

    #[DataProvider('directReviewProtocols')]
    public function test_owner_reviews_exact_direct_connector_without_admitting_charging(string $protocol): void
    {
        $f = $this->registeredFixture($protocol);
        $connectors = VendorConnector::where('charger_id', $f['charger']->id)->orderBy('id')->get();
        $path = str_replace('/live-connectors', '/direct-connector-reviews', $f['url']);
        $body = ['connector_id' => $connectors[0]->id, 'source_evse_number' => $protocol === '1.6' ? 0 : 1,
            'source_connector_number' => 1];
        $this->source($f);
        $this->actingAs($f['owner'])->getJson($path)->assertOk()->assertJsonPath('total', 0);
        Http::assertNothingSent();
        $first = $this->postJson($path, $body)->assertCreated()
            ->assertJsonPath('evidence', 'DIRECT_CONNECTOR_REVIEW_ONLY')
            ->assertJsonPath('current_registration_matches', true)
            ->assertJsonPath('review_state', 'current')
            ->assertJsonPath('charging_mapping_created', false)
            ->assertJsonPath('physical_availability_verified', false)
            ->assertJsonPath('remote_control_authorized', false)->json('id');
        $this->postJson($path, $body)->assertOk()->assertJsonPath('id', $first);
        $this->assertDatabaseHas('direct_connector_review_receipts', [
            'id' => $first, 'source_connector_database_id' => 7, 'source_event_id' => 11,
        ]);
        $this->getJson($f['url'])->assertOk()->assertJsonMissingPath('connectors.0.source_connector_database_id')
            ->assertJsonMissingPath('connectors.0.source_event_id');
        $this->source($f, 'replacement_source_connector');
        $this->postJson($path, $body)->assertConflict();
        $this->source($f, 'regressed_source_event_id');
        $this->postJson($path, $body)->assertConflict();
        $this->source($f);
        $this->postJson($path, array_replace($body, ['source_connector_number' => 2]))->assertConflict();
        $this->postJson($path, array_replace($body, ['connector_id' => $connectors[1]->id]))->assertConflict();
        $this->postJson($path, array_replace($body, ['source_connector_number' => 100]))->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonMissingPath('data.0.registration_fingerprint');
        $this->assertDatabaseCount('direct_connector_review_receipts', 1);
        $this->assertDatabaseCount('charging_connector_mappings', 0);
        $this->assertDatabaseCount('charging_evses', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        Http::assertNotSent(fn ($request) => str_contains($request['query'], 'mutation'));
    }

    #[DataProvider('directReviewProtocols')]
    public function test_direct_connector_review_requires_current_owner_recent_evidence_and_registration(string $protocol): void
    {
        $f = $this->registeredFixture($protocol);
        $connector = VendorConnector::where('charger_id', $f['charger']->id)->firstOrFail();
        $path = str_replace('/live-connectors', '/direct-connector-reviews', $f['url']);
        $body = ['connector_id' => $connector->id, 'source_evse_number' => $protocol === '1.6' ? 0 : 1,
            'source_connector_number' => 1];
        $this->source($f);
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->postJson($path, $body)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson($path, $body)->assertNotFound();
        $this->actingAs($f['owner'])->postJson($path, array_replace($body, [
            'source_evse_number' => $protocol === '1.6' ? 1 : 0,
        ]))->assertUnprocessable();
        Http::assertNothingSent();
        $this->source($f, 'stale');
        $this->postJson($path, $body)->assertConflict();
        $this->source($f, 'missing_event');
        $this->postJson($path, $body)->assertConflict();
        $this->source($f, 'receipt_changed_during_read');
        $this->postJson($path, $body)->assertConflict();
        $this->assertDatabaseCount('direct_connector_review_receipts', 0);
        $this->assertDatabaseCount('charging_connector_mappings', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        Http::assertNotSent(fn ($request) => str_contains($request['query'], 'mutation'));
    }

    #[DataProvider('directReviewProtocols')]
    public function test_direct_authority_rotation_rejects_old_epoch_and_invalidates_review_receipt(string $protocol): void
    {
        $f = $this->registeredFixture($protocol);
        $connector = VendorConnector::where('charger_id', $f['charger']->id)->firstOrFail();
        $path = str_replace('/live-connectors', '/direct-connector-reviews', $f['url']);
        $body = ['connector_id' => $connector->id, 'source_evse_number' => $protocol === '1.6' ? 0 : 1,
            'source_connector_number' => 1];
        $this->source($f);
        $this->actingAs($f['owner'])->postJson($path, $body)->assertCreated();
        config(['csms.registered_source_authority_epoch' => 2]);
        $this->source($f);
        $this->getJson($f['url'])->assertConflict();
        Http::assertNothingSent();
        $this->artisan('csms:provision-direct-source-authority', ['--ticket' => 'TEST-ROTATION'])->assertSuccessful();
        $this->getJson($f['url'])->assertConflict();
        $this->getJson($path)->assertConflict();
        $this->postJson($path, $body)->assertConflict();
        Http::assertNothingSent();
        $this->artisan('csms:reconcile-direct-registration', [
            'registration' => (string) $f['receipt'], '--receipt' => str_repeat('a', 64), '--ticket' => 'TEST-WRONG',
        ])->assertFailed();
        $this->assertDatabaseCount('direct_source_registration_epochs', 1);
        $this->artisan('csms:reconcile-direct-registration', [
            'registration' => (string) $f['receipt'], '--receipt' => $f['receipt_hash'], '--ticket' => 'TEST-REVIEW',
        ])->assertSuccessful();
        $this->artisan('csms:reconcile-direct-registration', [
            'registration' => (string) $f['receipt'], '--receipt' => $f['receipt_hash'], '--ticket' => 'TEST-REPLAY',
        ])->assertSuccessful();
        $this->assertDatabaseCount('direct_source_registration_epochs', 2);
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.current_registration_matches', false)
            ->assertJsonPath('data.0.review_state', 'renewal_required');
        $this->postJson($path, $body)->assertConflict();
        $this->source($f, 'replacement_source_connector');
        $this->postJson($path, $body)->assertConflict();
        $this->source($f, 'newer_review_event');
        $renewed = $this->postJson($path, $body)->assertCreated()
            ->assertJsonPath('current_registration_matches', true)->assertJsonPath('review_state', 'current')->json('id');
        $this->postJson($path, $body)->assertOk()->assertJsonPath('id', $renewed);
        $this->getJson($path.'?connector_id='.$connector->id)->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $renewed);
        $this->assertDatabaseHas('direct_connector_review_receipts', ['connector_id' => $connector->id,
            'authority_epoch' => 1, 'source_event_id' => 11]);
        $this->assertDatabaseHas('direct_connector_review_receipts', ['connector_id' => $connector->id,
            'authority_epoch' => 2, 'source_event_id' => 21]);
        config(['csms.registered_source_authority_epoch' => 1]);
        $this->source($f);
        $this->getJson($f['url'])->assertConflict();
        $this->artisan('csms:provision-direct-source-authority', ['--ticket' => 'TEST-ROLLBACK'])->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('direct_source_authority_epochs', 2);
        $this->assertDatabaseCount('direct_connector_review_receipts', 2);
        $this->assertDatabaseCount('charging_connector_mappings', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    #[DataProvider('directReviewProtocols')]
    public function test_registration_epoch_reconciliation_rejects_corrupted_owned_lineage_without_network(string $protocol): void
    {
        $f = $this->registeredFixture($protocol);
        config(['csms.registered_source_authority_epoch' => 2]);
        app(DirectSourceAuthority::class)->provision('test-rotation');
        Http::fake();
        $command = ['registration' => (string) $f['receipt'],
            '--receipt' => $f['receipt_hash'], '--ticket' => 'TEST-RECONCILIATION'];
        $this->actingAs($f['owner'])->getJson($f['url'])->assertConflict();

        $f['charger']->update(['model' => 'Unreviewed model']);
        $this->artisan('csms:reconcile-direct-registration', $command)->assertFailed();
        $f['charger']->update(['model' => 'Fixture']);

        $originalOwner = $f['station']->vendor_id;
        $f['station']->update(['vendor_id' => User::factory()->create(['role' => 'vendor'])->id]);
        $this->artisan('csms:reconcile-direct-registration', $command)->assertFailed();
        $f['station']->update(['vendor_id' => $originalOwner]);

        $forged = str_repeat('a', 64);
        DB::table('charger_source_registrations')->where('id', $f['receipt'])
            ->update(['source_receipt_hash' => $forged]);
        $this->artisan('csms:reconcile-direct-registration', array_replace($command, ['--receipt' => $forged]))->assertFailed();
        DB::table('charger_source_registrations')->where('id', $f['receipt'])
            ->update(['source_receipt_hash' => $f['receipt_hash']]);

        // A valid digest for the same offline values in another order is
        // still not the immutable original receipt once reconciled.
        $binding = DB::table('csms_bindings')->where('vendor_charger_id', $f['charger']->id)->first();
        $replacement = hash('sha256', json_encode([
            'chargePointModel' => $f['charger']->model,
            'chargePointVendor' => $f['charger']->manufacturer,
            'isOnline' => false, 'protocol' => 'ocpp'.$protocol,
            'ocppConnectionName' => $binding->identifier, 'tenantId' => 1, 'id' => 42,
        ], JSON_THROW_ON_ERROR));
        DB::table('charger_source_registrations')->where('id', $f['receipt'])
            ->update(['source_receipt_hash' => $replacement]);
        $this->artisan('csms:reconcile-direct-registration', array_replace($command, ['--receipt' => $replacement]))->assertFailed();
        DB::table('charger_source_registrations')->where('id', $f['receipt'])
            ->update(['source_receipt_hash' => $f['receipt_hash']]);
        $this->assertDatabaseCount('direct_source_registration_epochs', 1);
        $this->artisan('csms:reconcile-direct-registration', $command)->assertSuccessful();
        $this->assertDatabaseCount('direct_source_registration_epochs', 2);
        Http::assertNothingSent();
        $this->assertDatabaseCount('charging_connector_mappings', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    #[DataProvider('directReviewProtocols')]
    public function test_direct_live_review_coverage_requires_every_owned_current_identity(string $protocol): void
    {
        $f = $this->registeredFixture($protocol);
        $connectors = VendorConnector::where('charger_id', $f['charger']->id)->orderBy('id')->get();
        $path = str_replace('/live-connectors', '/direct-connector-reviews', $f['url']);
        $this->source($f);
        $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
            ->assertJsonPath('review_coverage.state', 'requires_review')
            ->assertJsonPath('review_coverage.current_review_count', 0);
        foreach ($connectors as $i => $connector) {
            $this->postJson($path, ['connector_id' => $connector->id,
                'source_evse_number' => $protocol === '1.6' ? 0 : 1,
                'source_connector_number' => $i + 1])->assertCreated();
            $this->getJson($f['url'])->assertOk()
                ->assertJsonPath('review_coverage.current_review_count', $i + 1)
                ->assertJsonPath('review_coverage.state', $i === 0 ? 'requires_review' : 'all_identities_reviewed')
                ->assertJsonPath('review_coverage.evidence', 'DIRECT_CONNECTOR_REVIEW_COVERAGE_ONLY')
                ->assertJsonPath('review_coverage.charging_mapping_created', false)
                ->assertJsonPath('review_coverage.physical_availability_verified', false)
                ->assertJsonPath('review_coverage.remote_control_authorized', false)
                ->assertJsonPath('local_mapping_verified', false);
        }
        foreach (['missing_event', 'replacement_source_connector', 'regressed_source_event_id', 'stale'] as $case) {
            $this->source($f, $case);
            $this->getJson($f['url'])->assertOk()->assertJsonPath('review_coverage.state', 'requires_review');
        }
        $this->source($f);
        VendorConnector::create(['charger_id' => $f['charger']->id,
            'connector_number' => 3, 'connector_type' => 'CCS2', 'max_power_kw' => 50]);
        $this->getJson($f['url'])->assertOk()->assertJsonPath('review_coverage.inventory_count', 3)
            ->assertJsonPath('review_coverage.state', 'requires_review');
        $this->assertDatabaseCount('direct_connector_review_receipts', 2);
        $this->assertDatabaseCount('charging_connector_mappings', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        Http::assertNotSent(fn ($request) => str_contains($request['query'], 'mutation'));
    }

    #[DataProvider('directReviewProtocols')]
    public function test_direct_review_rejects_changed_local_inventory_before_and_after_source_review(string $protocol): void
    {
        $f = $this->registeredFixture($protocol);
        $connectors = VendorConnector::where('charger_id', $f['charger']->id)->orderBy('id')->get();
        $path = str_replace('/live-connectors', '/direct-connector-reviews', $f['url']);
        $body = ['connector_id' => $connectors[0]->id, 'source_evse_number' => $protocol === '1.6' ? 0 : 1,
            'source_connector_number' => 1];
        $this->source($f, 'local_connector_restored_during_read');
        $this->actingAs($f['owner'])->postJson($path, $body)->assertConflict();
        $this->assertDatabaseCount('direct_connector_review_receipts', 0);
        $this->source($f, 'local_connector_changed_during_read');
        $this->postJson($path, $body)->assertConflict();
        $this->assertDatabaseCount('direct_connector_review_receipts', 0);
        $connectors[0]->fresh()->update(['max_power_kw' => 50]);
        $this->source($f);
        $this->postJson($path, $body)->assertCreated();
        $this->postJson($path, array_replace($body, ['connector_id' => $connectors[1]->id,
            'source_connector_number' => 2]))->assertCreated();
        $this->getJson($f['url'])->assertOk()
            ->assertJsonPath('review_coverage.state', 'all_identities_reviewed')
            ->assertJsonMissingPath('internal_registration_fingerprint');
        $connectors[0]->fresh()->update(['max_power_kw' => 75]);
        $this->getJson($path.'?connector_id='.$connectors[0]->id)->assertOk()
            ->assertJsonPath('data.0.current_registration_matches', false)
            ->assertJsonPath('data.0.review_state', 'inventory_changed')
            ->assertJsonMissingPath('data.0.connector_fingerprint');
        $this->getJson($f['url'])->assertOk()->assertJsonPath('review_coverage.state', 'requires_review');
        $this->postJson($path, $body)->assertConflict();
        $connectors[0]->fresh()->update(['max_power_kw' => 50]);
        $this->getJson($f['url'])->assertOk()->assertJsonPath('review_coverage.state', 'requires_review');
        $this->postJson($path, $body)->assertConflict();
        $this->assertDatabaseCount('direct_connector_review_receipts', 2);
        $this->assertDatabaseCount('charging_connector_mappings', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    #[DataProvider('directReviewProtocols')]
    public function test_operator_reconciliation_accepts_original_receipt_with_reordered_json_fields(string $protocol): void
    {
        $f = $this->registeredFixture($protocol, true);
        $digest = $f['receipt_hash'];
        config(['csms.registered_source_authority_epoch' => 2]);
        app(DirectSourceAuthority::class)->provision('test-reordered-receipt');
        $this->source($f);
        $this->actingAs($f['owner'])->getJson($f['url'])->assertConflict();
        Http::assertNothingSent();
        $this->artisan('csms:reconcile-direct-registration', [
            'registration' => (string) $f['receipt'], '--receipt' => $digest,
            '--ticket' => 'TEST-REORDERED-RECEIPT',
        ])->assertSuccessful();
        $this->getJson($f['url'])->assertOk()
            ->assertJsonPath('evidence', 'REGISTERED_DIRECT_SOURCE')
            ->assertJsonPath('physical_availability_verified', false)
            ->assertJsonPath('remote_control_authorized', false);
        $this->assertDatabaseCount('direct_source_registration_epochs', 2);
        $this->assertDatabaseCount('charging_connector_mappings', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public static function directSourceCases(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['healthy', 'disabled', 'plaintext', 'unregistered', 'wrong_station',
                'changed_generation', 'receipt_changed_during_read', 'missing_event', 'foreign_owner',
                'wrong_tenant', 'wrong_connection', 'connection_changed_during_read', 'corrupt_receipt',
                'authority_epoch_changed_during_read'] as $case) {
                $cases[] = [$protocol, $case];
            }
        }

        return $cases;
    }

    #[DataProvider('directSourceCases')]
    public function test_registered_direct_source_inspection_is_scoped_tls_read_only_and_never_a_mapping(string $protocol, string $case): void
    {
        $f = $this->registeredFixture($protocol);
        if ($case === 'disabled') {
            config(['csms.registered_live_monitoring_enabled' => false]);
        } elseif ($case === 'plaintext') {
            config(['csms.graphql_url' => 'http://127.0.0.1:8095/v1/graphql']);
        } elseif ($case === 'unregistered') {
            DB::table('charger_source_registrations')->where('id', $f['receipt'])->update(['state' => 'prepared']);
        } elseif ($case === 'wrong_station') {
            DB::table('charger_source_registrations')->where('id', $f['receipt'])->update(['source_station_id' => 43]);
        } elseif ($case === 'corrupt_receipt') {
            DB::table('charger_source_registrations')->where('id', $f['receipt'])->update(['source_receipt_hash' => str_repeat('a', 64)]);
        } elseif ($case === 'changed_generation') {
            config(['csms.graphql_url' => 'https://replacement.test/graphql']);
        }
        $this->source($f, $case);
        $actor = $case === 'foreign_owner' ? User::factory()->create(['role' => 'vendor']) : $f['owner'];
        $response = $this->actingAs($actor)->getJson($f['url']);
        if ($case === 'healthy' || $case === 'missing_event') {
            $response->assertOk()->assertJsonPath('evidence', 'REGISTERED_DIRECT_SOURCE')
                ->assertJsonPath('source_topology_complete', $case === 'healthy')
                ->assertJsonPath('source_topology_matches_local', false)->assertJsonPath('local_mapping_verified', false)
                ->assertJsonPath('connectors.0.mapping_id', null)->assertJsonPath('connectors.0.operator_maintenance_blocked', null)
                ->assertJsonPath('connectors.0.state', $case === 'healthy' ? 'recent' : 'unknown')
                ->assertJsonPath('connectors.0.reported_status', $case === 'healthy' ? 'Available' : null)
                ->assertJsonPath('physical_availability_verified', false)
                ->assertJsonPath('remote_control_authorized', false)->assertJsonPath('commands_sent', false);
            Http::assertSentCount(3);
        } else {
            $response->assertStatus(match ($case) {
                'disabled', 'plaintext', 'authority_epoch_changed_during_read' => 503, 'foreign_owner' => 404, default => 409,
            });
            if (in_array($case, ['receipt_changed_during_read', 'wrong_tenant', 'wrong_connection', 'connection_changed_during_read',
                'authority_epoch_changed_during_read'], true) === false) {
                Http::assertNothingSent();
            }
        }
        Http::assertNotSent(fn ($request) => str_contains($request['query'], 'mutation'));
        $this->assertDatabaseCount('charging_connector_mappings', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    private function source(array $fixture, string $case = 'healthy', string $endpoint = 'https://source.test/graphql'): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $stationReads = 0;
        // A source event ID identifies an immutable observation across reads.
        $eventTime = now()->toImmutable();
        Http::fake(function ($request) use ($fixture, $case, $endpoint, $eventTime, &$stationReads) {
            $this->assertSame($endpoint, $request->url());
            $this->assertSame(str_repeat('x', 64), $request->header('x-hasura-admin-secret')[0] ?? null);
            if (str_contains($request['query'], 'ChargingStations')) {
                $stationReads++;
                $row = [
                    'id' => $case === 'overflow_station' ? 2147483648 : 42, 'protocol' => $fixture['protocol'],
                    'tenantId' => $case === 'wrong_tenant' ? 2 : 1,
                    'ocppConnectionName' => $case === 'wrong_connection' ||
                        ($case === 'connection_changed_during_read' && $stationReads === 2)
                        ? 'FOREIGN-CONNECTION' : $request['variables']['name'],
                    'isOnline' => $case !== 'offline',
                    'chargePointVendor' => 'Synthetic', 'chargePointModel' => 'Fixture',
                    'firmwareVersion' => 'sim-fw',
                    'latestOcppMessageTimestamp' => $case === 'stale'
                        ? now()->subMinutes(10)->toISOString()
                        : ($case === 'events_ahead_of_heartbeat' ? $eventTime->subMinutes(2)->toISOString() : now()->toISOString()),
                ];
                if ($case === 'missing_tenant') {
                    unset($row['tenantId']);
                }
                if ($case === 'string_tenant') {
                    $row['tenantId'] = '1';
                }
                if ($case === 'missing_connection') {
                    unset($row['ocppConnectionName']);
                }
                if ($stationReads === 2 && $case === 'tenant_changed_during_read') {
                    $row['tenantId'] = 2;
                }
                if ($stationReads === 2 && $case === 'firmware_changed') {
                    $row['firmwareVersion'] = 'unreviewed-fw';
                }
                if ($stationReads === 2 && $case === 'disconnected') {
                    $row['isOnline'] = false;
                }
                if ($case === 'ambiguous_source') {
                    return Http::response(['data' => ['ChargingStations' => [$row, $row]]]);
                }
                if ($stationReads === 2 && $case === 'source_identity_disappeared') {
                    return Http::response(['data' => ['ChargingStations' => []]]);
                }
                if ($case === 'malformed_source_id') {
                    $row['id'] = '42';
                }
                if ($case === 'source_endpoint_changed') {
                    config(['csms.graphql_url' => 'https://replacement.test/graphql']);
                }

                return Http::response(['data' => ['ChargingStations' => [$row]]]);
            }
            if ($case === 'authority_epoch_changed_during_read') {
                config(['csms.registered_source_authority_epoch' => 2]);
                app(DirectSourceAuthority::class)->provision('test-rotation-during-read');
            }
            if ($case === 'receipt_changed_during_read') {
                DB::table('charger_source_registrations')->where('id', $fixture['receipt'])
                    ->update(['source_receipt_hash' => hash('sha256', 'changed-receipt')]);
            }
            if ($case === 'source_secret_changed') {
                config(['csms.graphql_secret' => str_repeat('r', 64)]);
            }
            if ($case === 'bearer_revoked_during_read') {
                $fixture['owner']->tokens()->delete();
            }
            if ($case === 'revoke_during_read') {
                DB::table('users')->where('id', $fixture['owner']->id)->increment('auth_epoch');
            }
            if (in_array($case, ['local_connector_changed_during_read', 'local_connector_restored_during_read'], true)) {
                $connector = VendorConnector::where('charger_id', $fixture['charger']->id)->orderBy('id')->firstOrFail();
                $connector->update(['max_power_kw' => 75]);
                if ($case === 'local_connector_restored_during_read') {
                    $connector->update(['max_power_kw' => 50]);
                }
            }
            if ($case === 'model_changed_during_read') {
                DB::table('vendor_chargers')->where('id', $fixture['charger']->id)
                    ->update(['model' => 'Unexpected changed model']);
            }
            if ($case === 'mapping_changed_during_read') {
                $first = DB::table('charging_connector_mappings')
                    ->where('station_id', $fixture['station']->id)->min('id');
                DB::table('charging_connector_mappings')->where('id', $first)
                    ->update(['source_target_key' => str_repeat('e', 64)]);
            }
            $events = [
                [
                    'id' => 12, 'connectorDatabaseId' => 8,
                    'evseId' => $fixture['protocol'] === '1.6' ? 0 : 1,
                    'connectorId' => 2, 'connectorStatus' => $fixture['protocol'] === '1.6' ? 'Charging' : 'Occupied',
                    'errorCode' => null, 'timestamp' => $eventTime->subSeconds(30)->toISOString(),
                ],
                [
                    'id' => 11, 'connectorDatabaseId' => 7,
                    'evseId' => $fixture['protocol'] === '1.6' ? 0 : 1,
                    'connectorId' => 1, 'connectorStatus' => 'Available',
                    'errorCode' => 'NoError', 'timestamp' => $eventTime->subMinute()->toISOString(),
                ],
            ];
            if ($case === 'overflow_event') {
                $events[0]['id'] = 2147483648;
            }
            if ($case === 'overflow_connector') {
                $events[1]['connectorDatabaseId'] = 2147483648;
            }
            if ($case === 'evse_null') {
                $events[1]['evseId'] = null;
            }
            if ($case === 'evse_missing') {
                unset($events[1]['evseId']);
            }
            if ($case === 'evse_string') {
                $events[1]['evseId'] = (string) $events[1]['evseId'];
            }
            if ($case === 'evse_wrong_protocol') {
                $events[1]['evseId'] = $fixture['protocol'] === '1.6' ? 1 : 0;
            }
            if ($case === 'evse_negative') {
                $events[1]['evseId'] = -1;
            }
            if ($case === 'unknown_connector') {
                $events[0]['connectorDatabaseId'] = 999;
            }
            if ($case === 'wrong_target') {
                $events[0]['connectorId'] = 3;
            }
            if ($case === 'duplicate_target') {
                $events[0]['connectorId'] = 1;
            }
            if ($case === 'clock_regressed') {
                $events[] = [
                    'id' => 10, 'connectorDatabaseId' => 7,
                    'evseId' => $fixture['protocol'] === '1.6' ? 0 : 1,
                    'connectorId' => 1, 'connectorStatus' => 'Available',
                    'errorCode' => 'NoError',
                    'timestamp' => now()->subSeconds(10)->toISOString(),
                ];
            }
            if ($case === 'contradictory_same_timestamp') {
                $events[] = [
                    'id' => 10, 'connectorDatabaseId' => 7,
                    'evseId' => $fixture['protocol'] === '1.6' ? 0 : 1,
                    'connectorId' => 1, 'connectorStatus' => 'Faulted',
                    'errorCode' => 'GroundFailure',
                    'timestamp' => $events[1]['timestamp'],
                ];
            }
            if (in_array($case, ['deep_clock_regressed', 'deep_clock_contradiction', 'deep_history_valid'], true)) {
                // An older pair must be validated even though both times
                // precede the latest status of connector 1. Interleave
                // connector 2 to ensure the chronology is target-specific.
                $older = now()->subMinutes(3);
                $events[] = array_replace($events[1], [
                    'id' => 10, 'timestamp' => $older->toISOString(),
                ]);
                $events[] = array_replace($events[0], [
                    'id' => 9, 'timestamp' => now()->subMinutes(2)->toISOString(),
                ]);
                $events[] = array_replace($events[1], [
                    'id' => 8,
                    'timestamp' => match ($case) {
                        'deep_clock_regressed' => $older->copy()->addSecond()->toISOString(),
                        'deep_clock_contradiction' => $older->toISOString(),
                        default => $older->copy()->subSecond()->toISOString(),
                    },
                    'connectorStatus' => $case === 'deep_clock_contradiction' ? 'Faulted' : 'Available',
                    'errorCode' => $case === 'deep_clock_contradiction' ? 'GroundFailure' : 'NoError',
                ]);
            }
            if ($case === 'wrong_protocol_status') {
                $events[0]['connectorStatus'] = $fixture['protocol'] === '1.6' ? 'Occupied' : 'Charging';
            }
            if ($case === 'invalid_status') {
                $events[1]['connectorStatus'] = 'DISPATCH_AUTHORIZED';
            }
            if ($case === 'missing_ocpp16_error') {
                $events[1]['errorCode'] = null;
            }
            if ($case === 'fault_code') {
                $events[1]['errorCode'] = 'GroundFailure';
            }
            if ($case === 'source_stale_event') {
                $events[0]['timestamp'] = now()->subMinutes(12)->toISOString();
                $events[1]['timestamp'] = now()->subMinutes(13)->toISOString();
            }
            if ($case === 'future_status') {
                $events[1]['timestamp'] = now()->addMinutes(10)->toISOString();
            }
            if ($case === 'relative_status') {
                $events[1]['timestamp'] = 'now';
            }
            if ($case === 'source_error') {
                return Http::response(['errors' => [['message' => 'PRIVATE_SOURCE_ERROR']]]);
            }
            if ($case === 'events_unavailable') {
                return Http::response(['data' => ['Connectors' => [], 'StatusNotifications' => null]]);
            }

            if ($case === 'full_history' || $case === 'overflow_history') {
                // A legitimate full 1,000-row response exceeds the 64 KiB
                // authorization-receipt budget; it is not an unavailable source.
                $events = [];
                $count = $case === 'overflow_history' ? 1001 : 1000;
                for ($index = 0; $index < $count; $index++) {
                    $second = $index % 2 === 0;
                    $events[] = [
                        'id' => 2000 - $index,
                        'connectorDatabaseId' => $second ? 8 : 7,
                        'evseId' => $fixture['protocol'] === '1.6' ? 0 : 1,
                        'connectorId' => $second ? 2 : 1,
                        'connectorStatus' => $second ? ($fixture['protocol'] === '1.6' ? 'Charging' : 'Occupied') : 'Available',
                        'errorCode' => 'NoError',
                        'timestamp' => $eventTime->subSeconds($index + 1)->toISOString(),
                    ];
                }
            }
            if ($case === 'numeric_key_history') {
                return Http::response(['data' => ['Connectors' => [['id' => 7], ['id' => 8]],
                    'StatusNotifications' => (object) $events]]);
            }

            if ($case === 'missing_event') {
                array_shift($events);
            }
            if ($case === 'replacement_source_connector') {
                $events[1]['connectorDatabaseId'] = 9;
            }
            if ($case === 'regressed_source_event_id') {
                $events[1]['id'] = 10;
            }
            if ($case === 'newer_review_event') {
                array_unshift($events, array_replace($events[1], [
                    'id' => 21, 'timestamp' => now()->subSeconds(5)->toISOString(),
                ]));
            }

            return Http::response(['data' => [
                'Connectors' => [['id' => match ($case) {
                    'replacement_source_connector' => 9,
                    'overflow_connector' => 2147483648,
                    default => 7,
                }], ['id' => 8]],
                'StatusNotifications' => $events,
            ]]);
        });
    }

    public function test_read_only_live_connector_statuses_are_scoped_and_not_physical_for_both_protocols(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $f = $this->fixture($protocol);
            $this->source($f);
            $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
                ->assertJsonPath('evidence', 'SIMULATED_CSMS_SOURCE')
                ->assertJsonPath('protocol', $protocol)
                ->assertJsonPath('source_topology_matches_local', true)
                ->assertJsonPath('source_identity_rechecked', true)
                ->assertJsonPath('physical_availability_verified', false)
                ->assertJsonPath('remote_control_authorized', false)
                ->assertJsonPath('commands_sent', false)
                ->assertJsonCount(2, 'connectors')
                ->assertJsonPath('connectors.0.source_connector_number', 1)
                ->assertJsonPath('connectors.0.reported_status', 'Available')
                ->assertJsonPath('connectors.0.state', 'recent')
                ->assertJsonPath('connectors.0.physical_available', false)
                ->assertJsonPath('connectors.1.reported_status', $protocol === '1.6' ? 'Charging' : 'Occupied');
            Http::assertSentCount(3);
            $this->assertDatabaseCount('charger_commands', 0);
            $this->assertDatabaseCount('finance_invoices', 0);
            $this->assertDatabaseCount('charging_status_observations', 0);
        }
    }

    #[DataProvider('liveSourceModes')]
    public function test_full_bounded_live_inventory_is_not_limited_to_small_authorization_receipts(string $protocol, bool $direct): void
    {
        $f = $direct ? $this->registeredFixture($protocol) : $this->fixture($protocol);
        $this->source($f, 'full_history');
        $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
            ->assertJsonPath('source_identity_rechecked', true)
            ->assertJsonPath('physical_availability_verified', false)
            ->assertJsonPath('commands_sent', false);
        Http::assertSentCount(3);
        $this->source($f, 'overflow_history');
        $this->getJson($f['url'])->assertConflict();
        $this->source($f, 'numeric_key_history');
        $this->getJson($f['url'])->assertStatus(503);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charging_status_observations', 0);
    }

    public function test_live_connector_projection_requires_protocol_exact_evse_identity(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $f = $this->fixture($protocol);
            foreach (['evse_missing', 'evse_string', 'evse_wrong_protocol', 'evse_negative', 'evse_null'] as $case) {
                $this->source($f, $case);
                $response = $this->actingAs($f['owner'])->getJson($f['url']);
                if ($protocol === '1.6' && $case === 'evse_null') {
                    $response->assertOk()
                        ->assertJsonPath('source_topology_matches_local', true)
                        ->assertJsonPath('connectors.0.source_evse_number', 0)
                        ->assertJsonPath('connectors.0.reported_status', 'Available')
                        ->assertJsonPath('connectors.0.physical_available', false)
                        ->assertJsonPath('commands_sent', false);
                    Http::assertSentCount(3);
                } else {
                    $response->assertConflict()->assertDontSee('remote_control_authorized');
                    Http::assertSentCount(2);
                }
            }
        }
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charging_status_observations', 0);
    }

    public function test_known_local_charging_graphql_compose_host_allows_authenticated_read_only_source(): void
    {
        $f = $this->fixture('2.0.1');
        $endpoint = 'http://charging-graphql:8080/v1/graphql';
        config(['csms.graphql_url' => $endpoint]);
        $this->source($f, endpoint: $endpoint);
        $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
            ->assertJsonPath('source_topology_matches_local', true)
            ->assertJsonPath('connectors.0.state', 'recent')
            ->assertJsonPath('connectors.0.reported_status', 'Available')
            ->assertJsonPath('connectors.0.physical_available', false)
            ->assertJsonPath('remote_control_authorized', false)
            ->assertJsonPath('commands_sent', false);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request->url() === $endpoint
            && ($request->header('x-hasura-admin-secret')[0] ?? null) === str_repeat('x', 64));
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_ocpp201_charging_status_from_old_protocol_is_not_a_valid_source_receipt(): void
    {
        $f = $this->fixture('2.0.1');
        $this->source($f, 'wrong_protocol_status');
        $this->actingAs($f['owner'])->getJson($f['url'])->assertConflict()
            ->assertDontSee('remote_control_authorized');
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_ocpp16_available_without_noerror_is_unknown_not_recent_or_physical(): void
    {
        $f = $this->fixture('1.6');
        $this->source($f, 'missing_ocpp16_error');
        $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
            ->assertJsonPath('source_topology_matches_local', true)
            ->assertJsonPath('connectors.0.state', 'unknown')
            ->assertJsonPath('connectors.0.reported_status', null)
            ->assertJsonPath('connectors.0.physical_available', false)
            ->assertJsonPath('remote_control_authorized', false)
            ->assertJsonPath('commands_sent', false);
        Http::assertSentCount(3);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_operator_maintenance_block_never_reinterprets_a_recent_source_as_physical_availability(): void
    {
        $f = $this->fixture('2.0.1');
        DB::table('vendor_connectors')->where('charger_id', $f['charger']->id)
            ->where('connector_number', 1)->update(['maintenance_blocked' => true]);
        $this->source($f);
        $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
            ->assertJsonPath('source_topology_matches_local', true)
            ->assertJsonPath('connectors.0.state', 'recent')
            ->assertJsonPath('connectors.0.reported_status', 'Available')
            ->assertJsonPath('connectors.0.operator_maintenance_blocked', true)
            ->assertJsonPath('connectors.0.physical_available', false)
            ->assertJsonPath('connectors.0.remote_control_authorized', false)
            ->assertJsonPath('commands_sent', false);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public function test_fault_code_overrides_healthy_report_for_both_protocols(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $f = $this->fixture($protocol);
            $this->source($f, 'fault_code');
            $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
                ->assertJsonPath('connectors.0.state', 'recent')
                ->assertJsonPath('connectors.0.reported_status', 'Faulted')
                ->assertJsonPath('connectors.0.error_code', 'GroundFailure')
                ->assertJsonPath('connectors.0.physical_available', false)
                ->assertJsonPath('commands_sent', false);
            $this->assertDatabaseCount('charger_commands', 0);
        }
    }

    public function test_offline_stale_or_unmatched_source_never_promotes_connector_availability(): void
    {
        foreach (['offline', 'stale', 'disconnected', 'wrong_target', 'source_stale_event'] as $state) {
            $f = $this->fixture();
            $this->source($f, $state);
            $result = $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
                ->assertJsonPath('physical_availability_verified', false)
                ->assertJsonPath('commands_sent', false);
            if (in_array($state, ['offline', 'stale', 'disconnected'], true)) {
                $this->assertFalse($result->json('source_online'));
            }
            foreach ($result->json('connectors') as $connector) {
                $this->assertNotSame('recent', $connector['state']);
                $this->assertNull($connector['reported_status']);
                $this->assertFalse($connector['remote_control_authorized']);
            }
            $this->assertDatabaseCount('charger_commands', 0);
        }
    }

    public function test_tampered_id_event_order_status_or_station_identity_fail_closed_without_leaking_source(): void
    {
        foreach (['unknown_connector', 'duplicate_target', 'clock_regressed',
            'invalid_status', 'wrong_protocol_status', 'firmware_changed', 'revoke_during_read',
            'model_changed_during_read', 'contradictory_same_timestamp',
            'mapping_changed_during_read', 'ambiguous_source',
            'source_identity_disappeared', 'malformed_source_id',
            'future_status', 'relative_status', 'source_error',
            'events_unavailable'] as $state) {
            $f = $this->fixture();
            $this->source($f, $state);
            $response = $this->actingAs($f['owner'])->getJson($f['url']);
            $this->assertContains($response->status(), [403, 409, 503]);
            $response->assertDontSee(str_repeat('x', 64));
            $response->assertDontSee('PRIVATE_SOURCE_ERROR');
            $this->assertDatabaseCount('charger_commands', 0);
            $this->assertDatabaseCount('finance_invoices', 0);
        }
    }

    public function test_all_retained_connector_status_pairs_require_consistent_chronology_for_both_protocols(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $f = $this->fixture($protocol);
            foreach (['deep_clock_regressed', 'deep_clock_contradiction'] as $case) {
                $this->source($f, $case);
                $this->actingAs($f['owner'])->getJson($f['url'])->assertConflict()
                    ->assertDontSee('remote_control_authorized');
            }
            $this->source($f, 'deep_history_valid');
            $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
                ->assertJsonPath('source_topology_matches_local', true)
                ->assertJsonPath('connectors.0.state', 'recent')
                ->assertJsonPath('connectors.0.reported_status', 'Available')
                ->assertJsonPath('connectors.1.reported_status', $protocol === '1.6' ? 'Charging' : 'Occupied')
                ->assertJsonPath('physical_availability_verified', false)
                ->assertJsonPath('commands_sent', false);
            $this->assertDatabaseCount('charging_status_observations', 0);
            $this->assertDatabaseCount('charger_commands', 0);
            $this->assertDatabaseCount('finance_invoices', 0);
        }
    }

    public static function liveSourceModes(): array
    {
        return [['1.6', false], ['2.0.1', false], ['1.6', true], ['2.0.1', true]];
    }

    #[DataProvider('liveSourceModes')]
    public function test_simulator_and_registered_source_require_exact_station_tenant_and_connection_on_every_read(string $protocol, bool $direct): void
    {
        $f = $direct ? $this->registeredFixture($protocol) : $this->fixture($protocol);
        foreach ([
            'wrong_tenant' => 1, 'string_tenant' => 1, 'missing_tenant' => 1,
            'wrong_connection' => 1, 'missing_connection' => 1,
            'connection_changed_during_read' => 3, 'tenant_changed_during_read' => 3,
        ] as $case => $count) {
            $this->source($f, $case);
            $this->actingAs($f['owner'])->getJson($f['url'])->assertConflict()
                ->assertJsonMissingPath('connectors')->assertJsonMissingPath('source_online')
                ->assertDontSee('FOREIGN-CONNECTION');
            Http::assertSentCount($count);
            Http::assertNotSent(fn ($request) => str_contains($request['query'], 'mutation'));
        }
        $this->source($f);
        $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
            ->assertJsonPath('source_identity_rechecked', true)
            ->assertJsonPath('physical_availability_verified', false)
            ->assertJsonPath('commands_sent', false);
        Http::assertSentCount(3);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[DataProvider('liveSourceModes')]
    public function test_live_health_requires_bounded_ids_and_heartbeat_covering_observations(string $protocol, bool $direct): void
    {
        $f = $direct ? $this->registeredFixture($protocol) : $this->fixture($protocol);
        foreach (['overflow_station' => 1, 'overflow_connector' => 2, 'overflow_event' => 2] as $case => $reads) {
            $this->source($f, $case);
            $this->actingAs($f['owner'])->getJson($f['url'])->assertConflict()
                ->assertJsonMissingPath('connectors');
            Http::assertSentCount($reads);
        }
        $this->source($f, 'events_ahead_of_heartbeat');
        $this->actingAs($f['owner'])->getJson($f['url'])->assertOk()
            ->assertJsonPath('source_online', true)
            ->assertJsonPath('connectors.0.state', 'stale')
            ->assertJsonPath('connectors.0.reported_status', null)
            ->assertJsonPath('connectors.1.state', 'stale')
            ->assertJsonPath('connectors.1.reported_status', null)
            ->assertJsonPath('physical_availability_verified', false)
            ->assertJsonPath('remote_control_authorized', false);
        $this->source($f);
        $this->getJson($f['url'])->assertOk()
            ->assertJsonPath('connectors.0.state', 'recent')
            ->assertJsonPath('connectors.0.reported_status', 'Available')
            ->assertJsonPath('physical_availability_verified', false);
        Http::assertNotSent(fn ($request) => str_contains($request['query'], 'mutation'));
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_live_connector_inspection_cannot_mix_source_authorities(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $fixture = $this->fixture($protocol);
            foreach (['source_endpoint_changed' => 1, 'source_secret_changed' => 2] as $case => $requests) {
                config(['csms.graphql_url' => 'https://source.test/graphql', 'csms.graphql_secret' => str_repeat('x', 64)]);
                $this->source($fixture, $case);
                $this->actingAs($fixture['owner'])->getJson($fixture['url'])->assertServiceUnavailable()
                    ->assertJsonMissingPath('connectors');
                Http::assertSentCount($requests);
            }
        }
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
    }

    public function test_captured_bearer_revocation_fences_live_connector_disclosure_for_both_protocols(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $f = $this->fixture($protocol);
            $token = $f['owner']->createToken('live-fleet', ['*'], now()->addHour())->accessToken;
            $snapshot = $f['owner']->fresh()->withAccessToken($token);
            $request = Request::create($f['url'], 'GET');
            $request->setUserResolver(fn () => $snapshot);
            $read = fn () => app(ChargerLiveConnectorsController::class)(
                $request, $f['company'], $f['charger'], app(ChargerResetController::class), app(RemoteSessionAuthorization::class)
            );
            $this->source($f);
            $this->assertSame(200, $read()->getStatusCode());
            Http::assertSentCount(3);

            $this->source($f, 'bearer_revoked_during_read');
            try {
                $read();
                $this->fail('A revoked captured token received live source evidence.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
            Http::assertSentCount(3);

            $this->source($f);
            try {
                $read();
                $this->fail('A revoked captured token initiated source reads.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
            Http::assertNothingSent();
            $this->assertDatabaseCount('charger_commands', 0);
            $this->assertDatabaseCount('finance_invoices', 0);
            $this->assertDatabaseCount('charging_status_observations', 0);
        }
    }

    public function test_missing_canonical_target_digest_prevents_any_source_request(): void
    {
        $f = $this->fixture();
        $this->source($f);
        DB::table('charging_connector_mappings')->where('station_id', $f['station']->id)
            ->update(['source_target_key' => null]);
        $this->actingAs($f['owner'])->getJson($f['url'])->assertConflict();
        Http::assertNothingSent();
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public function test_rejects_privileged_source_secrets_over_external_plaintext_urls(): void
    {
        $f = $this->fixture();
        $this->source($f);
        foreach ([
            'http://source.test/graphql',
            'http://charging-graphql:8080/other-path',
            'http://charging-graphql.evil.test:8080/v1/graphql',
            'http://user:secret@source.test/graphql',
            'https://user:secret@source.test/graphql',
            'https://source.test/graphql?secret=unsafe',
            'file:///private/secret',
        ] as $url) {
            config(['csms.graphql_url' => $url]);
            $this->actingAs($f['owner'])->getJson($f['url'])->assertServiceUnavailable()
                ->assertDontSee('secret');
            Http::assertNothingSent();
        }
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public function test_unrelated_vendor_and_production_environment_have_no_live_source_access(): void
    {
        $f = $this->fixture();
        $this->source($f);
        $this->actingAs(User::factory()->create(['role' => 'vendor']))
            ->getJson($f['url'])->assertNotFound();
        Http::assertNothingSent();
        $old = app()->environment();
        try {
            app()->detectEnvironment(fn () => 'production');
            $this->actingAs($f['owner'])->getJson($f['url'])->assertServiceUnavailable();
            Http::assertNothingSent();
        } finally {
            app()->detectEnvironment(fn () => $old);
        }
    }
}
