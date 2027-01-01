<?php

namespace Tests\Feature;

use App\Http\Controllers\CommercialFinanceController;
use App\Models\ChargingSession;
use App\Models\Finance\SessionQuote;
use App\Models\Finance\TariffVersion;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Services\Finance\FinanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CommercialFinanceTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(int $taxBps = 0, ?int $captured = null, bool $delayCapture = false): array
    {
        $v = User::factory()->create(['role' => 'vendor']);
        $u = User::factory()->create();
        $s = Station::create(['vendor_id' => $v->id, 'name' => 'Refund fixture', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55, 'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50]);
        $r = Reservation::create(['user_id' => $u->id, 'station_id' => $s->id, 'starts_at' => now(), 'idempotency_key' => 'refund-fixture']);
        $session = ChargingSession::create(['reservation_id' => $r->id, 'status' => 'stopped', 'energy_wh' => 1000, 'rate_minor_per_kwh' => 100, 'currency' => 'AED', 'total_minor' => 100, 'stopped_at' => now()]);
        $f = app(FinanceService::class);
        if ($taxBps > 0) {
            $admin = User::factory()->create(['role' => 'admin']);
            $tariff = TariffVersion::create(['station_id' => $s->id, 'created_by' => $admin->id, 'rate_minor_per_kwh' => 100, 'tax_bps' => $taxBps, 'commission_bps' => 0, 'currency' => 'AED', 'minor_units' => 2, 'effective_from' => now()->subMinute()]);
            $f->snapshotSession($session, $tariff);
        }
        $i = $f->issue($session, $u->id);
        if ($delayCapture) {
            $this->travel(2)->minutes();
        }
        $f->pay($i, $u->id, $captured ?? $i->total_minor, 'paid');

        return [$u, $v, $i];
    }

    public function test_customer_request_vendor_review_credit_note_and_private_report(): void
    {
        [$u,$v,$i] = $this->fixture();
        $this->actingAs($u)->getJson('/api/finance/invoices/'.$i->id.'/source-credits')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('invoice_id', $i->id)
            ->assertJsonPath('total', 0)->assertJsonPath('financial_authority', false)->assertJsonCount(0, 'data');
        $body = ['amount_minor' => 60, 'reason' => 'Service issue', 'idempotency_key' => 'refund-one'];
        $a = $this->actingAs($u)->postJson("/api/finance/invoices/$i->id/refund-requests", $body)->assertCreated()->json();
        $this->postJson("/api/finance/invoices/$i->id/refund-requests", $body)->assertOk()->assertJsonPath('id', $a['id']);
        $this->postJson("/api/finance/invoices/$i->id/refund-requests", array_replace($body, ['amount_minor' => 61]))->assertConflict();
        $this->postJson("/api/finance/invoices/$i->id/refund-requests", array_replace($body, ['idempotency_key' => 'another', 'amount_minor' => 41]))->assertConflict();
        $this->postJson('/api/finance/refund-requests/'.$a['id'].'/review', ['decision' => 'approve', 'note' => 'accepted'])->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson('/api/finance/refund-requests')->assertJsonCount(0, 'data');
        $this->actingAs($v)->postJson('/api/finance/refund-requests/'.$a['id'].'/review', ['decision' => 'approve', 'note' => 'accepted'])->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson('/api/finance/refund-requests/'.$a['id'].'/review', ['decision' => 'approve', 'note' => 'accepted'])->assertOk();
        $this->assertDatabaseCount('finance_refunds', 1);
        $this->getJson('/api/finance/report')->assertOk()->assertJsonPath('groups.0.refunded_minor', 60)->assertJsonPath('groups.0.net_collected_minor', 40);
        $this->actingAs($u)->getJson('/api/finance/report')->assertJsonMissingPath('groups.0.commission_minor')->assertJsonPath('groups.0.invoice_count', 1);
        $this->actingAs(User::factory()->create())->getJson('/api/finance/report')->assertJsonCount(0, 'groups');
    }

    public function test_private_refund_requests_never_echo_idempotency_secrets_while_preserving_exact_one_refund(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture();
        $key = 'raw-private-customer-replay-nonce-11-23';
        $body = [
            'amount_minor' => 40, 'reason' => 'Original invoice dispute',
            'idempotency_key' => $key,
        ];
        $url = '/api/finance/invoices/'.$invoice->id.'/refund-requests';

        $this->actingAs($customer);
        $created = $this->postJson($url, $body)->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonMissingPath('request_key')
            ->assertJsonMissingPath('fingerprint');
        $id = $created->json('id');
        $this->assertDatabaseHas('finance_refund_requests', [
            'id' => $id, 'user_id' => $customer->id, 'request_key' => $key,
            'status' => 'pending',
        ]);
        $this->assertStringNotContainsString($key, $created->getContent());

        $this->postJson($url, $body)->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonMissingPath('request_key')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/finance/refund-requests')
            ->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonMissingPath('data.0.request_key');

        $this->actingAs($vendor);
        $this->getJson('/api/finance/refund-requests')
            ->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonMissingPath('data.0.request_key');
        $review = ['decision' => 'approve', 'note' => 'Provider mock only'];
        $this->postJson('/api/finance/refund-requests/'.$id.'/review', $review)
            ->assertOk()->assertJsonPath('status', 'approved')
            ->assertJsonMissingPath('request_key')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/finance/refund-requests/'.$id.'/review', $review)
            ->assertOk()->assertJsonMissingPath('request_key');
        $this->assertDatabaseCount('finance_refunds', 1);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/finance/refund-requests')
            ->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonMissingPath('data.0.request_key');
        $this->actingAs($customer)->getJson('/api/finance/refund-requests')
            ->assertOk()->assertJsonMissingPath('data.0.fingerprint');
        $this->assertDatabaseHas('finance_refund_requests', [
            'id' => $id, 'request_key' => $key, 'status' => 'approved',
        ]);
        $this->assertDatabaseCount('finance_refunds', 1);
    }

    public function test_refund_post_only_acknowledgement_binds_original_request_without_echoing_replay_key(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture();
        $url = '/api/finance/invoices/'.$invoice->id.'/refund-requests';
        $key = 'synthetic-private-original-key';
        $body = ['amount_minor' => 20, 'reason' => 'Synthetic private receipt', 'idempotency_key' => $key];
        $created = $this->actingAs($customer)->postJson($url, $body)->assertCreated()
            ->assertJsonMissingPath('request_key')
            ->assertHeader('Cache-Control', 'no-store, private');
        $id = $created->json('id');
        $expected = hash('sha256', 'refund-request-v1:'.$customer->id.':'.$invoice->id.':'.$id.':'.$key);
        $created->assertJsonPath('request_receipt', $expected);
        $this->assertStringNotContainsString($key, $created->getContent());
        $this->postJson($url, $body)->assertOk()->assertJsonPath('id', $id)
            ->assertJsonPath('request_receipt', $expected)
            ->assertJsonMissingPath('request_key');
        $this->postJson($url, array_replace($body, ['amount_minor' => 21]))->assertConflict();

        // A separate request with the same economic terms has another identity.
        $second = $this->postJson($url, array_replace($body, ['idempotency_key' => 'synthetic-second-key']))->assertCreated();
        $this->assertNotSame($id, $second->json('id'));
        $this->assertNotSame($expected, $second->json('request_receipt'));
        $this->getJson('/api/finance/refund-requests')->assertOk()
            ->assertJsonMissingPath('data.0.request_receipt')
            ->assertJsonMissingPath('data.1.request_receipt');
        $this->actingAs($vendor)->getJson('/api/finance/refund-requests')
            ->assertOk()->assertJsonMissingPath('data.0.request_receipt');
        $this->postJson('/api/finance/refund-requests/'.$id.'/review', [
            'decision' => 'reject', 'note' => 'Synthetic reviewer decision',
        ])->assertOk()->assertJsonMissingPath('request_receipt')
            ->assertJsonMissingPath('request_key');
        $this->assertDatabaseCount('finance_refund_requests', 2);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_private_refund_validation_never_precedes_current_account_and_invoice_authorization(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture();
        $url = '/api/finance/invoices/'.$invoice->id.'/refund-requests';
        $this->actingAs($customer)->postJson($url, [
            'amount_minor' => 0,
        ])->assertUnprocessable();

        $created = $this->postJson($url, [
            'amount_minor' => 10, 'reason' => 'Review source',
            'idempotency_key' => 'authorized-only',
        ])->assertCreated();
        $id = $created->json('id');
        $this->actingAs(User::factory()->create())
            ->postJson('/api/finance/refund-requests/'.$id.'/review', [
                'decision' => 'forged', 'note' => '',
            ])->assertNotFound();
        $this->actingAs($vendor)->postJson('/api/finance/refund-requests/'.$id.'/review', [
            'decision' => 'forged', 'note' => '',
        ])->assertUnprocessable();

        // Deliberately retain the old authenticated Laravel model while
        // revoking the actual persisted finance-review account role.
        DB::table('users')->where('id', $vendor->id)
            ->update(['role' => 'customer']);
        $this->postJson('/api/finance/refund-requests/'.$id.'/review', [
            'decision' => 'forged', 'note' => '',
        ])->assertConflict();
        $this->assertDatabaseHas('finance_refund_requests', [
            'id' => $id, 'status' => 'pending',
        ]);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_aggregate_reporting_refuses_browser_inexact_minor_unit_integer_before_json_serialization(): void
    {
        $method = new \ReflectionMethod(
            CommercialFinanceController::class,
            'exactAggregate'
        );
        $this->assertSame(0, $method->invoke(null, '0'));
        $this->assertSame(9_007_199_254_740_991,
            $method->invoke(null, '9007199254740991'));

        foreach ([
            '-1', '9007199254740992', '99999999999999999999999',
            '1.5', 1.5, 'garbled',
        ] as $unsafe) {
            try {
                $method->invoke(null, $unsafe);
                $this->fail('Unsafe aggregate passed integer validation: '.json_encode($unsafe));
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
    }

    public function test_net_invoice_allocations_reject_over_reversals_even_when_components_are_exact(): void
    {
        $method = new \ReflectionMethod(CommercialFinanceController::class, 'netAllocation');
        $max = 9_007_199_254_740_991;
        $this->assertSame($max, $method->invoke(null, $max, 0, 0));
        $this->assertSame(0, $method->invoke(null, $max, $max - 1, 1));
        $this->assertSame(20, $method->invoke(null, 100, 40, 40));

        foreach ([[0, 1, 0], [100, 50, 51], [$max, $max, 1], [0, $max, $max]] as $amounts) {
            try {
                $method->invoke(null, ...$amounts);
                $this->fail('Over-reversed invoice allocation was accepted.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
    }

    public function test_matching_group_total_cannot_hide_wrong_denomination_or_offsetting_postings(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture();
        $this->actingAs($customer)->getJson('/api/finance/report')->assertOk()
            ->assertJsonPath('groups.0.paid_minor', 100);

        foreach ([50, -50] as $index => $amount) {
            $journal = DB::table('finance_journals')->insertGetId([
                'invoice_id' => $invoice->id, 'kind' => 'payment',
                'idempotency_key' => 'report-bad-import-'.$index,
                'fingerprint' => hash('sha256', 'report-bad-import-'.$index),
                'currency' => $index === 0 ? 'USD' : 'AED',
                'amount_minor' => $amount, 'created_at' => now(),
            ]);
            DB::table('finance_payments')->insert([
                'invoice_id' => $invoice->id, 'journal_id' => $journal,
                'actor_id' => $customer->id, 'amount_minor' => $amount,
                'evidence' => 'SIMULATED', 'created_at' => now(),
            ]);
        }

        $before = DB::table('finance_journals')->count();
        foreach ([$customer, $vendor, User::factory()->create(['role' => 'admin'])] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/report?currency=AED')
                ->assertConflict()->assertJsonMissingPath('groups');
            $this->getJson('/api/finance/report?currency=USD')->assertOk()->assertJsonCount(0, 'groups');
        }
        $this->actingAs(User::factory()->create())->getJson('/api/finance/report')
            ->assertOk()->assertJsonCount(0, 'groups');
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_per_invoice_tax_reversals_cannot_exceed_original_tax(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture(500);
        $this->assertSame(5, $invoice->tax_minor);
        $this->actingAs($vendor)->getJson('/api/finance/report')->assertOk()
            ->assertJsonPath('groups.0.paid_minor', 105);
        foreach ([1, 2] as $index) {
            $journal = DB::table('finance_journals')->insertGetId([
                'invoice_id' => $invoice->id, 'kind' => 'refund',
                'idempotency_key' => 'tax-ceiling-'.$index,
                'fingerprint' => hash('sha256', 'tax-ceiling-'.$index),
                'currency' => 'AED', 'amount_minor' => 5, 'created_at' => now(),
            ]);
            DB::table('finance_refunds')->insert([
                'invoice_id' => $invoice->id, 'journal_id' => $journal, 'actor_id' => $vendor->id,
                'credit_note_number' => 'SIM-CN-TAX-CEILING-'.$index, 'amount_minor' => 5,
                'tax_minor' => 5, 'commission_minor' => 0, 'vendor_minor' => 0,
                'reason' => 'Synthetic contradictory tax allocation', 'evidence' => 'SIMULATED', 'created_at' => now(),
            ]);
        }
        $before = DB::table('finance_journals')->count();
        foreach ([$customer, $vendor, User::factory()->create(['role' => 'admin'])] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/report')
                ->assertConflict()->assertJsonMissingPath('groups');
        }
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_report_rejects_unlinked_financial_journal_without_leaking_other_vendor_data(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture();
        $this->actingAs($vendor)->getJson('/api/finance/report')->assertOk()
            ->assertJsonPath('groups.0.paid_minor', 100);
        DB::table('finance_journals')->insert([
            'invoice_id' => $invoice->id, 'kind' => 'refund',
            'idempotency_key' => 'report-orphan-refund',
            'fingerprint' => hash('sha256', 'report-orphan-refund'),
            'currency' => 'AED', 'amount_minor' => 10, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        foreach ([$customer, $vendor, User::factory()->create(['role' => 'admin'])] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/report')
                ->assertConflict()->assertJsonMissingPath('groups');
        }
        $this->actingAs(User::factory()->create(['role' => 'vendor']))
            ->getJson('/api/finance/report')->assertOk()->assertJsonCount(0, 'groups');
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_report_rejects_duplicate_or_inconsistent_issuance_journal(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture();
        $this->actingAs($vendor)->getJson('/api/finance/report')->assertOk()
            ->assertJsonPath('groups.0.invoiced_minor', 100);
        // Append an inconsistent imported issuance without mutating the
        // original immutable journal (including on PostgreSQL).
        DB::table('finance_journals')->insert([
            'invoice_id' => $invoice->id, 'kind' => 'invoice',
            'idempotency_key' => 'report-duplicate-issuance',
            'fingerprint' => hash('sha256', 'report-duplicate-issuance'),
            'currency' => 'USD', 'amount_minor' => 100, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        foreach ([$customer, $vendor, User::factory()->create(['role' => 'admin'])] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/report')
                ->assertConflict()->assertJsonMissingPath('groups');
        }
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_report_rejects_receipt_recorded_before_its_immutable_journal(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture(500);
        $this->actingAs($vendor)->getJson('/api/finance/report')->assertOk()
            ->assertJsonPath('groups.0.paid_minor', 105);
        $journal = DB::table('finance_journals')->insertGetId([
            'invoice_id' => $invoice->id, 'kind' => 'refund',
            'idempotency_key' => 'report-before-journal',
            'fingerprint' => hash('sha256', 'report-before-journal'),
            'currency' => 'AED', 'amount_minor' => 5, 'created_at' => now()->addMinute(),
        ]);
        DB::table('finance_refunds')->insert([
            'invoice_id' => $invoice->id, 'journal_id' => $journal, 'actor_id' => $vendor->id,
            'credit_note_number' => 'SIM-CN-BEFORE-JOURNAL', 'amount_minor' => 5,
            'tax_minor' => 5, 'commission_minor' => 0, 'vendor_minor' => 0,
            'reason' => 'Synthetic receipt predates its posting', 'evidence' => 'SIMULATED', 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        foreach ([$customer, $vendor, User::factory()->create(['role' => 'admin'])] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/report')
                ->assertConflict()->assertJsonMissingPath('groups');
        }
        $this->actingAs(User::factory()->create(['role' => 'vendor']))
            ->getJson('/api/finance/report')->assertOk()->assertJsonCount(0, 'groups');
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_refunds', 1);
    }

    public function test_report_rejects_refund_before_capture_even_when_lifetime_totals_reconcile(): void
    {
        $this->freezeTime();
        [$customer, $vendor, $invoice] = $this->fixture(500, delayCapture: true);
        // Import a refund between invoice issuance and the later capture,
        // without changing any existing immutable financial record.
        $issued = $invoice->created_at;
        $this->travel(2)->minutes();
        $journal = DB::table('finance_journals')->insertGetId([
            'invoice_id' => $invoice->id, 'kind' => 'refund',
            'idempotency_key' => 'report-before-capture',
            'fingerprint' => hash('sha256', 'report-before-capture'),
            'currency' => 'AED', 'amount_minor' => 5, 'created_at' => $issued->copy()->addMinute(),
        ]);
        DB::table('finance_refunds')->insert([
            'invoice_id' => $invoice->id, 'journal_id' => $journal, 'actor_id' => $vendor->id,
            'credit_note_number' => 'SIM-CN-BEFORE-CAPTURE', 'amount_minor' => 5,
            'tax_minor' => 5, 'commission_minor' => 0, 'vendor_minor' => 0,
            'reason' => 'Synthetic invalid cash chronology', 'evidence' => 'SIMULATED',
            'created_at' => $issued->copy()->addMinute(),
        ]);
        $before = DB::table('finance_journals')->count();
        foreach ([$customer, $vendor, User::factory()->create(['role' => 'admin'])] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/report')
                ->assertConflict()->assertJsonMissingPath('groups');
        }
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_report_rejects_invoice_linked_to_foreign_vendor_quote(): void
    {
        $this->freezeTime();
        [$customer, $vendor, $invoice] = $this->fixture();
        $this->actingAs($vendor)->getJson('/api/finance/report')->assertOk()
            ->assertJsonPath('groups.0.invoiced_minor', 100);
        $reservation = Reservation::whereKey(ChargingSession::findOrFail($invoice->charging_session_id)->reservation_id)->firstOrFail();
        $second = Reservation::create(['user_id' => $customer->id, 'station_id' => $reservation->station_id,
            'starts_at' => now()->addMinute(), 'idempotency_key' => 'report-foreign-quote']);
        $session = ChargingSession::create(['reservation_id' => $second->id, 'status' => 'stopped',
            'energy_wh' => 1000, 'rate_minor_per_kwh' => 100, 'currency' => 'AED', 'total_minor' => 100, 'stopped_at' => now()]);
        $foreign = User::factory()->create(['role' => 'vendor']);
        $quote = SessionQuote::create([
            'charging_session_id' => $session->id, 'user_id' => $customer->id, 'vendor_id' => $foreign->id,
            'country' => 'AE', 'currency' => 'AED', 'minor_units' => 2, 'rate_minor_per_kwh' => 100,
            'tax_bps' => 0, 'commission_bps' => 0, 'evidence' => 'SIMULATED',
        ]);
        $record = $invoice->getAttributes();
        unset($record['id']);
        $imported = DB::table('finance_invoices')->insertGetId(array_replace($record, [
            'number' => 'SIM-report-foreign-quote', 'charging_session_id' => $session->id, 'quote_id' => $quote->id,
            'created_at' => now(),
        ]));
        DB::table('finance_journals')->insert([
            'invoice_id' => $imported, 'kind' => 'invoice', 'idempotency_key' => 'report-foreign-quote',
            'fingerprint' => hash('sha256', 'report-foreign-quote'), 'currency' => 'AED',
            'amount_minor' => 100, 'created_at' => now(),
        ]);
        $before = DB::table('finance_journals')->count();
        foreach ([$customer, $vendor, User::factory()->create(['role' => 'admin'])] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/report')->assertConflict()->assertJsonMissingPath('groups');
        }
        $this->actingAs($foreign)->getJson('/api/finance/report')->assertOk()->assertJsonCount(0, 'groups');
        $this->assertSame($before, DB::table('finance_journals')->count());
        $this->assertDatabaseCount('finance_invoices', 2);
    }

    public function test_sqlite_total_accepts_exact_integer_boundary_only(): void
    {
        $method = new \ReflectionMethod(CommercialFinanceController::class, 'exactAggregate');
        $this->assertSame(9_007_199_254_740_991, $method->invoke(null, 9_007_199_254_740_991.0, true));
        $this->assertSame(0, $method->invoke(null, 0.0, true));
        foreach ([9_007_199_254_740_992.0, 0.5, INF, NAN, true] as $invalid) {
            try {
                $method->invoke(null, $invalid, true);
                $this->fail('Inexact aggregate was accepted.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
    }

    public function test_full_refund_report_retains_exact_zero_net_allocations(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture();
        app(FinanceService::class)->refund($invoice, $vendor->id, 100, 'report-full-refund', 'Full simulated reversal');
        $before = DB::table('finance_journals')->count();

        $this->actingAs($vendor)->getJson('/api/finance/report')
            ->assertOk()->assertJsonPath('groups.0.net_collected_minor', 0)
            ->assertJsonPath('groups.0.net_commission_allocated_minor', 0)
            ->assertJsonPath('groups.0.net_vendor_allocated_minor', 0);
        $this->actingAs($customer)->getJson('/api/finance/report')
            ->assertOk()->assertJsonPath('groups.0.net_collected_minor', 0)
            ->assertJsonMissingPath('groups.0.net_vendor_allocated_minor');
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_report_rejects_an_invoice_refund_hidden_by_another_invoices_capture(): void
    {
        [$customer, $vendor, $invoice] = $this->fixture(captured: 40);
        [, $otherVendor] = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/finance/report?currency=AED')->assertOk()
            ->assertJsonPath('groups.0.paid_minor', 140);

        $journal = DB::table('finance_journals')->insertGetId([
            'invoice_id' => $invoice->id, 'kind' => 'refund',
            'idempotency_key' => 'report-refund-exceeds-invoice-capture',
            'fingerprint' => hash('sha256', 'report-refund-exceeds-invoice-capture'),
            'currency' => 'AED', 'amount_minor' => 60, 'created_at' => now(),
        ]);
        DB::table('finance_refunds')->insert([
            'invoice_id' => $invoice->id, 'journal_id' => $journal, 'actor_id' => $vendor->id,
            'credit_note_number' => 'SIM-CN-REPORT-CAPTURE', 'amount_minor' => 60,
            'tax_minor' => 0, 'commission_minor' => 0, 'vendor_minor' => 60,
            'reason' => 'Synthetic refund exceeding the invoice capture', 'evidence' => 'SIMULATED', 'created_at' => now(),
        ]);

        $before = DB::table('finance_journals')->count();
        foreach ([$admin, $customer, $vendor] as $reader) {
            $this->actingAs($reader)->getJson('/api/finance/report?currency=AED')
                ->assertConflict()->assertJsonMissingPath('groups');
        }
        $this->actingAs($otherVendor)->getJson('/api/finance/report?currency=AED')->assertOk()
            ->assertJsonPath('groups.0.net_collected_minor', 100);
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_rejection_releases_reserved_amount_and_validation(): void
    {
        [$u,$v,$i] = $this->fixture();
        $body = ['amount_minor' => 100, 'reason' => 'Issue', 'idempotency_key' => 'a'];
        $id = $this->actingAs($u)->postJson("/api/finance/invoices/$i->id/refund-requests", $body)->json('id');
        $this->actingAs($v)->postJson("/api/finance/refund-requests/$id/review", ['decision' => 'reject', 'note' => 'Not eligible'])->assertOk();
        $this->actingAs($u)->postJson("/api/finance/invoices/$i->id/refund-requests", array_replace($body, ['idempotency_key' => 'b']))->assertCreated();
        $this->getJson('/api/finance/report?currency=invalid')->assertUnprocessable();
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_external_provider_invoice_cannot_use_ledger_only_simulation_after_config_switch(): void
    {
        [$u, $v, $i] = $this->fixture();
        DB::table('gateway_checkouts')->insert(['invoice_id' => $i->id, 'user_id' => $u->id, 'provider' => 'stripe_test', 'provider_reference' => 'pi_guard', 'request_key' => 'guard', 'fingerprint' => str_repeat('0', 64), 'currency' => 'AED', 'amount_minor' => 100, 'status' => 'captured', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($u)->postJson("/api/finance/invoices/$i->id/simulate-payment", ['amount_minor' => 1, 'idempotency_key' => 'guard'])->assertStatus(503);
        $id = $this->postJson("/api/finance/invoices/$i->id/refund-requests", ['amount_minor' => 10, 'reason' => 'Refund issue', 'idempotency_key' => 'guard'])->assertCreated()->json('id');
        $this->actingAs($v)->postJson("/api/finance/invoices/$i->id/simulate-refund", ['amount_minor' => 10, 'reason' => 'Issue', 'idempotency_key' => 'guard'])->assertStatus(503);
        $this->postJson("/api/finance/refund-requests/$id/review", ['decision' => 'approve', 'note' => 'Approved'])->assertStatus(503);
        $this->assertDatabaseCount('finance_refunds', 0);
    }

    public function test_native_and_cookie_clients_share_financial_records_and_report_filters(): void
    {
        [$customer,$vendor,$invoice] = $this->fixture();
        $token = $customer->createToken('finance-contract', ['*'])->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/finance/report?to='.now()->toDateString())->assertOk()->assertJsonPath('groups.0.net_collected_minor', 100);
        $request = $this->postJson('/api/v1/finance/invoices/'.$invoice->id.'/refund-requests', ['amount_minor' => 10, 'reason' => 'Native contract', 'idempotency_key' => 'native'])->assertCreated()->json();
        $this->withHeader('Authorization', '')->actingAs($vendor)->getJson('/api/finance/refund-requests')->assertOk()->assertJsonPath('data.0.id', $request['id']);
        $this->getJson('/api/finance/report?from=2026-02-02&to=2026-01-01')->assertUnprocessable();
    }
}
