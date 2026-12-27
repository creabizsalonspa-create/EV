<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\SettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SettlementAdjustmentChronologyTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_adjustment_postings_cannot_predate_approval_or_claim_future_evidence(): void
    {
        Http::preventStrayRequests();
        $this->freezeTime();
        $vendor = User::factory()->create(['role' => 'vendor']);
        $maker = User::factory()->create(['role' => 'admin']);
        $checker = User::factory()->create(['role' => 'admin']);
        $created = now()->subMinutes(2);
        $approved = now()->subMinute();
        foreach ([
            'before-approval' => now()->subSeconds(90),
            'future-posting' => now()->addSecond(),
        ] as $key => $posted) {
            // Separate denomination-independent source sets avoid a
            // previously invalid row masking the second scenario.
            $owner = User::factory()->create(['role' => 'vendor']);
            $id = DB::table('commercial_adjustments')->insertGetId([
                'vendor_id' => $owner->id, 'currency' => 'AED', 'minor_units' => 2,
                'amount_minor' => 200, 'reason' => 'Synthetic invalid posting clock',
                'request_key' => hash('sha256', $key), 'created_by' => $maker->id,
                'created_at' => $created,
            ]);
            DB::table('commercial_adjustment_approvals')->insert([
                'adjustment_id' => $id, 'approved_by' => $checker->id, 'created_at' => $approved,
            ]);
            DB::table('commercial_adjustment_entries')->insert([
                ['adjustment_id' => $id, 'account' => 'vendor_payable:'.$owner->id,
                    'debit_minor' => 0, 'credit_minor' => 200, 'created_at' => $posted],
                ['adjustment_id' => $id, 'account' => 'platform_adjustment',
                    'debit_minor' => 200, 'credit_minor' => 0, 'created_at' => $posted],
            ]);
            try {
                app(SettlementService::class)->balances($owner->id, 'AED');
                $this->fail('An adjustment with impossible posting chronology passed.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
                $this->assertStringContainsString('adjustment journal', $error->getMessage());
            }
        }
        $this->assertSame(0, app(SettlementService::class)->balances($vendor->id, 'AED')['available_minor']);
        $this->assertDatabaseCount('commercial_adjustments', 2);
        $this->assertDatabaseCount('commercial_adjustment_entries', 4);
        $this->assertDatabaseCount('commercial_settlements', 0);
        $this->assertDatabaseCount('finance_journals', 0);
        Http::assertNothingSent();
    }

    public function test_balanced_adjustment_cannot_fund_payables_before_its_independent_approval(): void
    {
        Http::preventStrayRequests();
        Route::middleware(['web', 'auth'])->prefix('adjustment-clock-test')->group(base_path('routes/settlements.php'));
        $this->freezeTime();
        $vendor = User::factory()->create(['role' => 'vendor']);
        $maker = User::factory()->create(['role' => 'admin']);
        $checker = User::factory()->create(['role' => 'admin']);
        $base = '/adjustment-clock-test/commercial/vendors/'.$vendor->id;
        $this->actingAs($maker)->putJson($base.'/schedule', [
            'currency' => 'AED', 'hold_days' => 0, 'interval_days' => 30,
            'minimum_minor' => 1, 'next_due_at' => now()->subMinute()->toIso8601String(), 'enabled' => true,
        ])->assertOk();
        $valid = $this->postJson($base.'/adjustments', [
            'currency' => 'AED', 'amount_minor' => 100,
            'reason' => 'Synthetic legitimate adjustment', 'idempotency_key' => 'valid-clock',
        ])->assertCreated()->json('id');
        $this->actingAs($checker)->postJson('/adjustment-clock-test/commercial/adjustments/'.$valid.'/approve')->assertOk();
        $this->assertSame(100, app(SettlementService::class)->balances($vendor->id, 'AED')['available_minor']);

        $id = DB::table('commercial_adjustments')->insertGetId([
            'vendor_id' => $vendor->id, 'currency' => 'AED', 'minor_units' => 2,
            'amount_minor' => 200, 'reason' => 'Synthetic inverted approval chronology',
            'request_key' => hash('sha256', 'bad-approval-clock'),
            'created_by' => $maker->id, 'created_at' => now(),
        ]);
        DB::table('commercial_adjustment_approvals')->insert([
            'adjustment_id' => $id, 'approved_by' => $checker->id, 'created_at' => now()->subSecond(),
        ]);
        DB::table('commercial_adjustment_entries')->insert([
            ['adjustment_id' => $id, 'account' => 'vendor_payable:'.$vendor->id,
                'debit_minor' => 0, 'credit_minor' => 200, 'created_at' => now()],
            ['adjustment_id' => $id, 'account' => 'platform_adjustment',
                'debit_minor' => 200, 'credit_minor' => 0, 'created_at' => now()],
        ]);
        $before = DB::table('commercial_adjustment_entries')->count();
        $this->actingAs($vendor)->getJson($base.'/statement?currency=AED')->assertConflict();
        $this->getJson($base.'/earnings?currency=AED')->assertConflict();
        $this->postJson($base.'/settlements', [
            'currency' => 'AED', 'idempotency_key' => 'blocked-approval-clock',
        ])->assertConflict();
        $this->assertDatabaseCount('commercial_settlements', 0);
        $this->assertDatabaseCount('commercial_adjustment_entries', $before);
        $this->assertDatabaseCount('finance_journals', 0);
        Http::assertNothingSent();
    }
}
