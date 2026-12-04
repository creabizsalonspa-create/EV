<?php

namespace Tests\Feature;

use App\Http\Controllers\ChargerAdmissionController;
use App\Http\Controllers\ChargerSourceRegistrationController;
use App\Models\Charging\AdmissionProfile;
use App\Models\Station;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorSite;
use App\Services\Charging\AdmissionIdentity;
use App\Services\Charging\ChargerSourceRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as ServerRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChargerSourceRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private array $remote = [];

    private int $writes = 0;

    private bool $restoreReadback = false;

    private function fixture(string $protocol = '1.6'): array
    {
        config(['csms.upstream_registration_enabled' => true, 'csms.upstream_registration_allow_local_http' => true, 'csms.graphql_secret' => str_repeat('s', 64), 'csms.graphql_url' => 'http://127.0.0.1:8095/v1/graphql']);
        Http::preventStrayRequests();
        $owner = User::factory()->create(['role' => 'vendor']);
        $admin = User::factory()->create(['role' => 'admin']);
        $company = VendorCompany::create(['owner_id' => $owner->id, 'legal_name' => 'Synthetic direct source owner', 'country' => 'AE', 'trade_license_number' => 'SOURCE-TEST', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'approved']);
        $station = Station::create(['vendor_id' => $owner->id, 'name' => 'Synthetic registration metadata', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55, 'source' => 'direct_unverified', 'connector_type' => 'CCS2', 'power_kw' => 50]);
        $site = VendorSite::create(['company_id' => $company->id, 'station_id' => $station->id, 'name' => 'Source fixture', 'country' => 'AE', 'timezone' => 'Asia/Dubai', 'address' => 'Synthetic', 'latitude' => 25, 'longitude' => 55]);
        $charger = VendorCharger::create(['company_id' => $company->id, 'site_id' => $site->id, 'asset_reference' => 'SOURCE-TEST', 'manufacturer' => 'Synthetic', 'model' => 'ContractFixture', 'source' => 'direct_unverified', 'ocpp_protocol' => $protocol]);
        $path = '/api/vendor-ops/companies/'.$company->id.'/chargers/'.$charger->id.'/source-registration';

        return compact('owner', 'admin', 'company', 'station', 'site', 'charger', 'path');
    }

    private function source(?string $failure = null): void
    {
        Http::fake(['*' => function (Request $request) use ($failure) {
            $this->assertSame(config('csms.graphql_url'), $request->url());
            $this->assertTrue($request->hasHeader('x-hasura-admin-secret', str_repeat('s', 64)));
            if (str_contains($request['query'], 'insert_ChargingStations_one')) {
                $this->writes++;
                $this->remote = $request['variables']['object'] + ['id' => 401];
                if ($failure === 'lost_ack') {
                    throw new ConnectionException('Synthetic lost acknowledgement');
                }
                $row = $this->remote;
                if ($failure === 'string_id') {
                    $row['id'] = '401';
                } elseif ($failure === 'wrong_tenant') {
                    $row['tenantId'] = 2;
                } elseif ($failure === 'wrong_protocol') {
                    $row['protocol'] = 'ocpp2.1';
                } elseif ($failure === 'online') {
                    $row['isOnline'] = true;
                }

                return Http::response(['data' => ['insert_ChargingStations_one' => $row]]);
            }
            $rows = $this->remote ? [$this->remote] : [];
            if ($this->writes > 0 && $failure === 'changed_id') {
                $rows[0]['id'] = 402;
            } elseif ($this->writes > 0 && $failure === 'missing_readback' && ! $this->restoreReadback) {
                $rows = [];
            } elseif ($failure === 'object_rows') {
                $rows = ['unexpected' => ['id' => 401]];
            }

            return Http::response(['data' => ['ChargingStations' => $rows]]);
        }]);
    }

    private function prepare(array $f): int
    {
        return $this->actingAs($f['admin'])->postJson($f['path'], ['identity' => 'CB-OWNED-001', 'idempotency_key' => 'prepare-source-once'])->assertCreated()->assertJsonPath('state', 'prepared')->assertJsonPath('device_commands_sent', 0)->json('registration_id');
    }

    #[DataProvider('protocols')]
    public function test_interrupted_registration_is_durably_flagged_without_an_upstream_retry(string $protocol): void
    {
        $f = $this->fixture($protocol);
        $id = $this->prepare($f);
        $attemptActor = User::factory()->create(['role' => 'admin']);
        $attempt = now()->subMinute()->format('Y-m-d H:i:s.u');
        DB::table('charger_source_registrations')->where('id', $id)
            ->update(['state' => 'registering', 'attempted_at' => $attempt]);
        DB::table('audit_events')->insert([
            'actor_id' => $attemptActor->id,
            'action' => 'charger.source_registration_attempted',
            'subject' => (string) $id,
            'created_at' => $attempt,
        ]);
        $registration = app(ChargerSourceRegistration::class);

        $this->assertSame(0, $registration->recoverInterruptedAttempts());
        $this->getJson($f['path'])->assertOk()->assertJsonPath('state', 'registering');

        $this->travel(4)->minutes();
        $this->assertSame(1, $registration->recoverInterruptedAttempts());
        $this->assertSame(0, $registration->recoverInterruptedAttempts());
        $this->getJson($f['path'])->assertOk()->assertJsonPath('state', 'requires_inspection')
            ->assertJsonPath('can_register', false)->assertJsonPath('automatic_retry_allowed', false);
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'requires_inspection');

        $this->assertDatabaseHas('charger_source_registrations', [
            'id' => $id,
            'attempted_at' => $attempt,
            'source_station_id' => null,
            'source_receipt_hash' => null,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $attemptActor->id,
            'action' => 'charger.source_registration_interrupted',
            'subject' => (string) $id,
        ]);
        $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
        Http::assertNothingSent();
    }

    public static function protocols(): array
    {
        return [['1.6'], ['2.0.1']];
    }

    #[DataProvider('protocols')]
    public function test_admin_can_prepare_register_and_replay_owned_source_metadata_without_energizing(string $protocol): void
    {
        $f = $this->fixture($protocol);
        $this->source();
        $id = $this->prepare($f);
        Http::assertNothingSent();
        $this->assertFalse(app(AdmissionIdentity::class)->compatible($f['company'], $f['charger'], 'CB-OWNED-001', $protocol, true));
        $this->postJson($f['path'], ['identity' => 'CB-OWNED-001', 'idempotency_key' => 'prepare-source-once'])->assertOk()->assertJsonPath('created', false);
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'registered')->assertJsonPath('source_station_id', 401)->assertJsonPath('upstream_registration_verified', true)->assertJsonPath('charging_capability_granted', false)->assertJsonPath('charger_hardware_verified', false);
        $this->travel(10)->minutes();
        $this->assertSame(0, app(ChargerSourceRegistration::class)->recoverInterruptedAttempts());
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'registered');
        Http::assertSentCount(3);
        $this->assertSame(1, $this->writes);
        $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
        $this->assertNull(AdmissionProfile::firstOrFail()->credential_digest);
        $this->assertTrue(app(AdmissionIdentity::class)->compatible($f['company'], $f['charger'], 'CB-OWNED-001', $protocol, true));
        $this->actingAs($f['owner'])->getJson($f['path'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('can_prepare', false)->assertJsonPath('source_snapshot_only', true);
        $this->assertDatabaseCount('csms_bindings', 1);
        $this->assertDatabaseCount('charger_source_registrations', 1);
        $this->assertDatabaseHas('charger_source_registrations', [
            'id' => $id,
            'source_receipt_hash' => hash('sha256', json_encode([
                'id' => 401,
                'tenantId' => 1,
                'ocppConnectionName' => 'CB-OWNED-001',
                'protocol' => 'ocpp'.$protocol,
                'isOnline' => false,
                'chargePointVendor' => $f['charger']->manufacturer,
                'chargePointModel' => $f['charger']->model,
            ], JSON_THROW_ON_ERROR)),
        ]);
        $this->assertDatabaseCount('charger_admission_events', 1);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('finance_journals', 0);
        $this->assertDatabaseHas('stations', ['id' => $f['station']->id, 'source' => 'direct_unverified']);
    }

    public static function invalidRegisteredReceipts(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['digest', 'station', 'future_time', 'country'] as $change) {
                $cases[] = [$protocol, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('invalidRegisteredReceipts')]
    public function test_registered_receipt_integrity_is_required_for_bound_admission(string $protocol, string $change): void
    {
        $f = $this->fixture($protocol);
        $this->source();
        $id = $this->prepare($f);
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'registered');
        $service = app(ChargerSourceRegistration::class);
        $query = DB::table('charger_source_registrations')->where('id', $id);
        $original = $query->first();
        $this->assertTrue($service->verified($f['company'], $f['charger']));
        match ($change) {
            'digest' => $query->update(['source_receipt_hash' => str_repeat('a', 64)]),
            'station' => $query->update(['source_station_id' => 402]),
            'future_time' => $query->update(['verified_at' => now()->addHour()->format('Y-m-d H:i:s.u')]),
            'country' => $f['site']->update(['country' => 'US']),
        };
        $this->assertFalse($service->verified($f['company'], $f['charger']));
        $this->assertFalse($service->verified($f['company'], $f['charger'], false));
        $this->assertFalse(app(AdmissionIdentity::class)->compatible($f['company'], $f['charger'], 'CB-OWNED-001', $protocol, true));
        if ($change !== 'country') {
            $this->postJson($f['path'].'/'.$id.'/register')->assertConflict();
        }
        $query->update(['source_receipt_hash' => $original->source_receipt_hash,
            'source_station_id' => $original->source_station_id, 'verified_at' => $original->verified_at]);
        $f['site']->update(['country' => 'AE']);
        $this->assertTrue($service->verified($f['company'], $f['charger']));
        $this->assertTrue(app(AdmissionIdentity::class)->compatible($f['company'], $f['charger'], 'CB-OWNED-001', $protocol, true));
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'registered');
        Http::assertSentCount(3);
        $this->assertSame(1, $this->writes);
        $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    #[DataProvider('protocols')]
    public function test_registered_direct_inventory_gates_production_tls_credential_and_ingress_lifecycle(string $protocol): void
    {
        $f = $this->fixture($protocol);
        $source = 'https://registration.example.test/v1/graphql';
        $key = 'synthetic-registration-ingress-contract-key';
        config([
            'csms.graphql_url' => $source,
            'csms.ingress_enabled' => true,
            'csms.ingress_allow_local_http' => false,
            'csms.ingress_secret' => $key,
            'cache.default' => 'database',
        ]);
        Cache::purge('database');
        $this->source();
        $id = $this->prepare($f);
        $controller = app(ChargerAdmissionController::class);
        $credential = function (int $version) use ($controller, $f) {
            $request = ServerRequest::create('https://localhost/credential', 'POST', ['expected_version' => $version, 'days' => 1]);
            $request->setUserResolver(fn () => $f['owner']);

            return $controller->credential($request, $f['company'], $f['charger']);
        };
        $authenticate = function (string $secret, ?string $nonce = null, ?string $reportedProtocol = null) use ($protocol, $key) {
            $body = json_encode(['identity' => 'CB-OWNED-001', 'protocol' => $reportedProtocol ?? $protocol, 'tls' => true, 'certificate_sha256' => null], JSON_THROW_ON_ERROR);
            $auth = 'Basic '.base64_encode('CB-OWNED-001:'.$secret);
            $timestamp = (string) time();
            $nonce ??= (string) Str::uuid();
            $headers = [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTPS' => 'on',
                'HTTP_AUTHORIZATION' => $auth, 'HTTP_X_EV_INGRESS_TIME' => $timestamp,
                'HTTP_X_EV_INGRESS_NONCE' => $nonce,
                'HTTP_X_EV_INGRESS_SIGNATURE' => hash_hmac('sha256', $timestamp."\n".$nonce."\n".$auth."\n".$body, $key),
            ];

            return $this->call('POST', 'https://localhost/api/internal/charger-ingress/authenticate', [], [], [], $headers, $body);
        };
        try {
            // Exercise production policy locally with fake upstream HTTPS and a durable nonce store.
            $this->app->instance('env', 'production');
            try {
                $credential(0);
                $this->fail('Prepared source metadata must not enable direct production admission.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
            $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
            $this->assertSame(0, AdmissionProfile::firstOrFail()->credential_version);
            Http::assertNothingSent();

            $this->app->instance('env', 'testing');
            $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'registered')
                ->assertJsonPath('charging_capability_granted', false)->assertJsonPath('charger_hardware_verified', false);
            $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
            // Charger ingress is an independent signed machine request, not the
            // Administrator's registration session. Keep production MFA active.
            Auth::forgetGuards();
            $this->assertTrue(Auth::guard('web')->guest());
            $this->app->instance('env', 'production');
            $reply = $credential(0);
            $this->assertSame(201, $reply->getStatusCode());
            $secret = $reply->getData(true)['secret'];
            $nonce = (string) Str::uuid();
            $authenticate($secret, $nonce)->assertNoContent();
            $authenticate($secret, $nonce)->assertUnauthorized();
            $authenticate($secret, reportedProtocol: $protocol === '1.6' ? '2.0.1' : '1.6')->assertUnauthorized();

            config(['csms.graphql_url' => 'https://different.example.test/v1/graphql']);
            $authenticate($secret)->assertUnauthorized();
            try {
                $credential(1);
                $this->fail('A changed source generation must not mint another credential.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
            $this->assertSame(1, AdmissionProfile::firstOrFail()->credential_version);
            config(['csms.graphql_url' => $source]);
            $new = $credential(1)->getData(true)['secret'];
            $authenticate($secret)->assertUnauthorized();
            $authenticate($new)->assertNoContent();
            $revoke = ServerRequest::create('https://localhost/credential', 'DELETE');
            $revoke->setUserResolver(fn () => $f['owner']);
            $this->assertSame(200, $controller->revoke($revoke, $f['company'], $f['charger'])->getStatusCode());
            $authenticate($new)->assertUnauthorized();
            $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
            $this->assertNull(AdmissionProfile::firstOrFail()->credential_digest);
            $this->assertSame(3, AdmissionProfile::firstOrFail()->credential_version);
            Http::assertSentCount(3);
            $this->assertSame(1, $this->writes);
            $this->assertDatabaseCount('charger_commands', 0);
            $this->assertDatabaseCount('charging_sessions', 0);
            $this->assertDatabaseCount('finance_journals', 0);
            $this->assertDatabaseHas('stations', ['id' => $f['station']->id, 'source' => 'direct_unverified']);
        } finally {
            $this->app->instance('env', 'testing');
            config(['cache.default' => 'array', 'csms.graphql_url' => $source]);
        }
    }

    public static function failures(): array
    {
        $out = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['lost_ack', 'string_id', 'wrong_tenant', 'wrong_protocol', 'online', 'changed_id', 'missing_readback', 'object_rows'] as $failure) {
                $out[] = [$protocol, $failure];
            }
        }

        return $out;
    }

    #[DataProvider('failures')]
    public function test_uncertain_or_malformed_source_never_replays_or_grants_charging(string $protocol, string $failure): void
    {
        $f = $this->fixture($protocol);
        $this->source($failure);
        $id = $this->prepare($f);
        $r = $this->postJson($f['path'].'/'.$id.'/register');
        $this->assertContains($r->status(), [409, 503]);
        $requests = Http::recorded()->count();
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'requires_inspection')->assertJsonPath('automatic_retry_allowed', false);
        $this->assertSame($requests, Http::recorded()->count());
        $this->assertSame($failure === 'object_rows' ? 0 : 1, $this->writes);
        if (! in_array($failure, ['changed_id', 'missing_readback'], true)) {
            $this->postJson($f['path'].'/'.$id.'/recover-readback')->assertConflict();
            $this->assertSame($requests, Http::recorded()->count());
        }
        $this->assertDatabaseHas('charger_source_registrations', ['id' => $id, 'state' => 'requires_inspection', 'source_station_id' => null, 'verified_at' => null]);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_journals', 0);
        $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
    }

    #[DataProvider('protocols')]
    public function test_acknowledged_registration_can_recover_readback_without_repeating_source_write(string $protocol): void
    {
        $f = $this->fixture($protocol);
        $this->source('missing_readback');
        $id = $this->prepare($f);
        $this->postJson($f['path'].'/'.$id.'/register')->assertConflict();
        $row = DB::table('charger_source_registrations')->find($id);
        $this->assertSame('requires_inspection', $row->state);
        $this->assertSame(401, $row->mutation_station_id);
        $this->assertNull($row->source_station_id);
        $this->getJson($f['path'])->assertOk()
            ->assertJsonPath('retained_mutation_receipt_pending', true)->assertJsonPath('can_recover_readback', true);
        $this->actingAs($f['owner'])->getJson($f['path'])->assertOk()
            ->assertJsonPath('retained_mutation_receipt_pending', true)->assertJsonPath('can_recover_readback', false)
            ->assertJsonMissingPath('mutation_receipt_hash')->assertJsonMissingPath('mutation_authority_fingerprint')
            ->assertJsonMissingPath('mutation_station_id');
        $path = $f['path'].'/'.$id.'/recover-readback';
        $this->postJson($path)->assertForbidden();
        $this->actingAs($f['admin']);
        config(['csms.graphql_secret' => str_repeat('r', 64)]);
        $this->postJson($path)->assertConflict();
        config(['csms.graphql_secret' => str_repeat('s', 64)]);
        Http::assertSentCount(3);
        $this->restoreReadback = true;
        $this->remote['id'] = 402;
        $this->postJson($path)->assertConflict();
        $this->remote['id'] = 401;
        $this->postJson($path)->assertOk()->assertJsonPath('state', 'registered')
            ->assertJsonPath('source_station_id', 401)->assertJsonPath('charging_capability_granted', false);
        $count = Http::recorded()->count();
        $this->postJson($path)->assertOk()->assertJsonPath('state', 'registered');
        $this->assertSame($count, Http::recorded()->count());
        $this->assertSame(1, $this->writes);
        $this->getJson($f['path'])->assertOk()->assertJsonPath('retained_mutation_receipt_pending', false)
            ->assertJsonPath('can_recover_readback', false);
        $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public static function malformedEnvelopeCases(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach ([
                [1, '{"data":{"ChargingStations":{}}}'],
                [1, '{"data":{"ChargingStations":[]}, "errors":false}'],
                [1, '{"data":{"ChargingStations":[]}, "errors":null}'],
                [1, '{"data":{"ChargingStations":[]}, "errors":[]}'],
                [1, '{"data":[]}'],
                [1, '{"data":'],
                [1, '{"data":{"ChargingStations":[{}],"ChargingStations":[]}}'],
                [1, '{"data":{"ChargingStations":[{}],"\u0043hargingStations":[]}}'],
                [1, '{"data":{"ChargingStations":[{}]},"\u0064ata":{"ChargingStations":[]}}'],
                [2, '{"data":{"insert_ChargingStations_one":null,"insert_ChargingStations_one":__VALID_ROW__}}'],
                [3, '{"data":{"ChargingStations":[],"\u0043hargingStations":[__VALID_ROW__]}}'],
                [2, '{"data":{"insert_ChargingStations_one":[]}}'],
                [3, '{"data":{"ChargingStations":{}}}'],
                [3, '{"data":{"ChargingStations":[]}, "errors":[]}'],
            ] as [$phase, $body]) {
                $cases[] = [$protocol, $phase, $body];
            }
        }

        return $cases;
    }

    #[DataProvider('malformedEnvelopeCases')]
    public function test_malformed_source_envelope_is_never_absence_or_verified_registration(string $protocol, int $phase, string $body): void
    {
        $f = $this->fixture($protocol);
        $id = $this->prepare($f);
        $calls = 0;
        Http::fake(function (Request $request) use ($phase, $body, &$calls) {
            $calls++;
            if (str_contains($request['query'], 'insert_ChargingStations_one')) {
                $this->writes++;
                $this->remote = $request['variables']['object'] + ['id' => 401];
            }
            if ($calls === $phase) {
                return Http::response(str_replace('__VALID_ROW__', json_encode($this->remote, JSON_THROW_ON_ERROR), $body), 200, ['Content-Type' => 'application/json']);
            }
            if ($calls === 2) {
                return Http::response(['data' => ['insert_ChargingStations_one' => $this->remote]]);
            }

            return Http::response(['data' => ['ChargingStations' => $this->remote ? [$this->remote] : []]]);
        });

        $response = $this->postJson($f['path'].'/'.$id.'/register');
        $this->assertContains($response->status(), [409, 503]);
        $this->assertSame($phase, $calls);
        $this->assertSame($phase === 1 ? 0 : 1, $this->writes);
        $this->assertDatabaseHas('charger_source_registrations', [
            'id' => $id, 'state' => 'requires_inspection', 'source_station_id' => null,
            'source_receipt_hash' => null, 'verified_at' => null,
        ]);
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()
            ->assertJsonPath('state', 'requires_inspection')->assertJsonPath('automatic_retry_allowed', false);
        $this->assertSame($phase, $calls);
        $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_existing_upstream_identity_is_never_adopted_or_overwritten(): void
    {
        $f = $this->fixture();
        $this->remote = ['id' => 777, 'tenantId' => 1, 'ocppConnectionName' => 'CB-OWNED-001', 'protocol' => 'ocpp1.6', 'isOnline' => false, 'chargePointVendor' => 'Synthetic', 'chargePointModel' => 'ContractFixture'];
        $original = $this->remote;
        $this->source();
        $id = $this->prepare($f);
        $this->postJson($f['path'].'/'.$id.'/register')->assertConflict();
        $this->assertSame($original, $this->remote);
        $this->assertSame(0, $this->writes);
        Http::assertSentCount(1);
    }

    public function test_customer_vendor_and_other_tenants_cannot_register_or_read_private_inventory(): void
    {
        $f = $this->fixture();
        $this->source();
        $this->actingAs($f['owner'])->postJson($f['path'], ['identity' => 'CB-OWNED-001', 'idempotency_key' => 'x'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'customer']))->getJson($f['path'])->assertNotFound();
        $this->postJson($f['path'], ['identity' => 'CB-OWNED-001', 'idempotency_key' => 'x'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->getJson($f['path'])->assertNotFound();
        $this->assertDatabaseCount('csms_bindings', 0);
        $this->assertDatabaseCount('charger_source_registrations', 0);
        Http::assertNothingSent();
    }

    public function test_registration_requires_explicit_flag_and_safe_source_before_preparation(): void
    {
        $f = $this->fixture();
        $this->source();
        config(['csms.upstream_registration_enabled' => false]);
        $this->actingAs($f['admin'])->postJson($f['path'], ['identity' => 'CB-OWNED-001', 'idempotency_key' => 'x'])->assertServiceUnavailable();
        config(['csms.upstream_registration_enabled' => true, 'csms.upstream_registration_allow_local_http' => false]);
        $this->postJson($f['path'], ['identity' => 'CB-OWNED-001', 'idempotency_key' => 'x'])->assertServiceUnavailable();
        $this->assertDatabaseCount('csms_bindings', 0);
        Http::assertNothingSent();
    }

    public function test_stale_request_actor_cannot_prepare_or_register(): void
    {
        $f = $this->fixture();
        $this->source();
        $id = $this->prepare($f);
        DB::table('users')->where('id', $f['admin']->id)->update(['auth_epoch' => 2]);
        $request = ServerRequest::create('/registration', 'POST');
        $request->setUserResolver(fn () => $f['admin']);
        try {
            app(ChargerSourceRegistration::class)->register($request, $f['company'], $f['charger'], $id);
            $this->fail('Stale authority admitted.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertDatabaseHas('charger_source_registrations', ['id' => $id, 'state' => 'prepared']);
        Http::assertNothingSent();
    }

    public static function staleVendorBearerCases(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['revoked', 'individual_expiry', 'global_expiry'] as $reason) {
                $cases[] = [$protocol, $reason];
            }
        }

        return $cases;
    }

    #[DataProvider('staleVendorBearerCases')]
    public function test_captured_vendor_bearer_cannot_read_private_registration_after_revocation_or_expiry(string $protocol, string $reason): void
    {
        $f = $this->fixture($protocol);
        $this->source();
        $id = $this->prepare($f);
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'registered');
        config(['sanctum.expiration' => 60]);
        $this->freezeTime();
        $token = $f['owner']->createToken('source-registration-read', ['*'], now()->addHours(2))->accessToken;
        $snapshot = $f['owner']->fresh()->withAccessToken($token);
        $request = ServerRequest::create($f['path'], 'GET');
        $request->setUserResolver(fn () => $snapshot);
        $controller = app(ChargerSourceRegistrationController::class);
        $registration = app(ChargerSourceRegistration::class);
        $response = $controller->show($request, $f['company'], $f['charger'], $registration);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['current_inventory_matches_registration']);
        $this->assertFalse($response->getData(true)['can_register']);
        match ($reason) {
            'revoked' => $token->delete(),
            'individual_expiry' => $token->forceFill(['expires_at' => now()->subSecond()])->save(),
            'global_expiry' => $token->forceFill(['created_at' => now()->subMinutes(61)])->save(),
        };
        try {
            $controller->show($request, $f['company'], $f['charger'], $registration);
            $this->fail('A stale vendor bearer received private registration evidence.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        Http::assertSentCount(3);
        $this->assertSame(1, $this->writes);
        $this->assertDatabaseHas('charger_source_registrations', ['id' => $id, 'state' => 'registered']);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_journals', 0);
    }

    public function test_inventory_or_source_generation_change_fences_retained_registration(): void
    {
        $f = $this->fixture();
        $this->source();
        $id = $this->prepare($f);
        $f['charger']->update(['model' => 'ChangedModel']);
        $this->postJson($f['path'].'/'.$id.'/register')->assertConflict();
        $f['charger']->update(['model' => 'ContractFixture']);
        config(['csms.graphql_url' => 'https://other.example.test/v1/graphql']);
        $this->postJson($f['path'].'/'.$id.'/register')->assertConflict();
        $this->assertDatabaseHas('charger_source_registrations', ['id' => $id, 'state' => 'prepared']);
        Http::assertNothingSent();
    }

    public static function sourceDriftCases(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['lookup_url', 'mutation_url', 'lookup_disabled', 'readback_disabled', 'lookup_secret', 'mutation_secret', 'readback_secret'] as $drift) {
                $cases[] = [$protocol, $drift];
            }
        }

        return $cases;
    }

    #[DataProvider('sourceDriftCases')]
    public function test_inflight_source_generation_or_adapter_revocation_cannot_fabricate_registration(string $protocol, string $drift): void
    {
        $f = $this->fixture($protocol);
        $id = $this->prepare($f);
        $original = config('csms.graphql_url');
        $alternate = 'https://alternate.example.test/v1/graphql';
        $calls = 0;
        Http::fake(function (Request $request) use ($drift, $original, $alternate, &$calls) {
            $calls++;
            $this->assertSame($original, $request->url());
            $this->assertTrue($request->hasHeader('x-hasura-admin-secret', str_repeat('s', 64)));
            if (str_contains($request['query'], 'insert_ChargingStations_one')) {
                $this->writes++;
                $this->remote = $request['variables']['object'] + ['id' => 401];
                if ($drift === 'mutation_url') {
                    config(['csms.graphql_url' => $alternate]);
                } elseif ($drift === 'mutation_secret') {
                    config(['csms.graphql_secret' => str_repeat('r', 64)]);
                }

                return Http::response(['data' => ['insert_ChargingStations_one' => $this->remote]]);
            }
            if ($calls === 1) {
                if ($drift === 'lookup_url') {
                    config(['csms.graphql_url' => $alternate]);
                } elseif ($drift === 'lookup_secret') {
                    config(['csms.graphql_secret' => str_repeat('r', 64)]);
                } elseif ($drift === 'lookup_disabled') {
                    config(['csms.upstream_registration_enabled' => false]);
                }
            } elseif ($drift === 'readback_disabled') {
                config(['csms.upstream_registration_enabled' => false]);
            } elseif ($drift === 'readback_secret') {
                config(['csms.graphql_secret' => str_repeat('r', 64)]);
            }

            return Http::response(['data' => ['ChargingStations' => $this->remote ? [$this->remote] : []]]);
        });
        $response = $this->postJson($f['path'].'/'.$id.'/register');
        $this->assertContains($response->status(), [409, 503]);
        $expectedCalls = match ($drift) {
            'lookup_url', 'lookup_disabled', 'lookup_secret' => 1,
            'mutation_url', 'mutation_secret' => 2,
            'readback_disabled', 'readback_secret' => 3,
        };
        $this->assertSame($expectedCalls, $calls);
        $this->assertSame($expectedCalls > 1 ? 1 : 0, $this->writes);
        $this->assertDatabaseHas('charger_source_registrations', [
            'id' => $id, 'state' => 'requires_inspection', 'source_station_id' => null, 'verified_at' => null,
        ]);
        config(['csms.graphql_url' => $original, 'csms.upstream_registration_enabled' => true, 'csms.graphql_secret' => str_repeat('s', 64)]);
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'requires_inspection');
        $this->assertSame($expectedCalls, $calls);
        Http::assertNotSent(fn (Request $request) => $request->url() === $alternate);
        $this->assertFalse(AdmissionProfile::firstOrFail()->enabled);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_dispatching_crash_receipt_is_inspectable_and_never_resent(): void
    {
        $f = $this->fixture();
        $this->source();
        $id = $this->prepare($f);
        DB::table('charger_source_registrations')->where('id', $id)->update(['state' => 'registering', 'attempted_at' => now()]);
        $this->postJson($f['path'].'/'.$id.'/register')->assertOk()->assertJsonPath('state', 'registering');
        Http::assertNothingSent();
    }

    public function test_current_mfa_is_required_before_any_registration_metadata(): void
    {
        $f = $this->fixture();
        config(['admin_security.enforce_in_local_tests' => true]);
        $this->actingAs($f['admin'])->postJson($f['path'], ['identity' => 'CB-OWNED-001', 'idempotency_key' => 'x'])->assertForbidden();
        $this->assertDatabaseCount('charger_source_registrations', 0);
        $this->assertDatabaseCount('csms_bindings', 0);
    }

    public function test_direct_inventory_can_be_created_selected_and_linked_by_existing_vendor_api(): void
    {
        $f = $this->fixture();
        $this->source();
        $this->actingAs($f['owner']);
        $created = $this->postJson('/api/stations', ['name' => 'New direct source', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55, 'source' => 'direct_unverified', 'connector_type' => 'CCS2', 'power_kw' => 50])->assertCreated()->assertJsonPath('source', 'direct_unverified')->json('id');
        $this->getJson('/api/vendor-ops/companies/'.$f['company']->id.'/catalog-stations?q=New%20direct%20source')->assertOk()->assertJsonPath('data.0.id', $created);
        $site = $this->postJson('/api/vendor-ops/companies/'.$f['company']->id.'/sites', ['name' => 'Linked direct site', 'country' => 'AE', 'timezone' => 'Asia/Dubai', 'address' => 'Synthetic', 'latitude' => 25, 'longitude' => 55, 'station_id' => $created, 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('id');
        $this->postJson('/api/vendor-ops/companies/'.$f['company']->id.'/sites/'.$site.'/chargers', ['asset_reference' => 'DIRECT-API', 'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'direct_unverified', 'ocpp_protocol' => '2.0.1', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('remote_control_enabled', false);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_journals', 0);
        Http::assertNothingSent();
    }

    public function test_populated_registration_provenance_refuses_destructive_downgrade(): void
    {
        $f = $this->fixture();
        $id = $this->prepare($f);
        $migration = require database_path('migrations/2026_11_21_000001_create_charger_source_registrations.php');
        try {
            $migration->down();
            $this->fail('Populated source registration provenance dropped.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Retain upstream registration provenance', $error->getMessage());
        }
        $this->assertDatabaseHas('charger_source_registrations', ['id' => $id, 'state' => 'prepared']);
        $this->assertDatabaseCount('csms_bindings', 1);
    }

    public function test_registration_route_ids_reject_overflow_before_a_typed_action_or_source_request(): void
    {
        $f = $this->fixture();
        $this->source();
        $id = $this->prepare($f);
        foreach ([str_repeat('9', 19), '1e300', '-1', '1.0', 'text'] as $invalid) {
            $this->getJson('/api/vendor-ops/companies/'.$invalid.'/chargers/'.$f['charger']->id.'/source-registration')->assertNotFound();
            $this->getJson('/api/vendor-ops/companies/'.$f['company']->id.'/chargers/'.$invalid.'/source-registration')->assertNotFound();
            $this->postJson($f['path'].'/'.$invalid.'/register')->assertNotFound();
        }
        $this->assertDatabaseHas('charger_source_registrations', ['id' => $id, 'state' => 'prepared']);
        Http::assertNothingSent();
    }
}
