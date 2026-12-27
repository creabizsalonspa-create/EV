<?php

namespace Tests\Feature;

use App\Http\Controllers\FinanceReconciliationAuditController;
use App\Models\ChargingSession;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Services\Finance\FinanceService;
use App\Services\Finance\InvoiceReconciliationAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FinanceReconciliationAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth', 'throttle:platform-api'])->prefix('audit-test')
            ->group(base_path('routes/commercial_finance.php'));
    }

    private function fixture(int $rate = 100): array
    {
        $vendor = User::factory()->create(['role' => 'vendor']);
        $customer = User::factory()->create();
        $station = Station::create([
            'vendor_id' => $vendor->id, 'name' => 'Ledger review', 'country' => 'AE',
            'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55,
            'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50,
        ]);
        $reservation = Reservation::create([
            'user_id' => $customer->id, 'station_id' => $station->id,
            'starts_at' => now(), 'idempotency_key' => 'audit-'.$station->id,
        ]);
        $session = ChargingSession::create([
            'reservation_id' => $reservation->id, 'status' => 'stopped', 'energy_wh' => 1000,
            'rate_minor_per_kwh' => $rate, 'currency' => 'AED', 'total_minor' => $rate,
            'stopped_at' => now(),
        ]);

        return [$vendor, $customer, app(FinanceService::class)->issue($session, $customer->id)];
    }

    private function url(): string
    {
        return '/audit-test/finance/reconciliation-audit';
    }

    public function test_invoice_reconciliation_fails_closed_for_rounded_or_inexact_money_sources(): void
    {
        $exact = new \ReflectionMethod(
            InvoiceReconciliationAudit::class,
            'exactMinor'
        );
        $this->assertSame(0, $exact->invoke(null, 0));
        $this->assertSame(-9_007_199_254_740_991,
            $exact->invoke(null, '-9007199254740991'));
        $this->assertSame(9_007_199_254_740_991,
            $exact->invoke(null, '9007199254740991'));

        foreach ([
            100.0, -100.0, true, false, 0.1, '1.0', '1e2',
            '9007199254740992', '-9007199254740992',
            'not-a-minor-unit', '01', '+1', '-0', ' 1', '1 ',
        ] as $invalid) {
            try {
                $exact->invoke(null, $invalid);
                $this->fail('An unsafe financial amount passed: '.var_export($invalid, true));
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }

        [$vendor, $customer, $invoice] = $this->fixture();
        $before = DB::table('finance_journals')->count();
        $this->actingAs($vendor)->getJson($this->url())
            ->assertOk()->assertJsonPath('data.0.invoice_id', $invoice->id)
            ->assertJsonPath('data.0.status', 'reconciled')
            ->assertJsonPath('external_psp_or_bank_verified', false);
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_raw_invoice_snapshot_cannot_hide_fractional_amount_or_precision_behind_eloquent_cast(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        $audit = app(InvoiceReconciliationAudit::class);
        $raw = $invoice->getRawOriginal();
        $before = DB::table('finance_journals')->count();

        foreach ([
            ['total_minor' => 100.5],
            ['minor_units' => 2.5],
            ['minor_units' => 4],
            ['total_minor' => '9007199254740992'],
            ['evidence' => 'UNVERIFIED_IMPORT'],
            ['created_at' => '2026-02-30 00:00:00'],
        ] as $change) {
            // Hydrate the malformed snapshot in memory; never disable the
            // immutable database triggers to fabricate historical damage.
            $snapshot = $invoice->newFromBuilder(array_replace($raw, $change));
            try {
                $audit->inspect($snapshot);
                $this->fail('Inexact raw invoice source was accepted.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertSame('reconciled', $audit->inspect($invoice)['status']);
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_invoices', 1);
    }

    public function test_receipt_predating_its_balanced_journal_requires_attention(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        $journal = DB::table('finance_journals')->insertGetId([
            'invoice_id' => $invoice->id, 'kind' => 'payment',
            'idempotency_key' => 'audit-inverted-clock-'.$invoice->id,
            'fingerprint' => hash('sha256', 'audit-inverted-clock'),
            'currency' => $invoice->currency, 'amount_minor' => 50, 'created_at' => now(),
        ]);
        DB::table('finance_entries')->insert([
            ['journal_id' => $journal, 'account' => 'cash:simulator', 'debit_minor' => 50, 'credit_minor' => 0, 'created_at' => now()],
            ['journal_id' => $journal, 'account' => 'receivable:user:'.$customer->id, 'debit_minor' => 0, 'credit_minor' => 50, 'created_at' => now()],
        ]);
        DB::table('finance_payments')->insert([
            'invoice_id' => $invoice->id, 'journal_id' => $journal, 'actor_id' => $customer->id,
            'amount_minor' => 50, 'evidence' => 'SIMULATED', 'created_at' => now()->subMinute(),
        ]);
        $this->actingAs($vendor)->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.status', 'attention_required')
            ->assertJsonPath('data.0.issues', ['payment_journal_mismatch']);
        $this->assertDatabaseCount('finance_journals', 2);
        $this->assertDatabaseCount('finance_payments', 1);
    }

    public function test_payment_without_simulated_provenance_cannot_be_reported_as_reconciled(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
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
        $this->actingAs($vendor)->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.status', 'attention_required')
            ->assertJsonPath('data.0.issues', ['payment_journal_mismatch']);
        $csv = $this->get($this->url().'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('attention_required,payment_journal_mismatch', $csv);
        $this->assertDatabaseCount('finance_journals', 2);
        $this->assertDatabaseCount('finance_payments', 1);
    }

    public function test_zero_payment_source_is_flagged_even_when_journal_totals_balance(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        $journal = DB::table('finance_journals')->insertGetId([
            'invoice_id' => $invoice->id, 'kind' => 'payment',
            'idempotency_key' => 'audit-zero-payment-'.$invoice->id,
            'fingerprint' => str_repeat('c', 64), 'currency' => $invoice->currency,
            'amount_minor' => 0, 'created_at' => now(),
        ]);
        DB::table('finance_payments')->insert([
            'invoice_id' => $invoice->id, 'journal_id' => $journal,
            'actor_id' => $customer->id, 'amount_minor' => 0,
            'evidence' => 'SIMULATED', 'created_at' => now(),
        ]);
        $this->actingAs($vendor)->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.status', 'attention_required')
            ->assertJsonPath('data.0.issues', ['collection_out_of_bounds'])
            ->assertJsonPath('data.0.paid_minor', 0);
        $csv = $this->get($this->url().'/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('attention_required,collection_out_of_bounds', $csv);
        $this->assertDatabaseCount('finance_journals', 2);
        $this->assertDatabaseCount('finance_payments', 1);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_balanced_invoice_capture_refund_and_read_only_audit(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        $finance = app(FinanceService::class);
        $finance->pay($invoice, $customer->id, 100, 'audit-payment');
        $finance->refund($invoice, $vendor->id, 40, 'audit-refund', 'Review refund');
        $before = DB::table('finance_journals')->count();
        $this->actingAs($vendor)->getJson($this->url())->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.status', 'reconciled')
            ->assertJsonPath('data.0.issues', [])
            ->assertJsonPath('data.0.invoiced_minor', 100)
            ->assertJsonPath('data.0.paid_minor', 100)
            ->assertJsonPath('data.0.refunded_minor', 40)
            ->assertJsonPath('data.0.net_collected_minor', 60)
            ->assertJsonPath('data.0.amount_due_minor', 0)
            ->assertJsonPath('data.0.journal_count', 3)
            ->assertJsonPath('external_psp_or_bank_verified', false);
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_private_reconciliation_pdf_uses_the_same_page_and_access_as_the_audit(): void
    {
        $this->enableArabicFixture();
        [$vendor, $customer, $invoice] = $this->fixture();
        [$foreignVendor] = $this->fixture();
        $pdf = $this->url().'/pdf';
        $scope = '?currency=AED&vendor_id='.$vendor->id.'&per_page=1&page=1';
        $before = DB::table('finance_journals')->count();

        $this->actingAs($customer)->get($pdf.$scope)->assertForbidden();
        $this->actingAs($vendor)->get($pdf.'?vendor_id='.$foreignVendor->id)->assertNotFound();
        $this->get($pdf.'?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
        $this->get($pdf.'?locale=fr')->assertUnprocessable()->assertJsonValidationErrors('locale');
        $snapshot = $this->getJson($this->url().$scope)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.invoice_id', $invoice->id)
            ->json('snapshot_id');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $snapshot);
        $this->get($pdf.$scope.'&expected_snapshot_id=bad')->assertUnprocessable();
        $this->get($pdf.$scope.'&expected_snapshot_id='.str_repeat('0', 64))
            ->assertConflict()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($pdf.'?per_page=1&page=2&expected_snapshot_id='.$snapshot)->assertConflict();

        foreach (['en', 'ar'] as $locale) {
            $body = $this->get($pdf.$scope.'&locale='.$locale.'&expected_snapshot_id='.$snapshot)
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('Content-Disposition', 'attachment; filename="simulated-finance-reconciliation-page.pdf"')
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->getContent();
            $this->assertStringStartsWith('%PDF-', $body);
            $this->assertStringContainsString('%%EOF', substr($body, -64));
        }
        $this->get($pdf.'?per_page=1&page=2')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_reviewed_csv_and_pdf_reject_a_changed_ledger_snapshot(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        $scope = '?currency=AED&per_page=1&page=1';
        $this->actingAs($vendor);
        $snapshot = $this->getJson($this->url().$scope)->assertOk()
            ->assertJsonPath('data.0.paid_minor', 0)->json('snapshot_id');
        $csv = $this->url().'/export';
        $pdf = $this->url().'/pdf';
        $this->get($csv.$scope.'&expected_snapshot_id=invalid')->assertUnprocessable();
        $this->get($csv.$scope.'&expected_snapshot_id='.$snapshot)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        app(FinanceService::class)->pay($invoice, $customer->id, 100, 'audit-snapshot-payment');
        $before = DB::table('finance_journals')->count();
        foreach ([$csv, $pdf] as $path) {
            $this->get($path.$scope.'&expected_snapshot_id='.$snapshot)->assertConflict()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonMissingPath('data');
        }
        $fresh = $this->getJson($this->url().$scope)->assertOk()
            ->assertJsonPath('data.0.paid_minor', 100)->json('snapshot_id');
        $this->assertNotSame($snapshot, $fresh);
        $this->get($csv.$scope.'&expected_snapshot_id='.$fresh)->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        $this->get($pdf.$scope.'&expected_snapshot_id='.$fresh)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_payments', 1);
    }

    public function test_reconciliation_disclosure_audit_is_scoped_and_excludes_stale_exports(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        [$foreignVendor] = $this->fixture();
        $scope = '?vendor_id='.$vendor->id.'&currency=AED&per_page=1&page=1';
        $subject = 'vendor:'.$vendor->id.':currency:AED:from:all:to:all:page:1:limit:1';
        $this->actingAs($customer)->getJson($this->url().$scope)->assertForbidden();
        $this->actingAs($vendor)->getJson($this->url().'?vendor_id='.$foreignVendor->id)->assertNotFound();
        $this->getJson($this->url().'?vendor_id=9007199254740992')->assertUnprocessable();
        $snapshot = $this->getJson($this->url().$scope)->assertOk()->json('snapshot_id');
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $snapshot);
        $subject .= ':snapshot:'.$snapshot;
        foreach (['export', 'pdf'] as $endpoint) {
            $this->get($this->url().'/'.$endpoint.$scope.'&expected_snapshot_id='.str_repeat('0', 64))
                ->assertConflict();
            $this->get($this->url().'/'.$endpoint.$scope.'&expected_snapshot_id='.$snapshot)->assertOk();
        }
        $events = DB::table('audit_events')->where('action', 'like', 'finance.private_reconciliation.%')->get();
        $this->assertCount(3, $events);
        foreach (['json', 'csv', 'pdf'] as $format) {
            $this->assertDatabaseHas('audit_events', [
                'actor_id' => $vendor->id,
                'action' => 'finance.private_reconciliation.'.$format.'_prepared',
                'subject' => $subject,
            ]);
        }
        $this->assertStringNotContainsString($invoice->number, $events->toJson());
        $this->assertLessThanOrEqual(255, strlen($subject));
        // A different reviewed scope must leave distinct content evidence.
        $otherScope = '?currency=USD&per_page=1&page=1';
        $otherSnapshot = $this->getJson($this->url().$otherScope)->assertOk()->json('snapshot_id');
        $this->assertNotSame($snapshot, $otherSnapshot);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $vendor->id,
            'action' => 'finance.private_reconciliation.json_prepared',
            'subject' => 'vendor:'.$vendor->id.':currency:USD:from:all:to:all:page:1:limit:1:snapshot:'.$otherSnapshot,
        ]);
        $before = DB::table('finance_journals')->count();
        DB::table('users')->where('id', $vendor->id)->increment('auth_epoch');
        $this->getJson($this->url().$scope)->assertConflict();
        $this->get($this->url().'/export'.$scope)->assertConflict();
        $this->get($this->url().'/pdf'.$scope)->assertConflict();
        $this->assertSame(4, DB::table('audit_events')->where('action', 'like', 'finance.private_reconciliation.%')->count());
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_role_tenant_filters_and_scoped_csv_export(): void
    {
        [$owner, $customer, $invoice] = $this->fixture();
        [$foreignOwner, $foreignCustomer, $foreignInvoice] = $this->fixture();
        $this->actingAs($customer)->getJson($this->url())->assertForbidden();
        $this->actingAs($owner)->getJson($this->url())->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.invoice_id', $invoice->id);
        $this->getJson($this->url().'?currency=USD')->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->url().'?per_page=26')->assertUnprocessable();
        foreach (['page=0', 'page=-1', 'page=10001', 'page=not-a-page'] as $invalid) {
            $this->getJson($this->url().'?'.$invalid)->assertUnprocessable();
            $this->get($this->url().'/export?'.$invalid)->assertUnprocessable();
        }
        $this->getJson($this->url().'?per_page=1&page=2')->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('total', 1)
            ->assertJsonCount(0, 'data');
        $this->get($this->url().'/export?per_page=1&page=2')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->getJson($this->url().'?from=2027-10-02&to=2027-10-01')->assertUnprocessable();
        $csv = $this->get($this->url().'/export?per_page=1');
        $csv->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $body = $csv->streamedContent();
        $this->assertStringContainsString($invoice->number, $body);
        $this->assertStringNotContainsString($foreignInvoice->number, $body);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson($this->url().'?per_page=1')->assertOk()
            ->assertJsonPath('total', 2)->assertJsonCount(1, 'data');
        $this->actingAs($foreignOwner)->getJson($this->url())->assertOk()->assertJsonPath('total', 1);
    }

    public function test_selected_vendor_and_date_scope_is_identical_for_admin_json_and_csv(): void
    {
        [$owner, $customer, $invoice] = $this->fixture();
        [$foreignOwner, $foreignCustomer, $foreignInvoice] = $this->fixture();
        $before = DB::table('finance_journals')->count();
        $scope = '?vendor_id='.$owner->id.'&currency=AED&from='.now()->toDateString().'&to='.now()->toDateString();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson($this->url().$scope)->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.invoice_id', $invoice->id)
            ->assertJsonPath('scope.vendor_id', $owner->id)
            ->assertJsonPath('scope.currency', 'AED')
            ->assertJsonPath('scope.from', now()->toDateString())
            ->assertJsonPath('scope.to', now()->toDateString());
        $csv = $this->get($this->url().'/export'.$scope)->assertOk()->streamedContent();
        $this->assertStringContainsString($invoice->number, $csv);
        $this->assertStringNotContainsString($foreignInvoice->number, $csv);
        $this->getJson($this->url().'?vendor_id=0001')->assertUnprocessable();
        $this->get($this->url().'/export?vendor_id=0001')->assertUnprocessable();
        $this->getJson($this->url().'?to=1900-01-01')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($owner)->getJson($this->url().'?vendor_id='.$foreignOwner->id)->assertNotFound();
        $this->get($this->url().'/export?vendor_id='.$foreignOwner->id)->assertNotFound();
        $this->getJson($this->url().$scope)->assertOk()->assertJsonPath('total', 1);
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_reconciliation_csv_is_spreadsheet_literal_and_exact_without_changing_immutable_invoices(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        $before = DB::table('finance_journals')->count();
        // Issued invoice numbers are immutable, so the source must not be
        // overwritten simply to simulate an untrusted imported reference.
        $encode = new \ReflectionMethod(
            FinanceReconciliationAuditController::class,
            'literalCsv'
        );
        foreach (['=HYPERLINK("https://unsafe.test","open")', '+SUM(3,5)',
            '-CMD', '@DDE', "\t=source", "\u{200B}=hidden",
            "\u{202E}@bidi", "\u{FEFF}+bom", "\u{00A0}=nbsp"] as $formula) {
            $this->assertSame("'".$formula, $encode->invoke(null, $formula));
        }
        $this->assertSame($invoice->number,
            $encode->invoke(null, $invoice->number));

        $this->actingAs($vendor)->getJson($this->url())
            ->assertOk()->assertJsonPath('data.0.invoice_number', $invoice->number);
        $csv = $this->get($this->url().'/export');
        $csv->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringContainsString($invoice->number, $csv->streamedContent());
        $this->assertDatabaseHas('finance_invoices', [
            'id' => $invoice->id, 'number' => $invoice->number,
        ]);
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_payments', 0);
    }

    public function test_revoked_vendor_and_admin_snapshots_cannot_read_private_reconciliation_or_csv(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin']);
        $before = DB::table('finance_journals')->count();

        foreach ([$vendor, $admin] as $actor) {
            $record = DB::table('users')->where('id', $actor->id)
                ->first(['role', 'account_status', 'auth_epoch', 'password']);
            $original = [
                'role' => $record->role,
                'account_status' => $record->account_status,
                'auth_epoch' => $record->auth_epoch,
                'password' => $record->password,
            ];
            $this->actingAs($actor);
            $this->getJson($this->url())->assertOk()->assertJsonPath('total', 1);

            foreach ([
                ['role' => 'customer'],
                ['account_status' => 'suspended'],
                ['auth_epoch' => (int) $record->auth_epoch + 1],
                ['password' => Hash::make('changed-private-finance-session')],
            ] as $change) {
                // Simulates revocation in another request without refreshing
                // the already-authenticated in-memory request identity.
                DB::table('users')->where('id', $actor->id)->update($change);
                $this->getJson($this->url())->assertConflict();
                $this->get($this->url().'/export')->assertConflict();
                DB::table('users')->where('id', $actor->id)->update($original);
            }
        }

        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_invoices', 1);
    }

    public function test_zero_value_invoice_does_not_require_artificial_ledger_lines(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture(0);
        $this->assertDatabaseCount('finance_entries', 0);
        $this->actingAs($vendor)->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.status', 'reconciled')
            ->assertJsonPath('data.0.invoiced_minor', 0)
            ->assertJsonPath('data.0.journal_count', 1);
    }

    public function test_balanced_but_misposted_payment_is_flagged_without_rewriting_the_ledger(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        // Construct a balanced, source-linked journal with the wrong credit
        // account: traditional debit=credit tests alone would accept this.
        $journal = DB::table('finance_journals')->insertGetId([
            'invoice_id' => $invoice->id,
            'kind' => 'payment',
            'idempotency_key' => 'audit-mispost-'.$invoice->id,
            'fingerprint' => str_repeat('a', 64),
            'currency' => $invoice->currency,
            'amount_minor' => 25,
            'created_at' => now(),
        ]);
        DB::table('finance_entries')->insert([
            [
                'journal_id' => $journal, 'account' => 'cash:simulator',
                'debit_minor' => 25, 'credit_minor' => 0, 'created_at' => now(),
            ],
            [
                'journal_id' => $journal, 'account' => 'vendor_payable:'.$vendor->id,
                'debit_minor' => 0, 'credit_minor' => 25, 'created_at' => now(),
            ],
        ]);
        DB::table('finance_payments')->insert([
            'invoice_id' => $invoice->id, 'journal_id' => $journal,
            'actor_id' => $customer->id, 'amount_minor' => 25,
            'evidence' => 'SIMULATED', 'created_at' => now(),
        ]);

        $this->actingAs($vendor)->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.status', 'attention_required')
            ->assertJsonPath('data.0.issues.0', 'journal_accounts_mismatch')
            ->assertJsonPath('data.0.paid_minor', 25);
        $this->assertDatabaseCount('finance_journals', 2);
        $this->assertDatabaseCount('finance_payments', 1);
    }

    public function test_orphan_journal_is_detected_without_mutating_financial_records(): void
    {
        [$vendor, $customer, $invoice] = $this->fixture();
        DB::table('finance_journals')->insert([
            'invoice_id' => $invoice->id, 'kind' => 'payment',
            'idempotency_key' => 'audit-orphan-'.$invoice->id,
            'fingerprint' => str_repeat('f', 64), 'currency' => $invoice->currency,
            'amount_minor' => 50, 'created_at' => now(),
        ]);
        $this->actingAs($vendor)->getJson($this->url())->assertOk()
            ->assertJsonPath('data.0.status', 'attention_required')
            ->assertJsonPath('data.0.journal_count', 2)
            ->assertJsonPath('data.0.issues.0', 'journal_unbalanced')
            ->assertJsonPath('data.0.issues.1', 'unlinked_financial_journal');
        $this->assertDatabaseCount('finance_payments', 0);
        $this->assertDatabaseCount('finance_journals', 2);
    }
}
