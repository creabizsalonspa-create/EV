<?php

namespace Tests\Feature;

use App\Models\OcpiRecord;
use App\Services\Ocpi\CdrSessionClaims;
use App\Services\Ocpi\RecordNormalizer;
use App\Services\Ocpi\RecordSynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CreatesSandboxRoaming;
use Tests\TestCase;

class OcpiRoamingSourceIntegrityTest extends TestCase
{
    use CreatesSandboxRoaming, RefreshDatabase;

    #[TestWith(['command_hash'])]
    #[TestWith(['command_actor'])]
    #[TestWith(['source_hash'])]
    #[TestWith(['source_projection'])]
    #[TestWith(['source_clock'])]
    #[TestWith(['future_source_clock'])]
    #[TestWith(['before_consent'])]
    #[TestWith(['after_consent_expiry'])]
    public function test_invalid_stored_evidence_cannot_release_capacity_or_adopt_final_source(string $kind): void
    {
        [, $driver, $other, $provider, $location] = $this->fixture();
        [$id] = $this->start($driver, $location);
        $order = DB::table('ocpi_roaming_orders')->find($id);
        $raw = $this->sourceSessionFixture($provider, $order, $this->writes[0]['body'], 'COMPLETED');
        app(RecordSynchronizer::class)->ingest($provider, 'sessions', [$raw]);
        $session = OcpiRecord::where('module', 'sessions')->firstOrFail();
        $command = DB::table('ocpi_roaming_commands')->where('order_id', $id)->first();
        [$table, $key, $field, $value, $original] = match ($kind) {
            'command_hash' => ['ocpi_roaming_commands', $command->id, 'intent_hash', str_repeat('a', 64), $command->intent_hash],
            'command_actor' => ['ocpi_roaming_commands', $command->id, 'actor_id', $other->id, $command->actor_id],
            'source_hash' => ['ocpi_records', $session->id, 'content_hash', str_repeat('a', 64), $session->content_hash],
            'source_projection' => ['ocpi_records', $session->id, 'normalized', json_encode(array_replace($session->normalized, ['energy_kwh' => '99']), JSON_THROW_ON_ERROR), $session->getRawOriginal('normalized')],
            'source_clock' => ['ocpi_records', $session->id, 'received_at', now()->subDay(), $session->getRawOriginal('received_at')],
            'future_source_clock' => ['ocpi_records', $session->id, 'received_at', now()->addDay(), $session->getRawOriginal('received_at')],
            'before_consent' => ['ocpi_roaming_commands', $command->id, 'attempted_at', now()->subDay(), $command->attempted_at],
            'after_consent_expiry' => ['ocpi_roaming_orders', $order->id, 'expires_at', now()->subDay(), $order->expires_at],
        };
        DB::table($table)->where('id', $key)->update([$field => $value]);
        $url = '/api/roaming/sandbox-orders/'.$id.'/reconcile';
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'start_accepted')->assertJsonPath('reconciliation_state', 'requires_review');
        $held = DB::table('ocpi_roaming_orders')->find($id);
        $this->assertNotNull($held->active_target_key);
        $this->assertNull($held->source_session_record_id);
        DB::table($table)->where('id', $key)->update([$field => $original]);
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_completed')->assertJsonPath('energy_wh', 10);
        $this->assertNull(DB::table('ocpi_roaming_orders')->find($id)->active_target_key);
        $this->assertCount(2, $this->writes);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
    }

    public function test_malformed_legacy_receipt_or_attempt_clock_requires_review(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('PostgreSQL timestamp columns reject malformed legacy clock strings.');
        }
        [, $driver, , $provider, $location] = $this->fixture();
        [$id] = $this->start($driver, $location);
        $order = DB::table('ocpi_roaming_orders')->find($id);
        $raw = $this->sourceSessionFixture($provider, $order, $this->writes[0]['body'], 'COMPLETED');
        app(RecordSynchronizer::class)->ingest($provider, 'sessions', [$raw]);
        $session = OcpiRecord::where('module', 'sessions')->firstOrFail();
        $command = DB::table('ocpi_roaming_commands')->where('order_id', $id)->first();
        $url = '/api/roaming/sandbox-orders/'.$id.'/reconcile';
        foreach ([
            ['ocpi_roaming_commands', $command->id, 'attempted_at', $command->attempted_at],
            ['ocpi_records', $session->id, 'received_at', $session->getRawOriginal('received_at')],
        ] as [$table, $key, $field, $original]) {
            foreach (['not-a-clock', 'yesterday', '2026-02-30 12:00:00'] as $invalid) {
                DB::table($table)->where('id', $key)->update([$field => $invalid]);
                $this->postJson($url)->assertOk()->assertJsonPath('state', 'start_accepted')
                    ->assertJsonPath('reconciliation_state', 'requires_review');
                $held = DB::table('ocpi_roaming_orders')->find($id);
                $this->assertNotNull($held->active_target_key);
                $this->assertNull($held->source_session_record_id);
            }
            DB::table($table)->where('id', $key)->update([$field => $original]);
        }
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_completed');
        $this->assertNull(DB::table('ocpi_roaming_orders')->find($id)->active_target_key);
        $this->assertCount(2, $this->writes);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
    }

    public function test_backward_source_lifecycle_cannot_replace_observed_active_state(): void
    {
        [, $driver, , $provider, $location] = $this->fixture();
        [$id] = $this->start($driver, $location);
        $order = DB::table('ocpi_roaming_orders')->find($id);
        $raw = $this->sourceSessionFixture($provider, $order, $this->writes[0]['body']);
        $service = app(RecordSynchronizer::class);
        $service->ingest($provider, 'sessions', [$raw]);
        $url = '/api/roaming/sandbox-orders/'.$id.'/reconcile';
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_active')
            ->assertJsonPath('source_status', 'ACTIVE')->assertJsonPath('energy_wh', 10);
        $active = DB::table('ocpi_roaming_orders')->find($id);
        $this->travel(1)->seconds();
        $raw['last_updated'] = now()->toISOString();
        $raw['status'] = 'PENDING';
        $service->ingest($provider, 'sessions', [$raw]);
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_active')
            ->assertJsonPath('source_status', 'ACTIVE')->assertJsonPath('reconciliation_state', 'requires_review')
            ->assertJsonPath('energy_wh', 10)->assertJsonPath('can_stop', false);
        $held = DB::table('ocpi_roaming_orders')->find($id);
        $this->assertSame($active->source_session_hash, $held->source_session_hash);
        $this->assertSame($active->active_target_key, $held->active_target_key);
        $this->travel(1)->seconds();
        $raw['last_updated'] = now()->toISOString();
        $raw['status'] = 'ACTIVE';
        $raw['kwh'] = '0.02';
        $service->ingest($provider, 'sessions', [$raw]);
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_active')
            ->assertJsonPath('source_status', 'ACTIVE')->assertJsonPath('energy_wh', 20)
            ->assertJsonPath('can_stop', true);
        $this->assertCount(2, $this->writes);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    public function test_disputed_active_source_can_be_stopped_but_terminal_timing_cannot_release_capacity(): void
    {
        [, $driver, , $provider, $location] = $this->fixture();
        [$id] = $this->start($driver, $location);
        $order = DB::table('ocpi_roaming_orders')->find($id);
        $raw = $this->sourceSessionFixture($provider, $order, $this->writes[0]['body']);
        $raw['start_date_time'] = now()->subDay()->toISOString();
        $service = app(RecordSynchronizer::class);
        $service->ingest($provider, 'sessions', [$raw]);
        $url = '/api/roaming/sandbox-orders/'.$id.'/reconcile';
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_active')
            ->assertJsonPath('reconciliation_state', 'requires_review')->assertJsonPath('can_stop', true);
        $active = DB::table('ocpi_roaming_orders')->find($id);
        $this->travel(1)->seconds();
        $raw['last_updated'] = now()->toISOString();
        $raw['end_date_time'] = now()->toISOString();
        $raw['status'] = 'COMPLETED';
        $service->ingest($provider, 'sessions', [$raw]);
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_active')
            ->assertJsonPath('source_status', 'ACTIVE')->assertJsonPath('reconciliation_state', 'requires_review');
        $held = DB::table('ocpi_roaming_orders')->find($id);
        $this->assertSame($active->active_target_key, $held->active_target_key);
        $this->assertSame($active->source_session_hash, $held->source_session_hash);
        $this->assertCount(2, $this->writes);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
    }

    public function test_large_unreviewed_cdr_history_does_not_hide_owned_active_session_or_block_stop(): void
    {
        [, $driver, , $provider, $location] = $this->fixture();
        [$id] = $this->start($driver, $location);
        $order = DB::table('ocpi_roaming_orders')->find($id);
        $session = $this->sourceSessionFixture($provider, $order, $this->writes[0]['body']);
        app(RecordSynchronizer::class)->ingest($provider, 'sessions', [$session]);
        // Synthetic legacy CDR backlog, intentionally unverified. It must
        // never become financial lineage or prevent a safe owned stop.
        $rows = [];
        $payload = Crypt::encryptString('{"id":"legacy-unreviewed"}');
        for ($i = 0; $i < 1001; $i++) {
            $rows[] = ['ocpi_provider_id' => $provider->id, 'module' => 'cdrs',
                'country_code' => 'NL', 'party_id' => 'ABC', 'external_id' => 'legacy-'.$i,
                'payload' => $payload, 'normalized' => '{"session_id":"unrelated"}',
                'content_hash' => hash('sha256', 'legacy-'.$i),
                'source_updated_at' => now(), 'received_at' => now(),
                'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 50) as $batch) {
            DB::table('ocpi_records')->insert($batch);
        }
        $url = '/api/roaming/sandbox-orders/'.$id;
        $this->postJson($url.'/reconcile')->assertOk()
            ->assertJsonPath('state', 'source_active')->assertJsonPath('can_stop', true)
            ->assertJsonPath('reconciliation_state', 'requires_review');
        $held = DB::table('ocpi_roaming_orders')->find($id);
        $this->assertNotNull($held->active_target_key);
        $this->assertNull($held->source_cdr_record_id);
        $this->assertNull($held->source_cdr_hash);
        $this->assertCount(2, $this->writes);
        $this->postJson($url.'/stop', ['request_key' => (string) \Illuminate\Support\Str::uuid()])->assertOk();
        $this->assertCount(3, $this->writes);
        $this->assertSame('S1', $this->writes[2]['body']['session_id']);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
    }

    public function test_large_indexed_cdr_history_resolves_owned_lineage_without_hiding_corrupt_duplicate(): void
    {
        [, $driver, , $provider, $location] = $this->fixture();
        [$id] = $this->start($driver, $location);
        $order = DB::table('ocpi_roaming_orders')->find($id);
        $session = $this->sourceSessionFixture($provider, $order, $this->writes[0]['body'], 'COMPLETED');
        $sync = app(RecordSynchronizer::class);
        $sync->ingest($provider, 'sessions', [$session]);
        $cdr = ['country_code' => 'NL', 'party_id' => 'ABC', 'id' => 'C1', 'session_id' => 'S1',
            'last_updated' => $session['last_updated'], 'start_date_time' => $session['start_date_time'],
            'end_date_time' => $session['end_date_time'], 'currency' => 'EUR', 'total_energy' => '0.01',
            'total_time' => '0.001', 'total_cost' => ['excl_vat' => '0.0025'],
            'cdr_location' => ['id' => 'L1', 'evse_uid' => 'E1', 'connector_id' => '1'],
            'cdr_token' => $session['cdr_token'], 'authorization_reference' => $order->authorization_reference];
        $sync->ingest($provider, 'cdrs', [$cdr]);
        $source = OcpiRecord::where('module', 'cdrs')->where('external_id', 'C1')->firstOrFail();
        $archive = [];
        for ($i = 0; $i < 1001; $i++) {
            $archive[] = array_replace($cdr, ['id' => 'archive-'.$i, 'session_id' => 'other-'.$i]);
        }
        foreach (array_chunk($archive, 200) as $page) {
            $sync->ingest($provider, 'cdrs', $page);
        }
        $url = '/api/roaming/sandbox-orders/'.$id.'/reconcile';
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_completed')
            ->assertJsonPath('reconciliation_state', 'source_consistent');
        $this->assertEquals($source->id, DB::table('ocpi_roaming_orders')->find($id)->source_cdr_record_id);
        $legacy = OcpiRecord::where('external_id', 'archive-0')->firstOrFail();
        DB::table('ocpi_records')->where('id', $legacy->id)->update(['cdr_session_claim_key' => null]);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'requires_review');
        app(CdrSessionClaims::class)->backfill($provider->id, $legacy->id - 1, 1);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'source_consistent');

        $sync->ingest($provider, 'cdrs', [array_replace($cdr, ['id' => 'duplicate'])]);
        $duplicate = OcpiRecord::where('external_id', 'duplicate')->firstOrFail();
        $original = $duplicate->getRawOriginal('normalized');
        $key = $duplicate->cdr_session_claim_key;
        DB::table('ocpi_records')->where('id', $duplicate->id)->update([
            'cdr_session_claim_key' => CdrSessionClaims::metadata('other', $duplicate->content_hash)['cdr_session_claim_key'],
        ]);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'requires_review');
        DB::table('ocpi_records')->where('id', $duplicate->id)->update([
            'cdr_session_claim_key' => $key,
            'normalized' => json_encode(array_replace($duplicate->normalized, ['session_id' => 'other']), JSON_THROW_ON_ERROR),
        ]);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'requires_review');
        DB::table('ocpi_records')->where('id', $duplicate->id)->update(['normalized' => $original]);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'requires_review');
        $held = DB::table('ocpi_roaming_orders')->find($id);
        $this->assertEquals($source->id, $held->source_cdr_record_id);
        $this->assertSame($source->content_hash, $held->source_cdr_hash);
        $this->assertCount(2, $this->writes);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
    }

    public function test_corrupt_cdr_projection_cannot_become_consistent_financial_lineage(): void
    {
        [, $driver, , $provider, $location] = $this->fixture();
        [$id] = $this->start($driver, $location);
        $order = DB::table('ocpi_roaming_orders')->find($id);
        $session = $this->sourceSessionFixture($provider, $order, $this->writes[0]['body'], 'COMPLETED');
        app(RecordSynchronizer::class)->ingest($provider, 'sessions', [$session]);
        $cdr = ['country_code' => 'NL', 'party_id' => 'ABC', 'id' => 'C1', 'session_id' => 'S1',
            'last_updated' => $session['last_updated'], 'start_date_time' => $session['start_date_time'],
            'end_date_time' => $session['end_date_time'], 'currency' => 'EUR', 'total_energy' => '0.01', 'total_time' => '0.001',
            'total_cost' => ['excl_vat' => '0.0025'], 'cdr_location' => ['id' => 'L1', 'evse_uid' => 'E1', 'connector_id' => '1'],
            'cdr_token' => $session['cdr_token'], 'authorization_reference' => $order->authorization_reference];
        app(RecordSynchronizer::class)->ingest($provider, 'cdrs', [$cdr]);
        $source = OcpiRecord::where('module', 'cdrs')->firstOrFail();
        DB::table('ocpi_records')->where('id', $source->id)->update(['normalized' => json_encode(array_replace($source->normalized, ['energy_kwh' => '99']), JSON_THROW_ON_ERROR)]);
        $url = '/api/roaming/sandbox-orders/'.$id.'/reconcile';
        $this->postJson($url)->assertOk()->assertJsonPath('state', 'source_completed')->assertJsonPath('reconciliation_state', 'requires_review');
        $this->assertNull(DB::table('ocpi_roaming_orders')->find($id)->source_cdr_record_id);
        DB::table('ocpi_records')->where('id', $source->id)->update(['normalized' => $source->getRawOriginal('normalized')]);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'source_consistent');
        $this->assertEquals($source->id, DB::table('ocpi_roaming_orders')->find($id)->source_cdr_record_id);
        DB::table('ocpi_records')->where('id', $source->id)->update(['received_at' => now()->addDay()]);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'requires_review');
        $this->assertEquals($source->id, DB::table('ocpi_roaming_orders')->find($id)->source_cdr_record_id);
        DB::table('ocpi_records')->where('id', $source->id)->update(['received_at' => $source->getRawOriginal('received_at')]);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'source_consistent');

        // Simulate storage corruption below the immutable model boundary:
        // internally consistent replacement bytes are still not the observed CDR.
        $normalizer = app(RecordNormalizer::class);
        $original = [
            'payload' => $source->getRawOriginal('payload'),
            'normalized' => $source->getRawOriginal('normalized'),
            'content_hash' => $source->content_hash,
        ];
        $assertPreserved = function () use ($id, $source) {
            $held = DB::table('ocpi_roaming_orders')->find($id);
            $this->assertEquals($source->id, $held->source_cdr_record_id);
            $this->assertSame($source->content_hash, $held->source_cdr_hash);
        };
        $replaceStored = function (array $changed) use ($source, $normalizer) {
            DB::table('ocpi_records')->where('id', $source->id)->update([
                'payload' => Crypt::encryptString(json_encode($changed, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
                'normalized' => json_encode($normalizer->normalize('cdrs', $changed), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'content_hash' => $normalizer->hash($changed),
            ]);
        };
        $replaceStored(array_replace($cdr, ['total_time' => '0.002']));
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'requires_review');
        $assertPreserved();
        $replaceStored(array_replace($cdr, ['authorization_reference' => 'unrelated-reference']));
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'requires_review');
        $assertPreserved();
        DB::table('ocpi_records')->where('id', $source->id)->update($original);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'source_consistent');
        $assertPreserved();

        // A distinct matching record cannot rebind the previously observed lineage.
        $replaceStored(array_replace($cdr, ['authorization_reference' => 'unrelated-reference']));
        app(RecordSynchronizer::class)->ingest($provider, 'cdrs', [array_replace($cdr, ['id' => 'C2'])]);
        $this->postJson($url)->assertOk()->assertJsonPath('reconciliation_state', 'requires_review');
        $assertPreserved();
        $this->assertCount(2, $this->writes);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charging_sessions', 0);
    }
}
