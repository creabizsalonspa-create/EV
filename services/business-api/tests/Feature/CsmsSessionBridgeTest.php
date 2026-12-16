<?php

namespace Tests\Feature;

use App\Models\ChargerCommand;
use App\Models\Charging\ConnectorMapping;
use App\Models\Charging\Evse;
use App\Models\ChargingSession;
use App\Models\Finance\Invoice;
use App\Models\Finance\TariffVersion;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorConnector;
use App\Models\VendorOps\VendorSite;
use App\Services\CsmsDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CsmsSessionBridgeTest extends TestCase
{
    use RefreshDatabase;

    private string $protocol = '1.6';

    private const KEY = 'fixture-local-event-signing-key-at-least-32';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config(['csms.session_bridge_enabled' => true, 'csms.event_secret' => self::KEY]);
    }

    private function fixture(string $protocol = '1.6'): array
    {
        $this->protocol = $protocol;
        $v = User::factory()->create(['role' => 'vendor']);
        $u = User::factory()->create();
        $s = Station::create(['vendor_id' => $v->id, 'name' => 'Bound simulator', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55, 'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50]);
        DB::table('csms_bindings')->insert(['station_id' => $s->id, 'identifier' => 'ev-test-bridge', 'protocol' => $this->protocol, 'created_at' => now(), 'updated_at' => now()]);
        $r = Reservation::create(['user_id' => $u->id, 'station_id' => $s->id, 'starts_at' => now()->subMinutes(5), 'idempotency_key' => 'fixture']);

        return [$v, $u, $s, $r];
    }

    private function event(int $id, string $type, int $seq, int $meter, array $extra = []): array
    {
        return array_replace(['event_id' => 'evt-'.$id.'-'.$seq, 'session_id' => $id, 'identifier' => 'ev-test-bridge', 'protocol' => $this->protocol, 'transaction_id' => '123', 'type' => $type, 'sequence' => $seq, 'meter_wh' => $meter, 'occurred_at' => now()->addSeconds($seq)->toIso8601String()], $extra);
    }

    private function send(array $event, ?string $timestamp = null, ?string $key = null)
    {
        return $this->sendRaw(json_encode($event, JSON_THROW_ON_ERROR), timestamp: $timestamp, key: $key);
    }

    private function sendRaw(string $raw, string $query = '', ?string $timestamp = null, ?string $key = null)
    {
        $ts = $timestamp ?? (string) now()->timestamp;

        return $this->call('POST', '/api/internal/csms/events'.$query, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_EV_TIMESTAMP' => $ts, 'HTTP_X_EV_SIGNATURE' => hash_hmac('sha256', $ts.'.'.$raw, $key ?? self::KEY)], $raw);
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_signed_event_uses_only_exact_unambiguous_json_body_for_meter_and_billing(string $protocol): void
    {
        [, $customer, , $reservation] = $this->fixture($protocol);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $this->send($this->event($session->id, 'started', 0, 1000))->assertOk();
        $end = $this->event($session->id, 'ended', 1, 3500);
        $raw = json_encode($end, JSON_THROW_ON_ERROR);
        $missing = $end;
        unset($missing['meter_wh']);
        $this->sendRaw(json_encode($missing, JSON_THROW_ON_ERROR), '?meter_wh=3500')->assertUnprocessable();
        foreach ([
            '{"meter_wh":1,'.substr($raw, 1),
            '{"meter\u005fwh":1,'.substr($raw, 1),
            str_replace('"meter_wh":3500', '"meter_wh":"3500"', $raw),
            str_replace('"meter_wh":3500', '"meter_wh":3500.0', $raw),
            str_replace('"meter_wh":3500', '"meter_wh":true', $raw),
            '['.$raw.']',
            substr($raw, 0, -1),
        ] as $invalid) {
            $this->sendRaw($invalid)->assertUnprocessable();
        }
        $this->assertDatabaseCount('csms_inbox_events', 1);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertSame('charging', $session->fresh()->status);
        $this->assertSame(0, (int) $session->fresh()->energy_wh);
        $this->sendRaw($raw, '?meter_wh=999999')->assertOk()->assertJsonPath('energy_wh', 2500);
        $this->sendRaw($raw)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('csms_inbox_events', 2);
    }

    #[TestWith(['1.6', 'missing_token'])]
    #[TestWith(['2.0.1', 'missing_token'])]
    #[TestWith(['1.6', 'replacement_token'])]
    #[TestWith(['2.0.1', 'replacement_token'])]
    #[TestWith(['1.6', 'partial_authority'])]
    #[TestWith(['2.0.1', 'partial_authority'])]
    #[TestWith(['1.6', 'foreign_stop_reservation'])]
    #[TestWith(['2.0.1', 'foreign_stop_reservation'])]
    public function test_dispatch_fences_changed_session_intent_before_credential_fetch(string $protocol, string $change): void
    {
        config(['csms.simulator_enabled' => true, 'csms.remote_authorization_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake();
        [$vendor, $customer, $station, $reservation] = $this->fixture($protocol);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::where('reservation_id', $reservation->id)->firstOrFail();
        $link = DB::table('csms_session_links')->where('charging_session_id', $session->id)->first();
        $command = ChargerCommand::findOrFail($link->start_command_id);
        $original = $command->payload;
        if ($change === 'foreign_stop_reservation') {
            $this->send($this->event($session->id, 'started', 0, 1000))->assertOk();
            $this->postJson('/api/charging-sessions/'.$session->id.'/csms-stop')->assertAccepted();
            $command = ChargerCommand::findOrFail(DB::table('csms_session_links')->where('id', $link->id)->value('stop_command_id'));
            $foreign = Station::create(['vendor_id' => $vendor->id, 'name' => 'Foreign stop fixture',
                'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25,
                'longitude' => 55, 'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50]);
            $reservation->update(['station_id' => $foreign->id]);
        } elseif ($change === 'partial_authority') {
            DB::table('csms_session_links')->where('id', $link->id)
                ->update(['remote_token_digest' => hash('sha256', $original['id_token'])]);
        } else {
            $command->update(['payload' => array_replace($original, [
                'id_token' => $change === 'missing_token' ? null : 'EV-SIM-999999',
            ])]);
        }
        $result = app(CsmsDispatcher::class)->dispatch($command->id);
        $this->assertSame('pending', $result->status);
        $this->assertSame('pre_dispatch_source_lineage_changed', $result->failure_code);
        // Even restoring the original local data cannot silently retry a fenced intent.
        if ($change === 'foreign_stop_reservation') {
            $reservation->update(['station_id' => $station->id]);
        } elseif ($change === 'partial_authority') {
            DB::table('csms_session_links')->where('id', $link->id)->update(['remote_token_digest' => null]);
        } else {
            $command->update(['payload' => $original]);
        }
        $this->assertSame('pending', app(CsmsDispatcher::class)->dispatch($command->id)->status);
        Http::assertNothingSent();
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertSame($change === 'foreign_stop_reservation' ? 'stopping' : 'pending_start', $session->fresh()->status);
    }

    public function test_source_event_requires_explicit_absolute_time_and_preserves_existing_clock_tolerance(): void
    {
        [$vendor, $customer, $station, $reservation] = $this->fixture();
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $event = $this->event($session->id, 'started', 0, 1000);
        foreach ([now()->format('Y-m-d H:i:s'), now()->format('Y-m-d\TH:i:s'), now()->addMinutes(6)->toIso8601String()] as $invalid) {
            $this->send(array_replace($event, ['occurred_at' => $invalid]))->assertStatus(422);
            $this->assertDatabaseCount('csms_inbox_events', 0);
            $this->assertSame('pending_start', $session->fresh()->status);
            $this->assertDatabaseCount('finance_invoices', 0);
        }
        $this->send(array_replace($event, ['occurred_at' => now()->addMinute()->toIso8601String()]))->assertOk();
        $this->assertSame('charging', $session->fresh()->status);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_correlated_source_meters_finalize_one_invoice_and_replay_cannot_double_bill(string $protocol): void
    {
        [$v,$u,$station,$r] = $this->fixture($protocol);
        TariffVersion::create(['station_id' => $station->id, 'created_by' => $v->id, 'rate_minor_per_kwh' => 125, 'tax_bps' => 500, 'commission_bps' => 0, 'currency' => 'AED', 'minor_units' => 2, 'effective_from' => now()->subMinute()]);
        $this->actingAs($u)->postJson('/api/reservations/'.$r->id.'/csms-start')->assertAccepted()->assertJsonPath('session.status', 'pending_start');
        $s = ChargingSession::first();
        $this->getJson('/api/reservations')->assertOk()->assertJsonPath('data.0.csms_bound', true);
        $this->getJson('/api/simulations')->assertOk()->assertJsonPath('data.0.csms_linked', true)->assertJsonPath('data.0.evidence', 'SIMULATED_CSMS')->assertJsonPath('data.0.start_command_status', 'pending');
        $this->postJson('/api/reservations/'.$r->id.'/csms-start')->assertAccepted();
        $this->assertDatabaseCount('charger_commands', 1);
        $this->send($this->event($s->id, 'started', 0, 1000))->assertOk()->assertJsonPath('status', 'charging');
        $this->send($this->event($s->id, 'meter', 1, 2500))->assertOk()->assertJsonPath('energy_wh', 1500);
        $this->send($this->event($s->id, 'meter', 1, 2500))->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->postJson('/api/charging-sessions/'.$s->id.'/csms-stop')->assertAccepted()->assertJsonPath('session.status', 'stopping');
        $this->postJson('/api/charging-sessions/'.$s->id.'/csms-stop')->assertAccepted();
        $this->assertDatabaseCount('charger_commands', 2);
        $this->assertDatabaseCount('finance_invoices', 0);
        $end = $this->event($s->id, 'ended', 2, 3500);
        $this->send($end)->assertOk()->assertJsonPath('energy_wh', 2500);
        $this->send($end)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->assertDatabaseCount('finance_invoices', 1);
        $invoice = Invoice::first();
        $this->assertSame(313, $invoice->subtotal_minor);
        $this->assertSame(16, $invoice->tax_minor);
        $this->assertSame(329, $invoice->total_minor);
        $this->assertSame('stopped', $s->fresh()->status);
        $this->assertSame(313, $s->fresh()->total_minor);
        $this->send($this->event($s->id, 'meter', 3, 4000))->assertConflict();
        $this->assertSame(2500, $s->fresh()->energy_wh);
        $proofPath = '/api/finance/invoices/'.$invoice->id.'/source-evidence';
        $this->getJson($proofPath)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('kind', 'OCPP_SIMULATOR')->assertJsonPath('source_verified', true)->assertJsonPath('protocol', 'OCPP '.$protocol)->assertJsonPath('energy_wh', 2500)->assertJsonPath('physical_charging_verified', false)->assertJsonCount(2, 'proofs');
        $this->actingAs($v)->getJson($proofPath)->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson($proofPath)->assertOk();
        $this->actingAs(User::factory()->create())->getJson($proofPath)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'vendor']))->getJson($proofPath)->assertNotFound();
        $endReceipt = DB::table('csms_inbox_events')->where('type', 'ended')->first();
        DB::table('csms_inbox_events')->where('id', $endReceipt->id)->update(['fingerprint' => 'malformed-receipt']);
        $this->actingAs($u)->getJson($proofPath)->assertOk()->assertJsonPath('source_verified', false)->assertJsonPath('status', 'requires_review')->assertJsonCount(0, 'proofs');
        DB::table('csms_inbox_events')->where('id', $endReceipt->id)->update(['fingerprint' => $endReceipt->fingerprint]);
        DB::table('csms_inbox_events')->where('type', 'ended')->update(['outcome' => 'stale']);
        $this->actingAs($u)->getJson($proofPath)->assertOk()->assertJsonPath('source_verified', false)->assertJsonPath('status', 'requires_review')->assertJsonCount(0, 'proofs');
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_payments', 0);

    }

    public function test_signed_ocpp16_events_reject_transaction_identity_aliases_before_state_or_billing(): void
    {
        [, $customer, , $reservation] = $this->fixture('1.6');
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')
            ->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $base = $this->event($session->id, 'started', 0, 1000);
        foreach (['00123', '+123', '2147483648', '-1', '1e2'] as $alias) {
            $this->send(array_replace($base, ['transaction_id' => $alias]))
                ->assertUnprocessable();
            $this->assertSame('pending_start', $session->fresh()->status);
            $this->assertDatabaseCount('csms_inbox_events', 0);
            $this->assertDatabaseCount('finance_invoices', 0);
        }
        $this->send($base)->assertOk()->assertJsonPath('status', 'charging');
        $this->assertDatabaseHas('csms_session_links', [
            'charging_session_id' => $session->id, 'transaction_id' => '123',
        ]);
        $this->assertDatabaseCount('csms_inbox_events', 1);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_signature_replay_window_binding_and_transaction_conflicts_are_rejected(): void
    {
        [$v,$u,$s,$r] = $this->fixture();
        $this->actingAs($u)->postJson('/api/reservations/'.$r->id.'/csms-start')->assertAccepted();
        $id = ChargingSession::first()->id;
        $started = $this->event($id, 'started', 0, 1000);
        $this->send($started, key: 'wrong-key')->assertUnauthorized();
        $this->send($started, timestamp: (string) (now()->timestamp - 301))->assertUnauthorized();
        $this->send($started + [], key: self::KEY)->assertOk();
        $this->send($this->event($id, 'meter', 1, 2000, ['identifier' => 'ev-test-different']))->assertConflict();
        $this->send($this->event($id, 'meter', 1, 2000, ['transaction_id' => '456']))->assertConflict();
        $this->send($this->event($id, 'meter', 1, 500))->assertConflict();
        $this->send($this->event($id, 'meter', 1, 2000))->assertOk();
        $this->send($this->event($id, 'meter', 1, 2500))->assertConflict();
        $this->assertDatabaseCount('csms_inbox_events', 2);
    }

    public function test_only_owner_can_start_and_legacy_mutation_cannot_override_csms_energy(): void
    {
        [$v,$u,$s,$r] = $this->fixture();
        $other = User::factory()->create();
        $this->actingAs($other)->postJson('/api/reservations/'.$r->id.'/csms-start')->assertNotFound();
        $this->actingAs($u)->postJson('/api/reservations/'.$r->id.'/csms-start')->assertAccepted();
        $id = ChargingSession::first()->id;
        $this->send($this->event($id, 'started', 0, 1000))->assertOk();
        $this->actingAs($v)->putJson('/api/simulations/'.$id.'/meter', ['energy_wh' => 999])->assertConflict();
        $this->actingAs($u)->postJson('/api/simulations/'.$id.'/stop')->assertConflict();
        $this->actingAs($other)->postJson('/api/charging-sessions/'.$id.'/csms-stop')->assertNotFound();
        $this->postJson('/api/simulations/'.$id.'/stop')->assertNotFound();
        $this->putJson('/api/simulations/'.$id.'/meter', ['energy_wh' => 999])->assertNotFound();
        $this->assertSame(0, ChargingSession::first()->energy_wh);
    }

    public function test_missing_start_future_meter_stale_order_and_unknown_start_are_not_invoiced(): void
    {
        [$v,$u,$station,$r] = $this->fixture();
        $this->actingAs($u)->postJson('/api/reservations/'.$r->id.'/csms-start')->assertAccepted();
        $id = ChargingSession::first()->id;
        $this->postJson('/api/charging-sessions/'.$id.'/csms-stop')->assertConflict();
        $this->send($this->event($id, 'ended', 2, 3000))->assertConflict();
        $this->send($this->event($id, 'started', 0, 1000, ['occurred_at' => now()->addMinutes(10)->toIso8601String()]))->assertUnprocessable();
        $this->send($this->event($id, 'started', 0, 1000))->assertOk();
        $this->send($this->event($id, 'meter', 3, 3000))->assertOk();
        $this->send($this->event($id, 'meter', 1, 1500))->assertOk()->assertJsonPath('outcome', 'stale');
        $this->assertSame(2000, ChargingSession::first()->energy_wh);
        $this->assertDatabaseCount('finance_invoices', 0);
        $r->update(['starts_at' => now()->subHours(2)]);
        $new = Reservation::create(['station_id' => $station->id, 'user_id' => $u->id, 'starts_at' => now()->subMinutes(5), 'idempotency_key' => 'second']);
        $this->postJson('/api/reservations/'.$new->id.'/csms-start')->assertConflict();
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_signed_inbox_refuses_rebound_station_identity_and_source_before_meter_reconciliation(string $protocol): void
    {
        [, $customer, $station, $reservation] = $this->fixture($protocol);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $started = $this->event($session->id, 'started', 0, 1000);
        $original = DB::table('csms_bindings')->where('station_id', $station->id)->first();

        DB::table('csms_bindings')->where('id', $original->id)
            ->update(['identifier' => 'ev-test-repointed-identity']);
        $this->send($started)->assertConflict();
        $this->assertDatabaseCount('csms_inbox_events', 0);
        $this->assertSame('pending_start', $session->fresh()->status);
        $this->assertDatabaseCount('finance_invoices', 0);

        DB::table('csms_bindings')->where('id', $original->id)
            ->update(['identifier' => $original->identifier]);
        $this->send($started)->assertOk()->assertJsonPath('outcome', 'applied');
        $this->assertSame('charging', $session->fresh()->status);

        $meter = $this->event($session->id, 'meter', 1, 2000);
        $station->update(['source' => 'partner']);
        $this->send($meter)->assertConflict();
        $this->assertDatabaseCount('csms_inbox_events', 1);
        $this->assertSame(0, (int) $session->fresh()->energy_wh);
        $this->assertDatabaseCount('finance_invoices', 0);

        $station->update(['source' => 'simulator']);
        $this->send($meter)->assertOk()->assertJsonPath('outcome', 'applied');
        $this->assertSame(1000, (int) $session->fresh()->energy_wh);
        $this->assertDatabaseCount('charger_commands', 1);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_signed_meter_receipt_rejects_canonical_charger_owner_transfer_and_recovers_with_original_owner(string $protocol): void
    {
        [$owner, $customer, $station, $reservation] = $this->fixture($protocol);
        $company = VendorCompany::create([
            'owner_id' => $owner->id, 'legal_name' => 'CSMS source event owner',
            'country' => 'AE', 'trade_license_number' => 'SIMULATOR-ONLY',
            'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'approved',
        ]);
        $site = VendorSite::create([
            'company_id' => $company->id, 'station_id' => $station->id,
            'name' => 'CSMS event site', 'country' => 'AE',
            'timezone' => 'Asia/Dubai', 'address' => 'Synthetic',
            'latitude' => 25, 'longitude' => 55,
        ]);
        $charger = VendorCharger::create([
            'company_id' => $company->id, 'site_id' => $site->id,
            'asset_reference' => 'EVENT-OWNER', 'manufacturer' => 'Synthetic',
            'model' => 'CSMS receipt fixture', 'source' => 'simulator',
            'ocpp_protocol' => $protocol,
        ]);
        // The legacy simulator start gate requires exactly one operated
        // physical inventory connector on the newly claimed site.
        VendorConnector::create([
            'charger_id' => $charger->id, 'connector_number' => 1,
            'connector_type' => 'CCS2', 'max_power_kw' => 50,
        ]);
        DB::table('csms_bindings')->where('station_id', $station->id)
            ->update(['vendor_charger_id' => $charger->id]);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $this->send($this->event($session->id, 'started', 0, 1000))->assertOk();
        $event = $this->event($session->id, 'meter', 1, 2000);
        $newOwner = User::factory()->create(['role' => 'vendor']);
        $company->update(['owner_id' => $newOwner->id]);
        $this->send($event)->assertConflict();
        $this->assertDatabaseCount('csms_inbox_events', 1);
        $this->assertSame(0, (int) $session->fresh()->energy_wh);
        $this->assertDatabaseCount('finance_invoices', 0);

        $company->update(['owner_id' => $owner->id]);
        $this->send($event)->assertOk()->assertJsonPath('outcome', 'applied');
        $this->assertSame(1000, (int) $session->fresh()->energy_wh);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_terminal_receipt_requires_canonical_connector_digest_before_billing(string $protocol): void
    {
        [$owner, $customer, $station, $reservation] = $this->fixture($protocol);
        $company = VendorCompany::create([
            'owner_id' => $owner->id, 'legal_name' => 'Mapped source fixture',
            'country' => 'AE', 'trade_license_number' => 'SIMULATOR-ONLY',
            'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'approved',
        ]);
        $site = VendorSite::create([
            'company_id' => $company->id, 'station_id' => $station->id,
            'name' => 'Mapped source site', 'country' => 'AE',
            'timezone' => 'Asia/Dubai', 'address' => 'Synthetic',
            'latitude' => 25, 'longitude' => 55,
        ]);
        $charger = VendorCharger::create([
            'company_id' => $company->id, 'site_id' => $site->id,
            'asset_reference' => 'MAPPED-EVENT', 'manufacturer' => 'Synthetic',
            'model' => 'CSMS receipt fixture', 'source' => 'simulator',
            'ocpp_protocol' => $protocol,
        ]);
        $connector = VendorConnector::create([
            'charger_id' => $charger->id, 'connector_number' => 1,
            'connector_type' => 'CCS2', 'max_power_kw' => 50,
        ]);
        $binding = DB::table('csms_bindings')->where('station_id', $station->id)->firstOrFail();
        DB::table('csms_bindings')->where('id', $binding->id)->update(['vendor_charger_id' => $charger->id]);
        $number = $protocol === '1.6' ? 0 : 1;
        $evse = Evse::create([
            'charger_id' => $charger->id, 'number' => 1, 'mode' => 'csms',
            'binding_id' => $binding->id, 'source_evse_number' => $number,
        ]);
        $digest = hash('sha256', $binding->id.':'.$number.':1');
        $map = ConnectorMapping::create([
            'station_id' => $station->id, 'evse_id' => $evse->id,
            'connector_id' => $connector->id, 'source_connector_number' => 1,
            'source_target_key' => $digest,
        ]);
        $reservation->update(['charging_evse_id' => $evse->id, 'connector_mapping_id' => $map->id]);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $target = ['source_evse_number' => $number, 'source_connector_number' => 1];
        $start = $this->event($session->id, 'started', 0, 1000, $target);
        $this->send($start)->assertOk();
        $end = $this->event($session->id, 'ended', 1, 3500, $target);
        foreach ([null, str_repeat('f', 64)] as $invalid) {
            $map->update(['source_target_key' => $invalid]);
            $this->send($end)->assertConflict();
            $this->send($start)->assertConflict();
            $this->assertDatabaseCount('csms_inbox_events', 1);
            $this->assertDatabaseCount('finance_invoices', 0);
            $this->assertSame('charging', $session->fresh()->status);
            $this->assertSame(0, (int) $session->fresh()->energy_wh);
        }
        $map->update(['source_target_key' => $digest]);
        $this->send($end)->assertOk()->assertJsonPath('outcome', 'applied');
        $this->send($end)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('csms_inbox_events', 2);
        $this->assertSame(2500, (int) $session->fresh()->energy_wh);
    }

    #[TestWith(['1.6', 'expire'])]
    #[TestWith(['2.0.1', 'expire'])]
    #[TestWith(['1.6', 'rotate'])]
    #[TestWith(['2.0.1', 'rotate'])]
    public function test_signed_terminal_receipt_rechecks_authority_after_session_lock(string $protocol, string $change): void
    {
        [, $customer, , $reservation] = $this->fixture($protocol);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $this->send($this->event($session->id, 'started', 0, 1000))->assertOk();
        $end = $this->event($session->id, 'ended', 1, 3500);
        $mutated = false;
        $sessionReads = 0;
        DB::listen(function ($query) use (&$mutated, &$sessionReads, $change) {
            // The third charging_sessions SELECT is the final session lock:
            // hint, link-correlated read, then the write-boundary lock.
            if (! $mutated && str_contains(strtolower($query->sql), 'select')
                && str_contains($query->sql, 'charging_sessions')
                && ++$sessionReads === 3) {
                $mutated = true;
                if ($change === 'expire') {
                    $this->travel(301)->seconds();
                } else {
                    config(['csms.event_secret' => str_repeat('r', 64)]);
                }
            }
        });
        try {
            $this->send($end)->assertUnauthorized();
            $this->assertTrue($mutated, 'The simulated lock-boundary change must occur.');
            $this->assertDatabaseCount('csms_inbox_events', 1);
            $this->assertDatabaseCount('finance_invoices', 0);
            $this->assertSame('charging', $session->fresh()->status);
            $this->assertSame(0, (int) $session->fresh()->energy_wh);

            // The unchanged receipt can be signed afresh by current authority.
            $key = $change === 'rotate' ? str_repeat('r', 64) : self::KEY;
            $this->send($end, key: $key)->assertOk()->assertJsonPath('outcome', 'applied');
            $this->send($end, key: $key)->assertOk()->assertJsonPath('outcome', 'duplicate');
            $this->assertDatabaseCount('finance_invoices', 1);
            $this->assertDatabaseCount('csms_inbox_events', 2);
            $this->assertSame(2500, (int) $session->fresh()->energy_wh);
            $this->assertSame('stopped', $session->fresh()->status);
        } finally {
            config(['csms.event_secret' => self::KEY]);
            $this->travelBack();
        }
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_new_meter_and_terminal_events_require_coherent_retained_baseline(string $protocol): void
    {
        [, $customer, , $reservation] = $this->fixture($protocol);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $this->send($this->event($session->id, 'started', 0, 1000))->assertOk();
        $this->send($this->event($session->id, 'meter', 1, 1500))->assertOk()
            ->assertJsonPath('energy_wh', 500);
        $link = DB::table('csms_session_links')->where('charging_session_id', $session->id)->firstOrFail();
        $meter = $this->event($session->id, 'meter', 2, 2000);
        $end = $this->event($session->id, 'ended', 2, 3500);

        foreach ([
            ['meter_start_wh' => null],
            ['last_meter_wh' => null],
            ['meter_start_wh' => 1600],
            ['last_meter_wh' => 1400],
            ['last_event_at' => null],
        ] as $change) {
            DB::table('csms_session_links')->where('id', $link->id)->update($change);
            $this->send($meter)->assertConflict();
            $this->send($end)->assertConflict();
            $this->assertDatabaseCount('csms_inbox_events', 2);
            $this->assertDatabaseCount('finance_invoices', 0);
            $this->assertSame('charging', $session->fresh()->status);
            $this->assertSame(500, (int) $session->fresh()->energy_wh);
            DB::table('csms_session_links')->where('id', $link->id)->update([
                'meter_start_wh' => $link->meter_start_wh,
                'last_meter_wh' => $link->last_meter_wh,
                'last_event_at' => $link->last_event_at,
            ]);
        }
        $session->update(['energy_wh' => 1]);
        $this->send($end)->assertConflict();
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertSame(1, (int) $session->fresh()->energy_wh);

        $session->update(['energy_wh' => 500]);
        $this->send($end)->assertOk()->assertJsonPath('outcome', 'applied')
            ->assertJsonPath('energy_wh', 2500);
        $this->send($end)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->assertDatabaseCount('csms_inbox_events', 3);
        $this->assertDatabaseCount('finance_invoices', 1);
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_historical_transaction_identity_cannot_be_reassigned_to_new_session(string $protocol): void
    {
        [, $customer, $station, $reservation] = $this->fixture($protocol);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $first = ChargingSession::where('reservation_id', $reservation->id)->firstOrFail();
        $this->send($this->event($first->id, 'started', 0, 1000))->assertOk();
        $end = $this->event($first->id, 'ended', 1, 3500);
        $this->send($end)->assertOk();
        $this->assertDatabaseCount('finance_invoices', 1);
        $reservation->update(['starts_at' => now()->subHours(2)]);

        $secondReservation = Reservation::create([
            'station_id' => $station->id, 'user_id' => $customer->id,
            'starts_at' => now()->subMinutes(5), 'idempotency_key' => 'next-source-transaction',
        ]);
        $this->postJson('/api/reservations/'.$secondReservation->id.'/csms-start')->assertAccepted();
        $second = ChargingSession::where('reservation_id', $secondReservation->id)->firstOrFail();
        $conflict = $this->event($second->id, 'started', 0, 4000);
        $this->send($conflict)->assertConflict()
            ->assertJsonPath('message', 'Source transaction is already linked to another charging session.');
        $this->assertDatabaseCount('csms_inbox_events', 2);
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseHas('csms_session_links', [
            'charging_session_id' => $first->id, 'transaction_id' => '123',
        ]);
        $this->assertDatabaseHas('csms_session_links', [
            'charging_session_id' => $second->id, 'transaction_id' => null, 'last_sequence' => -1,
        ]);
        $this->assertSame('pending_start', $second->fresh()->status);
        $this->assertSame(0, (int) $second->fresh()->energy_wh);

        // Rejected evidence has not consumed the second session's event ID.
        $this->send(array_replace($conflict, ['transaction_id' => '456']))->assertOk()
            ->assertJsonPath('outcome', 'applied');
        $secondEnd = $this->event($second->id, 'ended', 1, 5000, ['transaction_id' => '456']);
        $this->send($secondEnd)->assertOk()->assertJsonPath('energy_wh', 1000);
        $this->send($secondEnd)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->send($end)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->assertDatabaseCount('finance_invoices', 2);
        $this->assertDatabaseCount('csms_inbox_events', 4);
        $this->assertSame(2500, (int) $first->fresh()->energy_wh);
    }

    #[TestWith(['1.6'])]
    #[TestWith(['2.0.1'])]
    public function test_unseen_historical_terminal_and_contradictory_meter_receipts_require_review(string $protocol): void
    {
        [, $customer, , $reservation] = $this->fixture($protocol);
        $this->actingAs($customer)->postJson('/api/reservations/'.$reservation->id.'/csms-start')->assertAccepted();
        $session = ChargingSession::firstOrFail();
        $this->send($this->event($session->id, 'started', 0, 1000))->assertOk();
        $this->send($this->event($session->id, 'meter', 3, 3000))->assertOk();
        $historical = $this->event($session->id, 'meter', 1, 1500);
        foreach ([
            ['type' => 'ended'], ['type' => 'started'],
            ['meter_wh' => 999], ['meter_wh' => 3001],
            ['occurred_at' => now()->subSecond()->toIso8601String()],
            ['occurred_at' => now()->addSeconds(4)->toIso8601String()],
        ] as $patch) {
            $this->send(array_replace($historical, $patch))->assertConflict();
            $this->assertDatabaseCount('csms_inbox_events', 2);
            $this->assertDatabaseCount('finance_invoices', 0);
            $this->assertSame('charging', $session->fresh()->status);
            $this->assertSame(2000, (int) $session->fresh()->energy_wh);
        }
        $this->send($historical)->assertOk()->assertJsonPath('outcome', 'stale');
        $this->send($historical)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $end = $this->event($session->id, 'ended', 4, 3500);
        $this->send($end)->assertOk()->assertJsonPath('outcome', 'applied');
        $this->send($end)->assertOk()->assertJsonPath('outcome', 'duplicate');
        $this->send($this->event($session->id, 'ended', 2, 2500))->assertConflict();
        $this->assertDatabaseCount('csms_inbox_events', 4);
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertSame('stopped', $session->fresh()->status);
        $this->assertSame(2500, (int) $session->fresh()->energy_wh);
    }

    public function test_disabled_or_production_bridge_never_accepts_events(): void
    {
        config(['csms.session_bridge_enabled' => false]);
        $this->send(['event_id' => 'none'])->assertStatus(503);
    }
}
