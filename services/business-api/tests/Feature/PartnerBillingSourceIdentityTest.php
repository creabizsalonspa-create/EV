<?php

namespace Tests\Feature;

use App\Services\Ocpi\RecordSynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesUnpaidCreditInvoice;
use Tests\TestCase;

class PartnerBillingSourceIdentityTest extends TestCase
{
    use CreatesUnpaidCreditInvoice, RefreshDatabase;

    public function test_same_party_credit_must_match_original_charging_identity_before_finance_disclosure(): void
    {
        [$owner, , , $invoice, $validCredit, , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $this->actingAs($owner)->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.id', $validCredit->id)
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);

        // Fully normalized and hashed input, with valid party, reference and
        // denomination, but a different connector from the original CDR.
        $wrong = $original->payload;
        $wrong['id'] = 'foreign-connector-credit';
        $wrong['credit'] = true;
        $wrong['credit_reference_id'] = $original->external_id;
        $wrong['cdr_location']['connector_id'] = '2';
        app(RecordSynchronizer::class)->ingest($provider, 'cdrs', [$wrong]);

        $before = DB::table('finance_journals')->count();
        $this->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.external_id', 'foreign-connector-credit')
            ->assertJsonPath('data.0.source.credit_review.reference_state', 'identity_mismatch')
            ->assertJsonPath('data.0.billing.status', 'source_requires_review')
            ->assertJsonMissingPath('data.0.billing.invoice')
            ->assertJsonPath('data.1.billing.invoice.id', $invoice->id);

        $csv = $this->get($path.'/csv?kind=credits')->assertOk()->getContent();
        $this->assertStringContainsString('source_requires_review', $csv);
        $this->assertSame(1, substr_count($csv, $invoice->number));
        $this->get($path.'/pdf?kind=credits')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }
}
