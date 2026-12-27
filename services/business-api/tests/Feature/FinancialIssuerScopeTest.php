<?php

namespace Tests\Feature;

use App\Services\Commercial\Documents\FinancialProfiles;
use App\Services\Commercial\Documents\FinancialSources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FinancialDocumentFixtures;
use Tests\TestCase;

class FinancialIssuerScopeTest extends TestCase
{
    use FinancialDocumentFixtures, RefreshDatabase;

    public function test_a_single_noncanonical_issuer_scope_is_rejected_even_without_ambiguity(): void
    {
        Http::preventStrayRequests();
        $fixture = $this->documentFixture();
        $profiles = app(FinancialProfiles::class);
        $source = app(FinancialSources::class)->read(
            $fixture['customer'], 'charging_invoice', $fixture['invoice']->id
        );
        $this->assertSame($fixture['profile']->id, $profiles->forSource($source)->id);

        // A known jurisdiction removes cross-country ambiguity, but its
        // sole matching imported profile still must own its sequence key.
        DB::table('regions')->insert([
            'country' => 'ZZ', 'currency' => 'AED', 'minor_units' => 2,
            'timezone' => 'UTC', 'tax_bps' => null, 'commerce_enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $alias = (array) $fixture['profile'];
        unset($alias['id']);
        $alias['country'] = 'ZZ';
        $alias['version'] = 2;
        $alias['request_key'] = hash('sha256', 'vendor-scope-alias');
        $alias['fingerprint'] = hash('sha256', 'vendor-scope-alias-source');
        DB::table('financial_profile_versions')->insert($alias);

        try {
            $profiles->forSource(array_replace($source, ['country' => 'ZZ']));
            $this->fail('A single noncanonical issuer scope was accepted.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
            $this->assertStringContainsString('scope or version', $error->getMessage());
        }
        // Explicit AE source must still select its original valid profile.
        $this->assertSame($fixture['profile']->id, $profiles->forSource($source)->id);
        $this->assertDatabaseCount('financial_documents', 0);
        $this->assertDatabaseCount('financial_document_sequences', 0);
        Http::assertNothingSent();
    }

    public function test_colliding_imported_jurisdiction_cannot_allocate_an_issuer_document_number(): void
    {
        Http::preventStrayRequests();
        Route::middleware(['web', 'auth'])->prefix('issuer-scope-test')->group(base_path('routes/financial_documents.php'));
        $fixture = $this->documentFixture();
        [$invoice] = $this->subscriptionDocumentFixture($fixture);
        $source = app(FinancialSources::class)->read($fixture['customer'], 'subscription_invoice', $invoice);
        $this->assertSame($fixture['platformProfile']->id, app(FinancialProfiles::class)->forSource($source)->id);

        DB::table('regions')->insert(['country' => 'ZZ', 'currency' => 'AED',
            'minor_units' => 2, 'timezone' => 'UTC', 'tax_bps' => null, 'commerce_enabled' => false,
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
