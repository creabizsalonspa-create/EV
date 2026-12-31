<?php

namespace Tests\Feature;

use App\Models\Finance\Invoice;
use App\Models\Finance\SessionQuote;
use App\Models\OcpiProvider;
use App\Models\OcpiRecord;
use App\Models\User;
use App\Services\Finance\FinanceService;
use App\Services\Ocpi\PartnerBillingExport;
use App\Services\Ocpi\RecordNormalizer;
use App\Services\Ocpi\RecordSynchronizer;
use App\Services\Ocpi\StoredSourceIntegrity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CreatesUnpaidCreditInvoice;
use Tests\TestCase;

class PartnerBillingReconciliationTest extends TestCase
{
    use CreatesUnpaidCreditInvoice {
        sourceSessionFixture as private baseSourceSessionFixture;
    }
    use RefreshDatabase;

    private ?string $sessionAuthMethod = null;

    private function sourceSessionFixture(OcpiProvider $provider, object $order, array $token, string $status = 'ACTIVE'): array
    {
        $session = $this->baseSourceSessionFixture($provider, $order, $token, $status);
        if ($this->sessionAuthMethod !== null) {
            $session['auth_method'] = $this->sessionAuthMethod;
        }

        return $session;
    }

    public function test_owner_and_admin_can_follow_source_credit_to_the_original_non_cash_invoice_without_money_mutation(): void
    {
        [$owner,$driver,$other,$invoice,$credit,$intent,,$provider] = $this->scenario('KWD', 3, '0.251', 251, 500);
        app(FinanceService::class)->creditUnpaid($invoice, $owner->id, $intent);
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $before = DB::table('finance_journals')->count();
        $result = $this->actingAs($owner)->getJson($path.'?kind=credits&currency=KWD')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('provider_id', $provider->id)
            ->assertJsonPath('read_only', true)->assertJsonPath('billing_authority', false)->assertJsonPath('payment_execution', false)
            ->assertJsonPath('data.0.id', $credit->id)->assertJsonPath('data.0.billing.status', 'test_invoice_linked')
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id)->assertJsonPath('data.0.billing.invoice.minor_units', 3)
            ->assertJsonPath('data.0.billing.state', 'credited')->assertJsonPath('data.0.billing.due_minor', 0)
            ->assertJsonPath('data.0.billing.paid_minor', 0)->assertJsonPath('data.0.billing.refunded_minor', 0)
            ->assertJsonPath('data.0.billing.noncash_credit_count', 1)->assertJsonPath('data.0.billing.ledger_balanced', true);
        foreach (['payload', 'content_hash', 'user_id', 'reason', 'token', 'journal_id'] as $secret) {
            $this->assertStringNotContainsString('"'.$secret.'":', $result->getContent());
        }
        $this->actingAs($driver)->getJson($path)->assertNotFound();
        $this->actingAs($other)->getJson($path)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson($path)->assertOk();
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_payment_and_credit_review_remain_distinct_and_unknown_source_cannot_invent_an_invoice(): void
    {
        [$owner,$driver,,$invoice,$credit,,,$provider] = $this->scenario();
        $base = '/api/finance/invoices/'.$invoice->id;
        $this->actingAs($driver)->postJson($base.'/simulate-payment', ['amount_minor' => $invoice->total_minor, 'idempotency_key' => 'partner-paid'])->assertCreated();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.credit', false)->assertJsonPath('data.0.billing.state', 'paid')
            ->assertJsonPath('data.0.billing.paid_minor', $invoice->total_minor)->assertJsonPath('data.0.billing.refunded_minor', 0);
        $this->actingAs($driver)->postJson($base.'/refund-requests', ['amount_minor' => 5, 'reason' => 'Partner source credit requires review', 'idempotency_key' => 'partner-review', 'ocpi_credit_record_id' => $credit->id])->assertCreated();
        $this->actingAs($owner)->getJson($path.'?kind=credits')->assertOk()->assertJsonPath('data.0.billing.refund_review_count', 1)
            ->assertJsonPath('data.0.billing.refunded_minor', 0)->assertJsonCount(1, 'data.0.billing.refund_reviews');
        $this->getJson($path.'?currency=USD')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path.'?country_code=XX&party_id=ZZZ')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path.'?kind=anything')->assertUnprocessable();
        $this->getJson($path.'?page=0')->assertUnprocessable();
        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_pagination_and_uninvoiced_source_never_create_or_repeat_financial_records(): void
    {
        [$owner,,,$invoice,,,$original,$provider] = $this->scenario();
        $batch = [];
        for ($i = 0; $i < 26; $i++) {
            $batch[] = array_replace($original->payload, ['id' => 'uninvoiced-'.$i]);
        }
        app(RecordSynchronizer::class)->ingest($provider, 'cdrs', $batch);
        $url = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonCount(25, 'data')
            ->assertJsonPath('total', 28)->assertJsonPath('last_page', 2)->assertJsonPath('data.0.billing.status', 'not_invoiced');
        $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(3, 'data');
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_journals', 1);
        $this->assertDatabaseCount('finance_payments', 0);
    }

    public function test_partner_cdr_finance_json_csv_and_pdf_deny_revoked_vendor_and_admin_snapshots(): void
    {
        [$owner, , , $invoice, , , , $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $journalCount = DB::table('finance_journals')->count();
        $receiptCount = DB::table('ocpi_test_invoice_receipts')->count();
        $actors = [$owner, User::factory()->create(['role' => 'admin'])];

        foreach ($actors as $actor) {
            $snapshot = DB::table('users')->where('id', $actor->id)
                ->first(['role', 'account_status', 'auth_epoch', 'password']);
            $restore = (array) $snapshot;
            $this->actingAs($actor);
            $this->getJson($path)->assertOk()
                ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
            $this->get($path.'/csv')->assertOk();
            $this->get($path.'/pdf')->assertOk();
            foreach ([
                ['role' => $actor->role === 'admin' ? 'customer' : 'admin'],
                ['account_status' => 'suspended'],
                ['auth_epoch' => (int) $snapshot->auth_epoch + 1],
                ['password' => Hash::make('rotated-partner-cdr-finance-session')],
            ] as $revocation) {
                // DB update deliberately retains the original request's
                // authenticated Laravel model: the live snapshot must win.
                DB::table('users')->where('id', $actor->id)->update($revocation);
                $this->getJson($path)->assertConflict();
                $this->get($path.'/csv')->assertConflict();
                $this->get($path.'/pdf')->assertConflict();
                DB::table('users')->where('id', $actor->id)->update($restore);
            }
        }

        $this->assertSame($journalCount, DB::table('finance_journals')->count());
        $this->assertSame($receiptCount, DB::table('ocpi_test_invoice_receipts')->count());
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_cdr_provider_reassignment_stops_source_export_before_invoice_materialization(): void
    {
        [$owner, , , $invoice, , , , $provider] = $this->scenario();
        $other = User::factory()->create(['role' => 'vendor']);
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $before = DB::table('finance_journals')->count();
        $this->actingAs($owner)->getJson($path)->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);

        DB::table('ocpi_providers')->where('id', $provider->id)
            ->update(['owner_id' => $other->id]);
        $this->getJson($path)->assertNotFound();
        $this->get($path.'/csv')->assertNotFound();
        $this->get($path.'/pdf')->assertNotFound();

        $this->actingAs($other)->getJson($path)->assertOk()
            ->assertJsonPath('data.0.billing.status', 'scope_requires_review')
            ->assertJsonMissingPath('data.0.billing.invoice');
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_plain_browser_financial_exports_reject_bad_filters_after_owner_authorization(): void
    {
        [$owner, , $outsider, , , , , $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $before = DB::table('finance_journals')->count();
        $this->actingAs($outsider);
        $this->getJson($path.'?kind=unsupported')->assertNotFound();
        $this->get($path.'/csv?kind=unsupported')->assertNotFound();
        $this->get($path.'/pdf?locale=invalid')->assertNotFound();

        $this->actingAs($owner);
        foreach ([
            'kind=unsupported', 'currency=invalid', 'page=1',
            'country_code=ZZZ',
        ] as $query) {
            $this->get($path.'/csv?'.$query)->assertUnprocessable()
                ->assertHeader('Cache-Control', 'no-store, private');
            $this->get($path.'/pdf?'.$query)->assertUnprocessable();
        }
        $this->get($path.'/csv?kind=credits')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_payments', 0);
    }

    public function test_provider_reassignment_and_changed_source_cannot_reveal_the_previous_vendor_invoice(): void
    {
        [$owner,,$other,$invoice,,$intent,,$provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $other = User::factory()->create(['role' => 'vendor']);
        DB::table('ocpi_providers')->where('id', $provider->id)->update(['owner_id' => $other->id]);
        $result = $this->actingAs($other)->getJson($path)->assertOk()->assertJsonPath('data.0.billing.status', 'scope_requires_review');
        $this->assertStringNotContainsString($invoice->number, $result->getContent());
        $this->actingAs($owner)->getJson($path)->assertNotFound();
        DB::table('ocpi_providers')->where('id', $provider->id)->update(['owner_id' => $owner->id]);
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('invoice_id', $invoice->id)->first();
        DB::table('ocpi_records')->where('id', $receipt->source_session_record_id)->update(['content_hash' => str_repeat('a', 64)]);
        $this->actingAs($owner)->getJson($path)->assertOk()->assertJsonPath('data.0.billing.status', 'source_requires_review')->assertJsonMissingPath('data.0.billing.invoice');
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_payments', 0);
    }

    public function test_corrupted_source_projections_cannot_certify_invoice_lineage_in_json_or_csv(): void
    {
        [$owner, , , $invoice, $credit, , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('invoice_id', $invoice->id)->first();
        $this->actingAs($owner)->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.billing.status', 'test_invoice_linked');
        $before = DB::table('finance_journals')->count();

        foreach ([$credit->id, $original->id, $receipt->source_session_record_id] as $id) {
            $row = DB::table('ocpi_records')->where('id', $id)->first();
            $normalized = json_decode($row->normalized, true, flags: JSON_THROW_ON_ERROR);
            $normalized['currency'] = 'USD';
            DB::table('ocpi_records')->where('id', $id)->update([
                'normalized' => json_encode($normalized, JSON_THROW_ON_ERROR),
            ]);
            $this->getJson($path.'?kind=credits')->assertOk()
                ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                ->assertJsonMissingPath('data.0.billing.invoice')
                ->assertDontSee($invoice->number);
            $this->get($path.'/csv?kind=credits')->assertOk()
                ->assertSee('source_requires_review')->assertDontSee($invoice->number);
            $this->get($path.'/pdf?kind=credits')->assertOk();
            DB::table('ocpi_records')->where('id', $id)->update(['normalized' => $row->normalized]);
            $this->getJson($path.'?kind=credits')->assertOk()
                ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        }

        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_balanced_misposted_partner_capture_is_not_certified_in_any_financial_report(): void
    {
        [$owner, $driver, , $invoice, , , , $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.status', 'test_invoice_linked');
        $amount = $invoice->total_minor;
        $journal = DB::table('finance_journals')->insertGetId([
            'invoice_id' => $invoice->id, 'kind' => 'payment',
            'idempotency_key' => 'partner-misposted-capture',
            'fingerprint' => hash('sha256', 'partner-misposted-capture'),
            'currency' => $invoice->currency, 'amount_minor' => $amount, 'created_at' => now(),
        ]);
        DB::table('finance_entries')->insert([
            ['journal_id' => $journal, 'account' => 'cash:simulator', 'debit_minor' => $amount, 'credit_minor' => 0, 'created_at' => now()],
            ['journal_id' => $journal, 'account' => 'vendor_payable:'.$owner->id, 'debit_minor' => 0, 'credit_minor' => $amount, 'created_at' => now()],
        ]);
        DB::table('finance_payments')->insert([
            'invoice_id' => $invoice->id, 'journal_id' => $journal,
            'actor_id' => $driver->id, 'amount_minor' => $amount,
            'evidence' => 'SIMULATED', 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        foreach (['charges', 'credits'] as $kind) {
            $this->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                ->assertJsonMissingPath('data.0.billing.invoice')
                ->assertJsonMissingPath('data.0.billing.paid_minor');
            $this->get($path.'/csv?kind='.$kind)->assertOk()
                ->assertSee('source_requires_review')->assertDontSee($invoice->number);
            $this->get($path.'/pdf?kind='.$kind)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_credit_cannot_disclose_invoice_for_another_charging_identity(): void
    {
        [$owner, , , $invoice, $credit, , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $before = DB::table('finance_journals')->count();

        $wrongConnector = $credit->payload;
        $wrongConnector['id'] = 'foreign-connector-credit';
        $wrongConnector['cdr_location']['connector_id'] = '2';
        $wrongAuthorization = array_replace($credit->payload, [
            'id' => 'foreign-authorization-credit',
            'authorization_reference' => 'another-authorization',
        ]);
        $wrongSession = array_replace($credit->payload, [
            'id' => 'foreign-session-credit',
            'session_id' => 'another-session',
        ]);
        app(RecordSynchronizer::class)->ingest($provider, 'cdrs', [$wrongConnector, $wrongAuthorization, $wrongSession]);

        $response = $this->actingAs($owner)->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonCount(4, 'data');
        foreach (['foreign-session-credit', 'foreign-authorization-credit', 'foreign-connector-credit'] as $index => $id) {
            $response->assertJsonPath('data.'.$index.'.external_id', $id)
                ->assertJsonPath('data.'.$index.'.source.credit_review.reference_state', 'identity_mismatch')
                ->assertJsonPath('data.'.$index.'.billing.status', 'source_requires_review')
                ->assertJsonMissingPath('data.'.$index.'.billing.invoice');
        }
        $response->assertJsonPath('data.3.billing.invoice.id', $invoice->id);
        $csv = $this->get($path.'/csv?kind=credits')->assertOk()->getContent();
        $this->assertSame(3, substr_count($csv, 'source_requires_review'));
        $this->assertSame(1, substr_count($csv, $invoice->number));
        $this->get($path.'/pdf?kind=credits')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Even a consistent session and digest cannot replace the original session id.
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('source_cdr_record_id', $original->id)->first();
        $session = OcpiRecord::findOrFail($receipt->source_session_record_id);
        $foreignSession = array_replace($session->payload, ['id' => 'foreign-session']);
        app(RecordSynchronizer::class)->ingest($provider, 'sessions', [$foreignSession]);
        $foreign = OcpiRecord::where('ocpi_provider_id', $provider->id)->where('module', 'sessions')
            ->where('external_id', 'foreign-session')->sole();
        DB::table('ocpi_test_invoice_receipts')->where('source_cdr_record_id', $original->id)->update([
            'source_session_record_id' => $foreign->id,
            'source_session_hash' => $foreign->content_hash,
        ]);
        $this->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.status', 'source_requires_review')
            ->assertJsonMissingPath('data.0.billing.invoice');
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_credit_authorization_must_agree_with_the_receipt_session_when_the_original_omits_it(): void
    {
        $this->sessionAuthMethod = 'AUTH_REQUEST';
        [$owner, , , $invoice, $credit, , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $before = DB::table('finance_journals')->count();
        $this->assertArrayNotHasKey('auth_method', $original->payload);
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('source_cdr_record_id', $original->id)->first();
        $this->assertSame($this->sessionAuthMethod, OcpiRecord::findOrFail($receipt->source_session_record_id)->payload['auth_method']);

        $matching = array_replace($credit->payload, [
            'id' => 'matching-credit-method',
            'auth_method' => $this->sessionAuthMethod,
            'total_cost' => ['excl_vat' => '0.05'],
        ]);
        $conflicting = array_replace($matching, [
            'id' => 'conflicting-credit-method',
            'auth_method' => 'WHITELIST',
        ]);
        app(RecordSynchronizer::class)->ingest($provider, 'cdrs', [$matching, $conflicting]);

        $this->actingAs($owner)->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.external_id', 'conflicting-credit-method')
            ->assertJsonPath('data.0.billing.status', 'source_requires_review')
            ->assertJsonMissingPath('data.0.billing.invoice')
            ->assertJsonPath('data.1.external_id', 'matching-credit-method')
            ->assertJsonPath('data.1.billing.invoice.id', $invoice->id)
            ->assertJsonPath('data.2.id', $credit->id)
            ->assertJsonPath('data.2.billing.invoice.id', $invoice->id);
        $this->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $csv = $this->get($path.'/csv?kind=credits')->assertOk()->getContent();
        $this->assertSame(1, substr_count($csv, 'source_requires_review'));
        $this->assertSame(2, substr_count($csv, $invoice->number));
        $this->get($path.'/pdf?kind=credits')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('ocpi_test_invoice_receipts', 1);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_credit_with_a_different_charging_interval_cannot_disclose_the_original_invoice(): void
    {
        [$owner, , , $invoice, $credit, , , $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $journalCount = DB::table('finance_journals')->count();
        $partial = array_replace($credit->payload, ['id' => 'same-interval-partial-credit', 'total_cost' => ['excl_vat' => '0.05']]);
        $earlier = array_replace($partial, [
            'id' => 'earlier-start-credit',
            'start_date_time' => (new \DateTimeImmutable($partial['start_date_time']))->modify('-1 second')->format('Y-m-d\TH:i:s.u\Z'),
        ]);
        $later = array_replace($partial, [
            'id' => 'later-end-credit',
            'end_date_time' => (new \DateTimeImmutable($partial['end_date_time']))->modify('+1 second')->format('Y-m-d\TH:i:s.u\Z'),
        ]);
        app(RecordSynchronizer::class)->ingest($provider, 'cdrs', [$partial, $earlier, $later]);

        $response = $this->actingAs($owner)->getJson($path.'?kind=credits')->assertOk()->assertJsonCount(4, 'data');
        $rows = collect($response->json('data'))->keyBy('external_id');
        foreach (['earlier-start-credit', 'later-end-credit'] as $id) {
            $this->assertSame('identity_mismatch', $rows[$id]['source']['credit_review']['reference_state']);
            $this->assertSame(['status' => 'source_requires_review'], $rows[$id]['billing']);
        }
        $this->assertSame($invoice->id, $rows['same-interval-partial-credit']['billing']['invoice']['id']);
        $this->getJson($path.'?kind=charges')->assertOk()->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $csv = $this->get($path.'/csv?kind=credits')->assertOk()->getContent();
        $this->assertSame(2, substr_count($csv, 'source_requires_review'));
        $this->assertSame(2, substr_count($csv, $invoice->number));
        $this->assertDatabaseCount('finance_journals', $journalCount);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_receipt_linked_session_with_contradictory_authorization_cannot_disclose_invoice(): void
    {
        [$owner, , , $invoice, , , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $before = DB::table('finance_journals')->count();

        $receipts = DB::table('ocpi_test_invoice_receipts')->where('source_cdr_record_id', $original->id);
        $receipt = $receipts->first();
        $session = OcpiRecord::findOrFail($receipt->source_session_record_id);
        $payload = array_replace($session->payload, [
            'authorization_reference' => 'contradictory-session-authorization',
        ]);
        $normalizer = app(RecordNormalizer::class);
        $session->fill([
            'payload' => $payload,
            'normalized' => $normalizer->normalize('sessions', $payload),
            'content_hash' => $normalizer->hash($payload),
        ]);
        // Ingestion correctly refuses to rewrite an invoiced source. Model the
        // inconsistent stored state directly and retain the exact source digest.
        DB::table('ocpi_records')->where('id', $session->id)->update($session->getDirty());
        $receipts->update(['source_session_hash' => $session->refresh()->content_hash]);
        $this->assertTrue(app(StoredSourceIntegrity::class)->consistent($session));

        $this->actingAs($owner);
        foreach (['charges', 'credits'] as $kind) {
            $this->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.source.issues', fn (array $issues) => in_array('authorization_reference_mismatch', $issues, true))
                ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                ->assertJsonMissingPath('data.0.billing.invoice');
            $this->get($path.'/csv?kind='.$kind)->assertOk()
                ->assertSee('source_requires_review')->assertDontSee($invoice->number);
        }
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_cannot_link_a_receipt_for_a_different_payer(): void
    {
        [$owner, , $other, $invoice, , , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $before = DB::table('finance_journals')->count();

        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        DB::table('ocpi_test_invoice_receipts')->where('source_cdr_record_id', $original->id)
            ->update(['actor_id' => $other->id]);

        foreach (['charges', 'credits'] as $kind) {
            $this->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.billing.status', 'scope_requires_review')
                ->assertJsonMissingPath('data.0.billing.invoice');
            $this->get($path.'/csv?kind='.$kind)->assertOk()
                ->assertSee('scope_requires_review')->assertDontSee($invoice->number);
        }
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_requires_the_receipt_to_match_the_roaming_order_scope(): void
    {
        [$owner, $driver, $other, $invoice, , , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('source_cdr_record_id', $original->id)->first();
        $order = DB::table('ocpi_roaming_orders')->where('id', $receipt->order_id);
        $before = DB::table('finance_journals')->count();

        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $order->update(['user_id' => $other->id]);

        foreach (['charges', 'credits'] as $kind) {
            $this->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.billing.status', 'scope_requires_review')
                ->assertJsonMissingPath('data.0.billing.invoice');
            $this->get($path.'/csv?kind='.$kind)->assertOk()
                ->assertSee('scope_requires_review')->assertDontSee($invoice->number);
        }

        $order->update(['user_id' => $driver->id]);
        $this->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_requires_the_invoice_quote_to_match_the_charging_scope(): void
    {
        [$owner, , , $invoice, , , , $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $before = DB::table('finance_journals')->count();
        $missingQuoteId = (int) DB::table('finance_session_quotes')->max('id') + 1;
        $projection = [];

        // Exercise a contradictory read while keeping the immutable records untouched.
        Invoice::retrieved(static function (Invoice $read) use ($invoice, &$projection): void {
            if ($read->id === $invoice->id && $projection !== []) {
                $read->setRawAttributes(array_replace($read->getAttributes(), $projection), true);
            }
        });

        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $projection = ['quote_id' => $missingQuoteId];

        try {
            foreach (['charges', 'credits'] as $kind) {
                $this->getJson($path.'?kind='.$kind)->assertOk()
                    ->assertJsonPath('data.0.billing.status', 'scope_requires_review')
                    ->assertJsonMissingPath('data.0.billing.invoice');
                $this->get($path.'/csv?kind='.$kind)->assertOk()
                    ->assertSee('scope_requires_review')->assertDontSee($invoice->number);
            }
        } finally {
            $projection = [];
        }

        $this->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $this->assertDatabaseHas('finance_invoices', ['id' => $invoice->id, 'quote_id' => $invoice->quote_id]);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_withholds_a_quote_with_contradictory_evidence_even_when_amounts_match(): void
    {
        $quoteEvidence = 'UNVERIFIED';
        // Seed a conflicting immutable quote without altering update guards.
        SessionQuote::creating(static function (SessionQuote $quote) use (&$quoteEvidence): void {
            if ($quoteEvidence !== null) {
                $quote->evidence = $quoteEvidence;
            }
        });

        try {
            [$owner, , , $invoice, , , , $provider] = $this->scenario();
        } finally {
            $quoteEvidence = null;
        }
        $this->assertSame('SIMULATED', $invoice->evidence);
        $this->assertDatabaseHas('finance_session_quotes', ['id' => $invoice->quote_id, 'evidence' => 'UNVERIFIED']);
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $journalCount = DB::table('finance_journals')->count();
        $this->actingAs($owner);

        foreach (['charges', 'credits'] as $kind) {
            $this->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                ->assertJsonMissingPath('data.0.billing.invoice');
            $this->get($path.'/csv?kind='.$kind)->assertOk()
                ->assertSee('source_requires_review')->assertDontSee($invoice->number);
        }

        $this->assertDatabaseCount('finance_journals', $journalCount);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_withholds_invoice_when_order_source_and_receipt_disagree(): void
    {
        [$owner, , , $invoice, , , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('source_cdr_record_id', $original->id)->first();
        $order = DB::table('ocpi_roaming_orders')->where('id', $receipt->order_id);
        $before = DB::table('finance_journals')->count();

        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);

        foreach ([
            'state' => ['source_active', 'source_completed'],
            'source_status' => ['ACTIVE', 'COMPLETED'],
            'reconciliation_state' => ['requires_review', 'source_consistent'],
            'energy_wh' => [$invoice->energy_wh + 1, $invoice->energy_wh],
            'source_session_record_id' => [null, $receipt->source_session_record_id],
            'source_cdr_hash' => [null, $receipt->source_cdr_hash],
        ] as $field => [$contradictory, $verified]) {
            $order->update([$field => $contradictory]);
            foreach (['charges', 'credits'] as $kind) {
                $this->getJson($path.'?kind='.$kind)->assertOk()
                    ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                    ->assertJsonMissingPath('data.0.billing.invoice');
                $this->get($path.'/csv?kind='.$kind)->assertOk()
                    ->assertSee('source_requires_review')->assertDontSee($invoice->number);
            }
            $order->update([$field => $verified]);
        }

        $this->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $this->assertDatabaseCount('finance_journals', $before);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_rejects_non_test_evidence_or_different_invoice_currency(): void
    {
        [$owner, , , $invoice, , , , $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $journalCount = DB::table('finance_journals')->count();
        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id)
            ->assertJsonPath('data.0.billing.invoice.evidence', 'SIMULATED')
            ->assertJsonPath('data.0.billing.invoice.currency', $invoice->currency);

        // Alter only the hydrated view returned to this request. The canonical
        // invoice, its immutable ledger, and the receipt remain untouched.
        $projection = [];
        Invoice::retrieved(static function (Invoice $read) use ($invoice, &$projection): void {
            if ($read->id === $invoice->id && $projection !== []) {
                $read->setRawAttributes(array_replace($read->getAttributes(), $projection), true);
            }
        });

        $connection = DB::connection();
        $connection->enableQueryLog();
        try {
            foreach ([['evidence' => 'PHYSICAL'], ['currency' => 'USD']] as $projection) {
                $connection->flushQueryLog();
                foreach (['charges', 'credits'] as $kind) {
                    $this->getJson($path.'?kind='.$kind)->assertOk()
                        ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                        ->assertJsonMissingPath('data.0.billing.invoice');
                    $this->get($path.'/csv?kind='.$kind)->assertOk()
                        ->assertSee('source_requires_review')->assertDontSee($invoice->number);
                }
                $lineageReads = array_filter($connection->getQueryLog(), static function (array $entry): bool {
                    return str_contains($entry['query'], 'charging_sessions')
                        && str_contains($entry['query'], 'ocpi_roaming_orders');
                });
                $this->assertSame([], $lineageReads, 'Contradictory invoice evidence must stop before resolving roaming order lineage.');
            }
        } finally {
            $projection = [];
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $this->assertDatabaseHas('finance_invoices', ['id' => $invoice->id, 'evidence' => 'SIMULATED', 'currency' => $invoice->currency]);
        $this->assertDatabaseCount('finance_journals', $journalCount);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_late_competing_charge_withholds_the_original_invoice_from_charge_and_credit_reports(): void
    {
        [$owner, , , $invoice, $credit, , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $journalCount = DB::table('finance_journals')->count();
        $synchronizer = app(RecordSynchronizer::class);
        $synchronizer->ingest($provider, 'cdrs', [
            array_replace($original->payload, ['id' => 'unrelated-charge', 'session_id' => 'another-session']),
        ]);

        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.1.id', $original->id)
            ->assertJsonPath('data.1.billing.invoice.id', $invoice->id);
        $this->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.id', $credit->id)
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);

        $synchronizer->ingest($provider, 'cdrs', [
            array_replace($original->payload, ['id' => 'late-competing-charge']),
        ]);
        $this->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.external_id', 'late-competing-charge')
            ->assertJsonPath('data.0.billing.status', 'not_invoiced')
            ->assertJsonPath('data.2.id', $original->id)
            ->assertJsonPath('data.2.source.issues', fn (array $issues) => in_array('multiple_cdrs_for_session', $issues, true))
            ->assertJsonPath('data.2.billing.status', 'source_requires_review')
            ->assertJsonMissingPath('data.2.billing.invoice');
        $this->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.id', $credit->id)
            ->assertJsonPath('data.0.billing.status', 'source_requires_review')
            ->assertJsonMissingPath('data.0.billing.invoice');
        foreach (['charges', 'credits'] as $kind) {
            $this->get($path.'/csv?kind='.$kind)->assertOk()
                ->assertSee('source_requires_review')->assertDontSee($invoice->number);
            $this->get($path.'/pdf?kind='.$kind)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }

        $this->assertDatabaseCount('ocpi_test_invoice_receipts', 1);
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_journals', $journalCount);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_withholds_invoice_when_the_receipt_session_meter_history_requires_review(): void
    {
        [$owner, , , $invoice, $credit, , $original, $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('invoice_id', $invoice->id)->first();
        $journalCount = DB::table('finance_journals')->count();
        $records = ['charges' => $original, 'credits' => $credit];
        foreach ($records as $kind => $record) {
            $this->actingAs($owner)->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.id', $record->id)
                ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        }

        $this->assertSame(1, DB::table('ocpi_session_meter_history')
            ->where('record_id', $receipt->source_session_record_id)
            ->where('content_hash', $receipt->source_session_hash)
            ->update(['meter_regressed' => true]));

        foreach ($records as $kind => $record) {
            $this->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.id', $record->id)
                ->assertJsonPath('data.0.source.issues', fn (array $issues) => in_array('session_meter_history_requires_review', $issues, true))
                ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                ->assertJsonMissingPath('data.0.billing.invoice');
            $this->get($path.'/csv?kind='.$kind)->assertOk()
                ->assertSee('source_requires_review')->assertDontSee($invoice->number);
        }

        $this->assertDatabaseCount('ocpi_test_invoice_receipts', 1);
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_journals', $journalCount);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_requires_the_finalized_local_charging_transaction(): void
    {
        [$owner, , , $invoice, , , , $provider] = $this->scenario('KWD', 3, '0.251', 251, 500);
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $session = DB::table('charging_sessions')->where('id', $invoice->charging_session_id);
        $original = $session->first();
        $journalCount = DB::table('finance_journals')->count();
        $this->assertGreaterThan($invoice->subtotal_minor, $invoice->total_minor);
        $this->actingAs($owner);

        foreach ([
            ['status', 'charging'],
            ['stopped_at', null],
            ['created_at', '2020-01-01 00:00:00'],
            ['stopped_at', '2020-01-01 00:00:00'],
            ['energy_wh', $invoice->energy_wh + 1],
            ['currency', 'EUR'],
            ['total_minor', $invoice->total_minor],
            ['rate_minor_per_kwh', $original->rate_minor_per_kwh + 1],
        ] as [$field, $contradictory]) {
            $session->update([$field => $contradictory]);
            try {
                foreach (['charges', 'credits'] as $kind) {
                    $this->getJson($path.'?kind='.$kind)->assertOk()
                        ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                        ->assertJsonMissingPath('data.0.billing.invoice');
                    $this->get($path.'/csv?kind='.$kind)->assertOk()
                        ->assertSee('source_requires_review')->assertDontSee($invoice->number);
                }
            } finally {
                $session->update([$field => $original->{$field}]);
            }
        }

        foreach (['charges', 'credits'] as $kind) {
            $this->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
            $this->get($path.'/csv?kind='.$kind)->assertOk()->assertSee($invoice->number);
        }
        $this->assertDatabaseCount('finance_journals', $journalCount);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_requires_the_approved_invoice_snapshot_in_json_and_csv(): void
    {
        [$owner, , , $invoice, , , , $provider] = $this->scenario();
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $receipts = DB::table('ocpi_test_invoice_receipts')->where('invoice_id', $invoice->id);
        $ciphertext = $receipts->value('snapshot_ciphertext');
        $snapshot = json_decode(Crypt::decryptString($ciphertext), true, flags: JSON_THROW_ON_ERROR);
        $differentCommission = $invoice->commission_minor === 0 ? 10_000 : 0;
        $cases = [
            Crypt::encryptString(json_encode(array_replace($snapshot, ['minor_units' => 3]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['total_minor' => $invoice->total_minor + 1]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['tax_bps' => 1]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['tax_bps' => (string) $snapshot['tax_bps']]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['source_session_record_id' => $snapshot['source_session_record_id'] + 1]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['commission_bps' => $differentCommission]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['commission_bps' => (string) $snapshot['commission_bps']]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['rate_minor_per_kwh' => $snapshot['rate_minor_per_kwh'] + 1]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['rate_minor_per_kwh' => (string) $snapshot['rate_minor_per_kwh']]), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['started_at' => 'yesterday']), JSON_THROW_ON_ERROR)),
            Crypt::encryptString(json_encode(array_replace($snapshot, ['stopped_at' => '2020-01-01T00:00:00.000000Z']), JSON_THROW_ON_ERROR)),
            'unreadable snapshot',
        ];
        $journalCount = DB::table('finance_journals')->count();
        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);

        try {
            foreach ($cases as $invalidSnapshot) {
                $receipts->update(['snapshot_ciphertext' => $invalidSnapshot]);
                foreach (['charges', 'credits'] as $kind) {
                    $this->getJson($path.'?kind='.$kind)->assertOk()
                        ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                        ->assertJsonMissingPath('data.0.billing.invoice');
                    $this->get($path.'/csv?kind='.$kind)->assertOk()
                        ->assertSee('source_requires_review')->assertDontSee($invoice->number);
                }
            }
        } finally {
            $receipts->update(['snapshot_ciphertext' => $ciphertext]);
        }

        $this->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $this->assertDatabaseHas('finance_invoices', ['id' => $invoice->id, 'commission_minor' => $invoice->commission_minor, 'vendor_minor' => $invoice->vendor_minor]);
        $this->assertDatabaseCount('finance_journals', $journalCount);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_recomputes_subtotal_even_when_energy_projections_agree(): void
    {
        [$owner, , , $invoice, , , , $provider] = $this->scenario('KWD', 3, '0.251', 251, 500);
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('invoice_id', $invoice->id)->first();
        $session = DB::table('charging_sessions')->where('id', $invoice->charging_session_id);
        $order = DB::table('ocpi_roaming_orders')->where('id', $receipt->order_id);
        $snapshot = json_decode(Crypt::decryptString($receipt->snapshot_ciphertext), true, flags: JSON_THROW_ON_ERROR);
        $contradictoryEnergy = $invoice->energy_wh + 1000;
        $projection = null;
        Invoice::retrieved(static function (Invoice $read) use ($invoice, &$projection): void {
            if ($read->id === $invoice->id && $projection !== null) {
                $read->setAttribute('energy_wh', $projection);
            }
        });

        $this->actingAs($owner)->getJson($path.'?kind=charges')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $journalCount = DB::table('finance_journals')->count();
        $projection = $contradictoryEnergy;
        $session->update(['energy_wh' => $contradictoryEnergy]);
        $order->update(['energy_wh' => $contradictoryEnergy]);
        $snapshot['energy_wh'] = $contradictoryEnergy;
        $receipts = DB::table('ocpi_test_invoice_receipts')->where('invoice_id', $invoice->id);
        $receipts->update(['snapshot_ciphertext' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR))]);

        try {
            foreach (['charges', 'credits'] as $kind) {
                $this->getJson($path.'?kind='.$kind)->assertOk()
                    ->assertJsonPath('data.0.billing.status', 'source_requires_review')
                    ->assertJsonMissingPath('data.0.billing.invoice');
                $this->get($path.'/csv?kind='.$kind)->assertOk()
                    ->assertSee('source_requires_review')->assertDontSee($invoice->number);
            }
        } finally {
            $projection = null;
            $session->update(['energy_wh' => $invoice->energy_wh]);
            $order->update(['energy_wh' => $invoice->energy_wh]);
            $receipts->update(['snapshot_ciphertext' => $receipt->snapshot_ciphertext]);
        }

        $this->getJson($path.'?kind=credits')->assertOk()
            ->assertJsonPath('data.0.billing.invoice.id', $invoice->id);
        $this->assertDatabaseCount('finance_journals', $journalCount);
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_private_exports_preserve_exact_units_filters_and_credit_references_without_collection(): void
    {
        $this->enableArabicFixture();
        [$owner, $driver, $other, $invoice, $credit, $intent, , $provider] = $this->scenario('KWD', 3, '0.251', 251, 500);
        app(FinanceService::class)->creditUnpaid($invoice, $owner->id, $intent);
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation/';
        $response = $this->actingAs($owner)->get($path.'csv?kind=credits&currency=KWD')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
        $file = fopen('php://temp', 'w+');
        fwrite($file, $response->getContent());
        rewind($file);
        $headers = fgetcsv($file, escape: '');
        $row = array_combine($headers, fgetcsv($file, escape: ''));
        $this->assertFalse(fgetcsv($file, escape: ''));
        fclose($file);
        $this->assertSame('credit_reference', $row['kind']);
        $this->assertSame($invoice->number, $row['invoice']);
        $this->assertSame('3', $row['minor_units']);
        $this->assertSame((string) $invoice->total_minor, $row['noncash_credit_minor']);
        $this->assertSame('0', $row['paid_minor']);
        $this->assertSame('0', $row['due_minor']);
        $this->get($path.'pdf?locale=ar&kind=credits')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $this->get($path.'pdf')->getContent());
        $this->getJson($path.'csv?page=1')->assertUnprocessable();
        $this->actingAs($driver)->getJson($path.'csv')->assertNotFound();
        $this->actingAs($other)->getJson($path.'pdf')->assertNotFound();
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_partner_billing_serializes_audited_amounts_without_a_second_ledger_read(): void
    {
        [$owner, $driver, , $invoice, , , , $provider] = $this->scenario();
        $partialPayment = intdiv($invoice->total_minor, 2);
        app(FinanceService::class)->pay($invoice, $driver->id, $partialPayment, 'partner-audited-partial');
        $this->mock(FinanceService::class)->shouldNotReceive('summary');
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation';
        $this->actingAs($owner);

        foreach (['charges', 'credits'] as $kind) {
            $this->getJson($path.'?kind='.$kind)->assertOk()
                ->assertJsonPath('data.0.billing.status', 'test_invoice_linked')
                ->assertJsonPath('data.0.billing.state', 'partially_paid')
                ->assertJsonPath('data.0.billing.paid_minor', $partialPayment)
                ->assertJsonPath('data.0.billing.due_minor', $invoice->total_minor - $partialPayment)
                ->assertJsonPath('data.0.billing.ledger_balanced', true);

            $response = $this->get($path.'/csv?kind='.$kind)->assertOk();
            $file = fopen('php://temp', 'w+');
            fwrite($file, $response->getContent());
            rewind($file);
            $row = array_combine(fgetcsv($file, escape: ''), fgetcsv($file, escape: ''));
            fclose($file);
            $this->assertSame($invoice->number, $row['invoice']);
            $this->assertSame('test_invoice_linked', $row['billing_status']);
            $this->assertSame((string) $partialPayment, $row['paid_minor']);
            $this->assertSame((string) ($invoice->total_minor - $partialPayment), $row['due_minor']);
        }

        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_export_never_truncates_and_escapes_spreadsheet_formulas(): void
    {
        $export = new PartnerBillingExport;
        $row = ['external_id' => "\t=HYPERLINK(1)", 'country_code' => 'NL', 'party_id' => 'TST', 'credit' => false, 'currency' => 'EUR', 'source' => [], 'billing' => ['status' => 'not_invoiced']];
        $csv = $export->csv([$row]);
        $this->assertStringContainsString("'\t=HYPERLINK(1)", $csv);
        [$owner, , , , , , $original, $provider] = $this->scenario();
        $batch = [];
        for ($i = 0; $i < 249; $i++) {
            $batch[] = array_replace($original->payload, ['id' => 'export-bound-'.$i]);
        }
        app(RecordSynchronizer::class)->ingest($provider, 'cdrs', $batch);
        $path = '/api/ocpi/providers/'.$provider->id.'/billing-reconciliation/';
        $this->actingAs($owner)->getJson($path.'csv')->assertConflict();
        $this->getJson($path.'pdf')->assertConflict();
        $this->get($path.'csv?kind=credits')->assertOk();
        $this->assertDatabaseCount('finance_invoices', 1);
        $this->assertDatabaseCount('finance_payments', 0);
    }
}
