<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\Documents\FinancialDocuments;
use App\Services\Commercial\SettlementService;
use App\Services\Finance\FinanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinancialDocumentFixtures;
use Tests\TestCase;

class FinancialSettlementDocumentScopeTest extends TestCase
{
    use FinancialDocumentFixtures, RefreshDatabase;

    public function test_unapproved_adjustment_cannot_be_published_as_a_settlement_document(): void
    {
        Http::preventStrayRequests();
        $f = $this->documentFixture();
        $adjustment = DB::table('commercial_adjustments')->insertGetId([
            'vendor_id' => $f['vendor']->id, 'currency' => 'AED', 'minor_units' => 2,
            'amount_minor' => 100, 'reason' => 'Synthetic unapproved adjustment',
            'request_key' => hash('sha256', 'unapproved-document-adjustment'),
            'created_by' => $f['admin']->id, 'created_at' => now(),
        ]);
        $settlement = DB::table('commercial_settlements')->insertGetId([
            'number' => 'SIM-SET-UNAPPROVED-ADJUSTMENT', 'vendor_id' => $f['vendor']->id,
            'currency' => 'AED', 'minor_units' => 2, 'amount_minor' => 100,
            'state' => 'pending', 'request_key' => hash('sha256', 'unapproved-adjustment-document'),
            'created_by' => $f['admin']->id, 'evidence' => 'SIMULATED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_settlement_lines')->insert([
            'settlement_id' => $settlement, 'invoice_id' => null, 'adjustment_id' => $adjustment,
            'amount_minor' => 100, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        $payload = ['source_kind' => 'vendor_settlement', 'source_id' => $settlement, 'locale' => 'en'];
        $this->actingAs($f['vendor'])->postJson('/api/financial/documents', $payload)->assertConflict()
            ->assertJsonMissing(['reason' => 'Synthetic unapproved adjustment']);
        $this->actingAs($f['admin'])->postJson('/api/financial/documents', $payload)->assertConflict();
        $this->assertDatabaseCount('financial_documents', 0);
        $this->assertDatabaseCount('financial_document_sequences', 0);
        $this->assertDatabaseCount('commercial_adjustment_approvals', 0);
        $this->assertDatabaseCount('commercial_adjustment_entries', 0);
        $this->assertDatabaseCount('finance_journals', $before);
        Http::assertNothingSent();
    }

    public function test_matching_settlement_total_cannot_disclose_another_vendors_invoice(): void
    {
        Http::preventStrayRequests();
        $f = $this->documentFixture();
        $foreign = User::factory()->create(['role' => 'vendor']);
        app(FinanceService::class)->pay($f['invoice'], $f['customer']->id, $f['invoice']->total_minor, 'scope-payment');
        DB::table('commercial_settlement_schedules')->insert([
            'vendor_id' => $f['vendor']->id, 'currency' => 'AED', 'hold_days' => 0,
            'interval_days' => 7, 'minimum_minor' => 1, 'next_due_at' => now()->subMinute(),
            'enabled' => true, 'configured_by' => $f['admin']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $valid = app(SettlementService::class)->draft($f['vendor']->id, 'AED', $f['admin']->id, 'scope-draft');
        $forged = DB::table('commercial_settlements')->insertGetId([
            'number' => 'SIM-SET-IMPORTED-FOREIGN', 'vendor_id' => $foreign->id,
            'currency' => 'AED', 'minor_units' => 2, 'amount_minor' => $valid->amount_minor,
            'state' => 'pending', 'request_key' => hash('sha256', 'imported-foreign-settlement'),
            'created_by' => $f['admin']->id, 'evidence' => 'SIMULATED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commercial_settlement_lines')->insert([
            'settlement_id' => $forged, 'invoice_id' => $f['invoice']->id, 'adjustment_id' => null,
            'amount_minor' => $valid->amount_minor, 'created_at' => now(),
        ]);

        $before = DB::table('finance_journals')->count();
        $url = '/api/financial/documents';
        $payload = ['source_kind' => 'vendor_settlement', 'source_id' => $forged, 'locale' => 'en'];
        $this->actingAs($foreign)->postJson($url, $payload)->assertConflict()
            ->assertJsonMissing(['reference' => $f['invoice']->number]);
        $this->actingAs($f['admin'])->postJson($url, $payload)->assertConflict();
        $this->actingAs($f['vendor'])->postJson($url, $payload)->assertNotFound();
        $this->assertDatabaseCount('financial_documents', 0);
        $this->assertDatabaseCount('financial_document_sequences', 0);
        $this->assertSame($before, DB::table('finance_journals')->count());
        Http::assertNothingSent();

        // An unrelated, legitimate settlement still produces its own document.
        $payload['source_id'] = $valid->id;
        $document = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('snapshot.source.lines.0.reference', $f['invoice']->number)->json('id');
        $row = DB::table('financial_documents')->find($document);
        app(FinancialDocuments::class)->disk()->delete([$row->pdf_path, $row->csv_path]);
    }
}
