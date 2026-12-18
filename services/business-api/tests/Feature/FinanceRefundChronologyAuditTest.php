<?php

namespace Tests\Feature;

use App\Services\Commercial\SettlementService;
use App\Services\Finance\FinanceService;
use App\Services\Finance\InvoiceReconciliationAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FinancialDocumentFixtures;
use Tests\TestCase;

class FinanceRefundChronologyAuditTest extends TestCase
{
    use FinancialDocumentFixtures, RefreshDatabase;

    public function test_balanced_unverified_payment_cannot_fund_a_refund_in_the_audit(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(now()->startOfSecond());
        $f = $this->documentFixture();
        $invoice = $f['invoice'];
        $customer = $f['customer'];
        $journal = DB::table('finance_journals')->insertGetId([
            'invoice_id' => $invoice->id, 'kind' => 'payment',
            'idempotency_key' => 'audit-unverified-payment-'.$invoice->id,
            'fingerprint' => hash('sha256', 'audit-unverified-payment'),
            'currency' => $invoice->currency, 'amount_minor' => 50, 'created_at' => now(),
        ]);
        DB::table('finance_entries')->insert([
            ['journal_id' => $journal, 'account' => 'cash:simulator', 'debit_minor' => 50, 'credit_minor' => 0, 'created_at' => now()],
            ['journal_id' => $journal, 'account' => 'receivable:user:'.$customer->id, 'debit_minor' => 0, 'credit_minor' => 50, 'created_at' => now()],
        ]);
        DB::table('finance_payments')->insert([
            'invoice_id' => $invoice->id, 'journal_id' => $journal, 'actor_id' => $customer->id,
            'amount_minor' => 50, 'evidence' => 'UNVERIFIED_IMPORT', 'created_at' => now(),
        ]);

        app(FinanceService::class)->refund($invoice, $f['vendor']->id, 50, 'unverified-funding', 'Imported funding regression');
        $before = DB::table('finance_journals')->count();
        $audit = app(InvoiceReconciliationAudit::class)->inspect($invoice);
        $this->assertSame('attention_required', $audit['status']);
        $this->assertContains('payment_journal_mismatch', $audit['issues']);
        $this->assertContains('refund_precedes_capture', $audit['issues']);
        $this->assertDatabaseCount('finance_journals', $before);
        Http::assertNothingSent();
    }

    public function test_final_balanced_amounts_do_not_certify_refunds_funded_by_later_capture(): void
    {
        Http::preventStrayRequests();
        Route::middleware(['web', 'auth', 'throttle:platform-api'])->prefix('chronology-audit-test')
            ->group(base_path('routes/commercial_finance.php'));
        $start = now()->startOfSecond();
        $this->travelTo($start);
        $f = $this->documentFixture();
        $invoice = $f['invoice'];
        $finance = app(FinanceService::class);
        $audit = app(InvoiceReconciliationAudit::class);

        $this->travelTo($start->copy()->addSecond());
        $finance->pay($invoice, $f['customer']->id, 500, 'chronology-first-capture');
        $finance->refund($invoice, $f['vendor']->id, 200, 'chronology-valid-refund', 'Valid same-second refund');
        $this->assertSame('reconciled', $audit->inspect($invoice)['status']);

        $this->travelTo($start->copy()->addSeconds(3));
        $finance->pay($invoice, $f['customer']->id, 500, 'chronology-later-capture');
        $this->assertSame('reconciled', $audit->inspect($invoice)['status']);

        // Synthetic contradictory import chronology: the final receipt
        // amounts balance, but this reversal predates its funding capture.
        $this->travelTo($start->copy()->addSeconds(2));
        $finance->refund($invoice, $f['vendor']->id, 500, 'chronology-invalid-refund', 'Synthetic backdated reversal');
        $this->travelTo($start->copy()->addSeconds(4));

        $before = DB::table('finance_journals')->count();
        $url = '/chronology-audit-test/finance/reconciliation-audit';
        $this->actingAs($f['vendor'])->getJson($url)->assertOk()
            ->assertJsonPath('data.0.paid_minor', 1000)
            ->assertJsonPath('data.0.refunded_minor', 700)
            ->assertJsonPath('data.0.net_collected_minor', 300)
            ->assertJsonPath('data.0.status', 'attention_required')
            ->assertJsonPath('data.0.issues', ['refund_precedes_capture']);
        $csv = $this->get($url.'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('attention_required,refund_precedes_capture', $csv);
        $this->get($url.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        // The same audit is a settlement preflight. A fully balanced
        // but chronologically impossible history cannot fund payables.
        try {
            app(SettlementService::class)->balances($f['vendor']->id, 'AED');
            $this->fail('An impossible refund history passed settlement reconciliation.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertDatabaseCount('commercial_settlements', 0);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 2);
        $this->assertDatabaseCount('finance_refunds', 2);
        Http::assertNothingSent();
    }
}
