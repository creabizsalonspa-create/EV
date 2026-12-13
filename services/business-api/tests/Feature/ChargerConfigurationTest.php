<?php

namespace Tests\Feature;

use App\Models\Station;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorSite;
use App\Services\Charging\ConfigurationProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChargerConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $protocol = '1.6'): array
    {
        config(['csms.configuration_read_enabled' => true, 'csms.session_bridge_enabled' => true, 'csms.graphql_secret' => str_repeat('x', 64), 'csms.graphql_url' => 'http://127.0.0.1:8095/v1/graphql', 'csms.operations_base_url' => 'http://127.0.0.1:8080']);
        $owner = User::factory()->create(['role' => 'vendor']);
        $station = Station::create(['vendor_id' => $owner->id, 'name' => 'Configuration fixture', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55, 'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50]);
        $company = VendorCompany::create(['owner_id' => $owner->id, 'legal_name' => 'Synthetic settings', 'country' => 'AE', 'trade_license_number' => 'SYNTHETIC', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'approved']);
        $site = VendorSite::create(['company_id' => $company->id, 'station_id' => $station->id, 'name' => 'Fixture', 'country' => 'AE', 'timezone' => 'Asia/Dubai', 'address' => 'Synthetic', 'latitude' => 25, 'longitude' => 55]);
        $charger = VendorCharger::create(['company_id' => $company->id, 'site_id' => $site->id, 'asset_reference' => 'CONFIG', 'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'simulator', 'ocpp_protocol' => $protocol]);
        $binding = DB::table('csms_bindings')->insertGetId(['station_id' => $station->id, 'vendor_charger_id' => $charger->id, 'identifier' => 'ev-test-config-fixture-'.$station->id, 'protocol' => $protocol, 'created_at' => now(), 'updated_at' => now()]);
        $path = '/api/vendor-ops/companies/'.$company->id.'/chargers/'.$charger->id.'/configuration-reads';
        $this->actingAs($owner);

        return compact('owner', 'station', 'company', 'charger', 'binding', 'path', 'protocol');
    }

    private function source(string $protocol, bool $lost = false, ?callable $duringToken = null, ?string $transportBody = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($protocol, $lost, $duringToken, $transportBody) {
            if (str_ends_with($r->url(), '/graphql')) {
                $query = $r->data()['query'];
                $data = match (true) {
                    str_contains($query, 'ChargingStations') => ['ChargingStations' => [['id' => 7, 'isOnline' => true, 'protocol' => 'ocpp'.$protocol]]],
                    str_contains($query, 'requestMessageId') => ['OCPPMessages' => [['id' => 12, 'createdAt' => now()->toISOString(), 'type' => 3, 'payload' => $protocol === '1.6'
                        ? ['configurationKey' => [['key' => 'HeartbeatInterval', 'readonly' => true, 'value' => '30'], ['key' => 'MeterValueSampleInterval', 'readonly' => true, 'value' => 'PRIVATE-SHOULD-NOT-RENDER'], ['key' => 'NumberOfConnectors', 'readonly' => true, 'value' => '1'], ['key' => 'AuthorizationKey', 'readonly' => true, 'value' => 'PRIVATE-SOURCE-CREDENTIAL']]]
                        : ['getVariableResult' => [['component' => ['name' => 'OCPPCommCtrlr'], 'variable' => ['name' => 'HeartbeatInterval'], 'attributeStatus' => 'Accepted', 'attributeValue' => '30'], ['component' => ['name' => 'SampledDataCtrlr'], 'variable' => ['name' => 'TxUpdatedInterval'], 'attributeStatus' => 'Accepted', 'attributeValue' => 'PRIVATE-SHOULD-NOT-RENDER'], ['component' => ['name' => 'ClockCtrlr'], 'variable' => ['name' => 'TimeZone'], 'attributeStatus' => 'Accepted', 'attributeValue' => 'UTC']]]]]],
                    default => ['OCPPMessages' => [['id' => 11, 'createdAt' => now()->toISOString()]]],
                };

                return Http::response(['data' => $data]);
            }
            if (str_ends_with($r->url(), '/dev/token')) {
                if ($duringToken) {
                    $duringToken();
                }

                return Http::response(['accessToken' => 'PRIVATE-SERVICE-TOKEN']);
            }

            return $transportBody === null ? Http::response($lost ? [] : [['success' => true, 'payload' => 'PRIVATE-ACK-DETAIL']], $lost ? 503 : 200)
                : Http::response($transportBody, 200, ['Content-Type' => 'application/json']);
        });
    }

    public function test_both_protocols_use_fixed_reads_and_only_publish_sanitized_correlated_source_values(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $f = $this->fixture($protocol);
            $this->source($protocol);
            $body = ['idempotency_key' => 'read-'.$protocol, 'reason' => 'Inspect operating settings safely', 'keys' => ['AuthorizationKey']];
            $created = $this->postJson($f['path'], $body)->assertCreated()->assertJsonPath('status', 'transport_submitted')->assertJsonPath('settings_changed', false);
            $id = $created->json('id');
            $this->postJson($f['path'], $body)->assertOk()->assertJsonPath('id', $id);
            Http::assertSentCount(4);
            Http::assertSent(fn ($r) => str_contains($r->url(), $protocol === '1.6' ? '/configuration/getConfiguration?' : '/monitoring/getVariables?') && ! str_contains(json_encode($r->data()), 'AuthorizationKey'));
            $this->postJson($f['path'].'/'.$id.'/observe')->assertOk()->assertJsonPath('status', 'source_observed')->assertJsonCount(3, 'snapshot')->assertJsonPath('snapshot.0.value', '30')->assertJsonPath('snapshot.1.value', null)->assertJsonPath('snapshot.1.status', 'invalid_value')->assertDontSee('PRIVATE-')->assertJsonPath('physical_charging_verified', false);
            $this->getJson($f['path'])->assertOk()->assertJsonMissingPath('data.0.reason')->assertJsonMissingPath('data.0.source_payload_hash')->assertDontSee('PRIVATE-');
        }
        $this->assertDatabaseCount('charging_sessions', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public static function ambiguousConfigurationReceiptCases(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['{"0":{"success":true}}', '[{"success":false,"success":true}]'] as $body) {
                $cases[] = [$protocol, $body];
            }
        }

        return $cases;
    }

    #[DataProvider('ambiguousConfigurationReceiptCases')]
    public function test_ambiguous_transport_ack_does_not_publish_configuration_values(string $protocol, string $transportBody): void
    {
        $f = $this->fixture($protocol);
        $this->source($protocol, transportBody: $transportBody);
        $body = ['idempotency_key' => 'ambiguous-configuration', 'reason' => 'Inspect uncertain configuration transport'];
        $id = $this->postJson($f['path'], $body)->assertCreated()
            ->assertJsonPath('status', 'outcome_unknown')->json('id');
        $this->postJson($f['path'], $body)->assertOk()->assertJsonPath('id', $id)->assertJsonPath('status', 'outcome_unknown');
        Http::assertSentCount(4);
        $this->assertDatabaseHas('charger_configuration_reads', [
            'id' => $id, 'snapshot_ciphertext' => null, 'observed_at' => null,
        ]);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public static function malformedStationCases(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['missing', 'object', 'missing_id', 'string_id', 'overflow_id', 'missing_online', 'string_online', 'missing_protocol', 'extra_stations', 'duplicate_online', 'duplicate_station'] as $kind) {
                $cases[$protocol.'_'.$kind] = [$protocol, $kind];
            }
        }

        return $cases;
    }

    #[DataProvider('malformedStationCases')]
    public function test_malformed_station_projection_cannot_dispatch_configuration_read(string $protocol, string $kind): void
    {
        $f = $this->fixture($protocol);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($protocol, $kind) {
            $this->assertStringEndsWith('/graphql', $request->url());
            $stations = [['id' => 7, 'isOnline' => true, 'protocol' => 'ocpp'.$protocol]];
            switch ($kind) {
                case 'missing':
                    return Http::response(['data' => []]);
                case 'object':
                    $stations = ['station' => $stations[0]];
                    break;
                case 'missing_id':
                    unset($stations[0]['id']);
                    break;
                case 'string_id':
                    $stations[0]['id'] = '7';
                    break;
                case 'overflow_id':
                    $stations[0]['id'] = 2147483648;
                    break;
                case 'missing_online':
                    unset($stations[0]['isOnline']);
                    break;
                case 'string_online':
                    $stations[0]['isOnline'] = 'true';
                    break;
                case 'missing_protocol':
                    unset($stations[0]['protocol']);
                    break;
                case 'duplicate_online':
                    return Http::response('{"data":{"ChargingStations":[{"id":7,"isOnline":false,"isOnline":true,"protocol":"ocpp'.$protocol.'"}]}}', 200, ['Content-Type' => 'application/json']);
                case 'duplicate_station':
                    return Http::response('{"data":{"ChargingStations":[{"id":8}],"\\u0043hargingStations":'.json_encode($stations, JSON_THROW_ON_ERROR).'}}', 200, ['Content-Type' => 'application/json']);
                case 'extra_stations':
                    $stations[] = ['id' => 8, 'isOnline' => true, 'protocol' => 'ocpp'.$protocol];
                    break;
            }

            return Http::response(['data' => ['ChargingStations' => $stations]]);
        });

        $body = ['idempotency_key' => 'malformed-'.$protocol.'-'.$kind, 'reason' => 'Test malformed authenticated station projection'];
        $id = $this->postJson($f['path'], $body)->assertCreated()
            ->assertJsonPath('status', 'not_dispatched')
            ->assertJsonPath('physical_charging_verified', false)
            ->json('id');
        $this->postJson($f['path'], $body)->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('status', 'not_dispatched');
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dev/token')
            || str_contains($request->url(), '/ocpp/'));
        $this->assertDatabaseHas('charger_configuration_reads', ['id' => $id, 'status' => 'not_dispatched']);
        $this->assertDatabaseCount('charging_sessions', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_malformed_configuration_reply_lists_never_provide_observed_source_settings(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $field = $protocol === '1.6' ? 'configurationKey' : 'getVariableResult';
            $validItem = $protocol === '1.6'
                ? ['key' => 'HeartbeatInterval', 'value' => '30']
                : ['component' => ['name' => 'OCPPCommCtrlr'], 'variable' => ['name' => 'HeartbeatInterval'], 'attributeStatus' => 'Accepted', 'attributeValue' => '30'];
            $malformed = [
                [$field => null],
                [$field => ['record' => $validItem]],
                [$field => [null]],
                [$field => [$protocol === '1.6' ? ['value' => '30'] : ['component' => ['name' => 'OCPPCommCtrlr']]]],
                ['unknownKey' => null],
                ['unknownKey' => ['record' => 'HeartbeatInterval']],
                ['unknownKey' => [true]],
                ['unknownKey' => array_fill(0, 51, 'unknown')],
            ];
            foreach ($malformed as $reply) {
                try {
                    app(ConfigurationProbe::class)->snapshot($protocol, $reply);
                    $this->fail('Malformed authenticated OCPP configuration data was accepted.');
                } catch (RuntimeException $error) {
                    $this->assertSame('Invalid configuration reply.', $error->getMessage());
                }
            }
        }
        $this->assertDatabaseCount('charger_configuration_reads', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public static function configurationVariableScopes(): array
    {
        return [
            ['attributeType', null], ['attributeType', 'Target'],
            ['component.instance', null], ['component.instance', 'other'],
            ['component.evse', null], ['component.evse', ['id' => 1]],
            ['variable.instance', null], ['variable.instance', 'other'],
        ];
    }

    #[DataProvider('configurationVariableScopes')]
    public function test_noncanonical_variable_scope_never_supplies_global_configuration_value(string $selector, mixed $value): void
    {
        $probe = app(ConfigurationProbe::class);
        $valid = ['component' => ['name' => 'OCPPCommCtrlr'], 'variable' => ['name' => 'HeartbeatInterval'],
            'attributeStatus' => 'Accepted', 'attributeValue' => '30'];
        $invalid = $valid;
        $parts = explode('.', $selector);
        if (count($parts) === 1) {
            $invalid[$selector] = $value;
        } else {
            $invalid[$parts[0]][$parts[1]] = $value;
        }
        $invalid['attributeValue'] = '45';
        $snapshot = $probe->snapshot('2.0.1', ['getVariableResult' => [$invalid]]);
        $this->assertSame('missing', $snapshot[0]['status']);
        $this->assertNull($snapshot[0]['value']);

        foreach ([$valid, $valid + ['attributeType' => 'Actual']] as $canonical) {
            $snapshot = $probe->snapshot('2.0.1', ['getVariableResult' => [$invalid, $canonical]]);
            $this->assertSame('observed', $snapshot[0]['status']);
            $this->assertSame('30', $snapshot[0]['value']);
        }
        $this->assertDatabaseCount('charger_configuration_reads', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    public static function malformedSourceEnvelopes(): array
    {
        return [
            ['{"data":{"OCPPMessages":[]},"errors":null}'],
            ['{"data":{"OCPPMessages":[]},"errors":false}'],
            ['{"data":{"OCPPMessages":[]},"errors":[]}'],
            ['{"data":[]}'],
            ['{"data":{"OCPPMessages":{}}}'],
            ['{"data":{"OCPPMessages":{"0":{"id":1}}}}'],
            ['{"data":{"OCPPMessages":[[]]}}'],
            ['{"data":{"OCPPMessages":[null]}}'],
            ['{"data":'],
            ['{"data":{"OCPPMessages":[{}],"OCPPMessages":[]}}'],
            ['{"data":{"OCPPMessages":[{}],"\u004fCPPMessages":[]}}'],
            ['{"data":{},"\u0064ata":{"OCPPMessages":[]}}'],
            ['{"data":{"OCPPMessages":[{"id":7,"id":1}]}}'],
            ['{"data":{"OCPPMessages":[{"id":1,"payload":{"status":"Rejected","\u0073tatus":"Accepted"}}]}}'],
            ['{"data":{"OCPPMessages":[]},"padding":"'.str_repeat('x', 2 * 1024 * 1024).'"}'],
        ];
    }

    #[DataProvider('malformedSourceEnvelopes')]
    public function test_maintenance_graph_rejects_ambiguous_json_projection(string $body): void
    {
        config(['csms.graphql_url' => 'http://127.0.0.1:8095/v1/graphql', 'csms.graphql_secret' => str_repeat('x', 64)]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response($body, 200, ['Content-Type' => 'application/json']));
        try {
            app(ConfigurationProbe::class)->graph('query{OCPPMessages(limit:1){id}}', []);
            $this->fail('Malformed source projection accepted.');
        } catch (HttpException $error) {
            $this->assertSame(503, $error->getStatusCode());
        }
        Http::assertSentCount(1);
        $this->assertDatabaseCount('charger_configuration_reads', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_maintenance_graph_preserves_empty_and_nonempty_typed_collections(): void
    {
        config(['csms.graphql_url' => 'http://127.0.0.1:8095/v1/graphql', 'csms.graphql_secret' => str_repeat('x', 64)]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push(['data' => ['OCPPMessages' => []]])
            ->push(['data' => ['OCPPMessages' => [['id' => 1]]]]);
        $probe = app(ConfigurationProbe::class);
        $this->assertSame(['OCPPMessages' => []], $probe->graph('query{OCPPMessages(limit:1){id}}', []));
        $this->assertSame(['OCPPMessages' => [['id' => 1]]], $probe->graph('query{OCPPMessages(limit:1){id}}', []));
        Http::assertSentCount(2);
    }

    public static function invalidMessageProjections(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['missing_request', 'nonlist_request', 'string_request_id', 'relative_request_time',
                'missing_reply', 'nonlist_reply', 'string_reply_id', 'relative_reply_time',
                'wrong_reply_type', 'null_reply_payload'] as $kind) {
                $cases[$protocol.'_'.$kind] = [$protocol, $kind];
            }
        }

        return $cases;
    }

    #[DataProvider('invalidMessageProjections')]
    public function test_malformed_correlated_message_projection_does_not_publish_a_configuration_snapshot(string $protocol, string $kind): void
    {
        $f = $this->fixture($protocol);
        $this->source($protocol);
        $body = ['idempotency_key' => 'message-projection-'.$kind,
            'reason' => 'Verify source-correlated device configuration evidence'];
        $id = $this->postJson($f['path'], $body)->assertCreated()
            ->assertJsonPath('status', 'transport_submitted')->json('id');

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($protocol, $kind) {
            $this->assertStringEndsWith('/graphql', $request->url());
            $query = $request->data()['query'];
            if (str_contains($query, 'ChargingStations')) {
                return Http::response(['data' => [
                    'ChargingStations' => [['id' => 7, 'isOnline' => true, 'protocol' => 'ocpp'.$protocol]],
                ]]);
            }
            $replyQuery = str_contains($query, 'requestMessageId');
            $row = $replyQuery
                ? ['id' => 12, 'type' => 3, 'createdAt' => now()->toISOString(),
                    'payload' => $protocol === '1.6'
                        ? ['configurationKey' => [['key' => 'HeartbeatInterval', 'value' => '30']]]
                        : ['getVariableResult' => [['component' => ['name' => 'OCPPCommCtrlr'],
                            'variable' => ['name' => 'HeartbeatInterval'], 'attributeStatus' => 'Accepted', 'attributeValue' => '30']]]]
                : ['id' => 11, 'createdAt' => now()->toISOString()];
            $data = ['OCPPMessages' => [$row]];
            if ($kind === ($replyQuery ? 'missing_reply' : 'missing_request')) {
                unset($data['OCPPMessages']);
            }
            if ($kind === ($replyQuery ? 'nonlist_reply' : 'nonlist_request')) {
                $data['OCPPMessages'] = ['row' => $row];
            }
            if ($kind === ($replyQuery ? 'string_reply_id' : 'string_request_id')) {
                $data['OCPPMessages'][0]['id'] = '12';
            }
            if ($kind === ($replyQuery ? 'relative_reply_time' : 'relative_request_time')) {
                $data['OCPPMessages'][0]['createdAt'] = 'tomorrow';
            }
            if ($replyQuery && $kind === 'wrong_reply_type') {
                $data['OCPPMessages'][0]['type'] = '3';
            }
            if ($replyQuery && $kind === 'null_reply_payload') {
                $data['OCPPMessages'][0]['payload'] = null;
            }

            return Http::response(['data' => $data]);
        });

        $this->postJson($f['path'].'/'.$id.'/observe')->assertStatus(503);
        $this->assertDatabaseHas('charger_configuration_reads', [
            'id' => $id, 'status' => 'transport_submitted',
            'snapshot_ciphertext' => null, 'observed_at' => null,
        ]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dev/token')
            || str_contains($request->url(), '/ocpp/'));
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public static function observationAuthorityChanges(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['endpoint', 'secret', 'disabled'] as $kind) {
                foreach ([1, 2, 3] as $read) {
                    $cases[] = [$protocol, $kind, $read];
                }
            }
            $cases[] = [$protocol, 'reply_id', 3];
        }

        return $cases;
    }

    #[DataProvider('observationAuthorityChanges')]
    public function test_configuration_observation_rejects_changed_authority_or_nonadvancing_reply(string $protocol, string $kind, int $changeAt): void
    {
        $f = $this->fixture($protocol);
        $this->source($protocol);
        $id = $this->postJson($f['path'], [
            'idempotency_key' => 'observe-authority', 'reason' => 'Inspect synthetic configuration observation',
        ])->assertCreated()->assertJsonPath('status', 'transport_submitted')->json('id');
        $reads = 0;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($protocol, $kind, $changeAt, &$reads) {
            $this->assertSame('http://127.0.0.1:8095/v1/graphql', $request->url());
            if (++$reads === $changeAt) {
                match ($kind) {
                    'endpoint' => config(['csms.graphql_url' => 'http://charging-graphql:8080/v1/graphql']),
                    'secret' => config(['csms.graphql_secret' => str_repeat('y', 64)]),
                    'disabled' => config(['csms.session_bridge_enabled' => false]),
                    default => null,
                };
            }
            $query = $request->data()['query'];
            $data = match (true) {
                str_contains($query, 'ChargingStations') => ['ChargingStations' => [['id' => 7, 'protocol' => $protocol, 'isOnline' => true]]],
                str_contains($query, 'requestMessageId') => ['OCPPMessages' => [[
                    'id' => $kind === 'reply_id' ? 11 : 12, 'type' => 3, 'payload' => [], 'createdAt' => now()->toISOString(),
                ]]],
                default => ['OCPPMessages' => [['id' => 11, 'createdAt' => now()->toISOString()]]],
            };

            return Http::response(['data' => $data]);
        });
        $this->postJson($f['path'].'/'.$id.'/observe')->assertStatus($kind === 'reply_id' ? 409 : 503)
            ->assertJsonMissingPath('snapshot');
        Http::assertSentCount($changeAt);
        $this->assertDatabaseHas('charger_configuration_reads', [
            'id' => $id, 'status' => 'transport_submitted', 'snapshot_ciphertext' => null, 'observed_at' => null,
        ]);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public static function configurationProvenanceCases(): array
    {
        $cases = [];
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['legacy', 'rotated_key', 'replacement', 'late_replacement'] as $change) {
                $cases[] = [$protocol, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('configurationProvenanceCases')]
    public function test_configuration_snapshot_requires_original_dispatch_source(string $protocol, string $change): void
    {
        $f = $this->fixture($protocol);
        $this->source($protocol);
        $id = $this->postJson($f['path'], [
            'idempotency_key' => 'pinned-source', 'reason' => 'Verify original configuration read source',
        ])->assertCreated()->assertJsonPath('status', 'transport_submitted')->json('id');
        $query = DB::table('charger_configuration_reads')->where('id', $id);
        $original = $query->first();
        $this->assertSame(7, $original->source_station_id);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $original->source_authority_fingerprint);
        if ($change === 'legacy') {
            $query->update(['source_station_id' => null, 'source_authority_fingerprint' => null]);
        } elseif ($change === 'rotated_key') {
            config(['csms.graphql_secret' => str_repeat('z', 64)]);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $stations = 0;
        Http::fake(function ($request) use ($protocol, $change, &$stations) {
            $query = $request['query'];
            if (str_contains($query, 'ChargingStations')) {
                $stations++;

                return Http::response(['data' => ['ChargingStations' => [[
                    'id' => $change === 'replacement' || ($change === 'late_replacement' && $stations === 2) ? 8 : 7,
                    'protocol' => $protocol, 'isOnline' => true,
                ]]]]);
            }

            return Http::response(['data' => ['OCPPMessages' => [
                str_contains($query, 'requestMessageId')
                    ? ['id' => 12, 'type' => 3, 'payload' => [], 'createdAt' => now()->toISOString()]
                    : ['id' => 11, 'createdAt' => now()->toISOString()],
            ]]]);
        });
        $this->postJson($f['path'].'/'.$id.'/observe')->assertConflict();
        $this->assertDatabaseHas('charger_configuration_reads', [
            'id' => $id, 'status' => 'transport_submitted', 'snapshot_ciphertext' => null, 'observed_at' => null,
        ]);
        Http::assertSentCount(match ($change) {
            'legacy', 'rotated_key' => 0, 'replacement' => 1, default => 4
        });
        // Restore only synthetic fixture provenance; no production backfill.
        $query->update(['source_station_id' => $original->source_station_id,
            'source_authority_fingerprint' => $original->source_authority_fingerprint]);
        config(['csms.graphql_secret' => str_repeat('x', 64)]);
        $this->source($protocol);
        $this->postJson($f['path'].'/'.$id.'/observe')->assertOk()->assertJsonPath('status', 'source_observed');
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/ocpp/') || str_contains($r->url(), '/dev/token'));
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_uncertain_transport_is_not_replayed_and_source_observation_does_not_dispatch(): void
    {
        $f = $this->fixture();
        $this->source('1.6', true);
        $body = ['idempotency_key' => 'lost', 'reason' => 'Inspect operating settings safely'];
        $id = $this->postJson($f['path'], $body)->assertCreated()->assertJsonPath('status', 'outcome_unknown')->json('id');
        $this->postJson($f['path'], $body)->assertOk()->assertJsonPath('status', 'outcome_unknown');
        Http::assertSentCount(4);
        $this->postJson($f['path'], array_replace($body, ['reason' => 'Changed private operator reason']))->assertConflict();
        $this->postJson($f['path'], array_replace($body, ['idempotency_key' => 'replacement']))->assertConflict();
        Http::assertSentCount(4);
        $this->postJson($f['path'].'/'.$id.'/observe')->assertOk()->assertJsonPath('status', 'source_observed');
        Http::assertSentCount(8);
    }

    public function test_offline_device_error_reply_can_be_observed_without_another_command_or_private_error_text(): void
    {
        $f = $this->fixture();
        $this->source('1.6');
        $id = $this->postJson($f['path'], ['idempotency_key' => 'offline-error', 'reason' => 'Inspect operating settings safely'])->assertCreated()->json('id');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $query = $r->data()['query'];
            $rows = str_contains($query, 'ChargingStations') ? ['ChargingStations' => [['id' => 7, 'isOnline' => false, 'protocol' => 'ocpp1.6']]]
                : ['OCPPMessages' => str_contains($query, 'requestMessageId') ? [['id' => 12, 'createdAt' => now()->toISOString(), 'type' => 4, 'payload' => 'PRIVATE DEVICE ERROR']] : [['id' => 11, 'createdAt' => now()->toISOString()]]];

            return Http::response(['data' => $rows]);
        });
        $this->postJson($f['path'].'/'.$id.'/observe')->assertOk()->assertJsonPath('status', 'device_rejected')->assertJsonPath('snapshot', [])->assertJsonPath('settings_changed', false)->assertDontSee('PRIVATE');
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/ocpp/') || str_contains($r->url(), '/dev/token'));
    }

    public function test_even_another_approved_operations_origin_cannot_receive_the_configuration_token(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            $f = $this->fixture($protocol);
            $this->source($protocol, duringToken: fn () => config(['csms.operations_base_url' => 'http://citrine:8080']));
            $body = ['idempotency_key' => 'origin-drift-'.$protocol, 'reason' => 'Inspect source configuration authority'];
            $id = $this->postJson($f['path'], $body)->assertCreated()->assertJsonPath('status', 'not_dispatched')->json('id');
            config(['csms.operations_base_url' => 'http://127.0.0.1:8080']);
            $this->postJson($f['path'], $body)->assertOk()->assertJsonPath('id', $id);
            Http::assertSentCount(2);
            Http::assertNotSent(fn ($r) => str_contains($r->url(), '/ocpp/') || str_contains($r->url(), 'citrine:8080'));
            $this->assertDatabaseHas('charger_configuration_reads', ['id' => $id, 'status' => 'not_dispatched']);
        }
    }

    public function test_final_source_station_and_credential_drift_block_configuration_reads(): void
    {
        foreach (['1.6', '2.0.1'] as $protocol) {
            foreach (['station', 'credential'] as $change) {
                $f = $this->fixture($protocol);
                config(['csms.operations_auth_mode' => 'development']);
                $issued = false;
                Http::swap(new Factory);
                Http::preventStrayRequests();
                Http::fake(function ($r) use ($protocol, $change, &$issued) {
                    if (str_ends_with($r->url(), '/dev/token')) {
                        $issued = true;

                        return Http::response(['accessToken' => 'synthetic']);
                    }
                    $this->assertStringEndsWith('/graphql', $r->url());
                    if ($issued && $change === 'credential') {
                        config(['csms.operations_auth_mode' => 'oauth2']);
                    }

                    return Http::response(['data' => ['ChargingStations' => [[
                        'id' => $issued && $change === 'station' ? 8 : 7, 'isOnline' => true, 'protocol' => $protocol,
                    ]]]]);
                });
                $body = ['idempotency_key' => 'final-'.$protocol.'-'.$change, 'reason' => 'Review final source and credential'];
                $id = $this->postJson($f['path'], $body)->assertCreated()->assertJsonPath('status', 'not_dispatched')->json('id');
                config(['csms.operations_auth_mode' => 'development']);
                $this->postJson($f['path'], $body)->assertOk()->assertJsonPath('id', $id)->assertJsonPath('status', 'not_dispatched');
                Http::assertSentCount(3);
                Http::assertNotSent(fn ($r) => str_contains($r->url(), '/ocpp/'));
            }
        }
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_current_role_recheck_blocks_dispatch_after_service_token_discovery(): void
    {
        $f = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $this->source('1.6', false, fn () => $admin->forceFill(['role' => 'customer'])->save());
        $this->postJson($f['path'], ['idempotency_key' => 'revoked', 'reason' => 'Inspect operating settings safely'])->assertNotFound();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('charger_configuration_reads', ['status' => 'not_dispatched']);
    }

    public function test_foreign_actors_and_disabled_or_production_adapters_cannot_request_device_reads(): void
    {
        $f = $this->fixture();
        $this->source('1.6');
        $body = ['idempotency_key' => 'forbidden', 'reason' => 'Inspect operating settings safely'];
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->postJson($f['path'], $body)->assertNotFound();
        $this->actingAs($f['owner']);
        config(['csms.configuration_read_enabled' => false]);
        $this->postJson($f['path'], $body)->assertStatus(503);
        config(['csms.configuration_read_enabled' => true]);
        app()->detectEnvironment(fn () => 'production');
        $this->withSession(['_token' => 'configuration-production-csrf'])->postJson($f['path'], $body, ['X-CSRF-TOKEN' => 'configuration-production-csrf'])->assertStatus(503);
        Http::assertNothingSent();
        $this->assertDatabaseCount('charger_configuration_reads', 0);
    }
}
