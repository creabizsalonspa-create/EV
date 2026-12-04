<?php

namespace Tests\Feature;

use App\Services\Commercial\Documents\FinancialProfiles;
use App\Services\Commercial\Documents\FinancialSources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\FinancialDocumentFixtures;
use Tests\TestCase;

class FinancialIssuerScopeTest extends TestCase
{
    use FinancialDocumentFixtures, RefreshDatabase;

    public function test_colliding_imported_jurisdiction_cannot_allocate_an_issuer_document_number(): void
    {
        Http::preventStrayRequests();
        Route::middleware(['web', 'auth'])->prefix('issuer-scope-test')->group(base_path('routes/financial_documents.php'));
        $fixture = $this->documentFixture();
        [$invoice] = $this->subscriptionDocumentFixture($fixture);
        $source = app(FinancialSources::class)->read($fixture['customer'], 'subscription_invoice', $invoice);
        $this->assertSame($fixture['platformProfile']->id, app(FinancialProfiles::class)->forSource($source)->id);

        DB::table('regions')->insert(['country' => 'ZZ', 'currency' => 'AED',
            'minor_units' => 2, 'timezone' => 'UTC', 'commerce_enabled' => false,
            'created_at' => now(), 'updated_at' => now()]);
        // Synthetic import retains the AE scope key despite a different
        // country. No existing immutable profile is changed or deleted.
        $collision = (array) $fixture['platformProfile'];
        unset($collision['id']);
        $collision['country'] = 'ZZ';
        $collision['version'] = 2;
        $collision['request_key'] = hash('sha256', 'issuer-scope-collision');
        $collision['fingerprint'] = hash('sha256', 'issuer-scope-collision-source');
        DB::table('financial_profile_versions')->insert($collision);

        $before = DB::table('finance_journals')->count();
        $subscriptionBefore = DB::table('commercial_subscription_ledger')->count();
        $this->actingAs($fixture['customer'])->postJson('/issuer-scope-test/financial/documents', [
            'source_kind' => 'subscription_invoice', 'source_id' => $invoice, 'locale' => 'en',
        ])->assertConflict();
        $this->assertDatabaseCount('financial_documents', 0);
        $this->assertDatabaseCount('financial_document_sequences', 0);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('commercial_subscription_ledger', $subscriptionBefore);
        Http::assertNothingSent();
    }
}
