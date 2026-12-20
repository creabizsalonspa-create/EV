<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\Loyalty\LoyaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LoyaltyCanonicalSourceTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        config(['loyalty.enabled' => true]);
        $f = (require base_path('tests/Fixtures/vendor-payout.php'))();
        app(LoyaltyService::class)->publish('loyalty_policies', $f['maker'], [
            'currency' => 'AED', 'minor_units' => 2, 'enabled' => true,
            'points_numerator' => 1, 'minor_denominator' => 10,
            'gold_threshold' => 100, 'platinum_threshold' => 500,
            'gold_multiplier_bps' => 12500, 'platinum_multiplier_bps' => 15000,
            'invoice_cap' => 1000, 'daily_cap' => 10000, 'expiry_days' => 30,
            'daily_redemption_limit' => 5, 'effective_from' => now()->subDay()->toDateTimeString(),
        ], 'source-integrity-policy');

        return $f;
    }

    private function importInvalidOffsettingPostings(array $f): void
    {
        // Preserve immutable original rows. Two damaged imported postings
        // offset in the old aggregate and falsely appear fully captured.
        foreach ([50, -50] as $index => $amount) {
            $journal = DB::table('finance_journals')->insertGetId([
                'invoice_id' => $f['invoice']->id, 'kind' => 'payment',
                'idempotency_key' => 'loyalty-import-'.$index,
                'fingerprint' => hash('sha256', 'loyalty-import-'.$index),
                'currency' => $index === 0 ? 'USD' : 'AED',
                'amount_minor' => $amount, 'created_at' => now(),
            ]);
            DB::table('finance_payments')->insert([
                'invoice_id' => $f['invoice']->id, 'journal_id' => $journal,
                'actor_id' => $f['customer']->id, 'amount_minor' => $amount,
                'evidence' => 'SIMULATED', 'created_at' => now(),
            ]);
        }
    }

    private function assertSourceRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Damaged promotional source was accepted.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
    }

    public function test_offsetting_import_cannot_qualify_new_promotional_points_or_referral_source(): void
    {
        $f = $this->fixture();
        $service = app(LoyaltyService::class);
        $this->assertTrue($service->promotionSource($f['invoice'])['qualified']);
        $this->importInvalidOffsettingPostings($f);
        $before = DB::table('finance_journals')->count();

        $this->assertSourceRejected(fn () => $service->promotionSource($f['invoice']));
        $this->assertSourceRejected(fn () => $service->earn($f['invoice']->id, $f['customer']->id));
        $this->assertDatabaseCount('loyalty_awards', 0);
        $this->assertDatabaseCount('loyalty_ledger', 0);
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_imported_award_requires_the_same_member_as_its_invoice(): void
    {
        $f = $this->fixture();
        $other = User::factory()->create();
        $award = DB::table('loyalty_awards')->insertGetId([
            'user_id' => $other->id, 'invoice_id' => $f['invoice']->id,
            'policy_id' => DB::table('loyalty_policies')->value('id'),
            'qualifying_minor' => $f['invoice']->subtotal_minor,
            'points' => 100, 'tier' => 'Silver', 'multiplier_bps' => 10000,
            'expires_at' => now()->addDay(), 'created_at' => now(),
        ]);
        DB::table('loyalty_ledger')->insert([
            'user_id' => $other->id, 'award_id' => $award, 'redemption_id' => null,
            'kind' => 'earn', 'points' => 100, 'actor_id' => $other->id, 'created_at' => now(),
        ]);
        $service = app(LoyaltyService::class);
        $before = DB::table('finance_journals')->count();

        $this->assertTrue($service->promotionSource($f['invoice'])['qualified']);
        $this->assertSourceRejected(fn () => $service->account($other->id));
        $this->assertSourceRejected(fn () => $service->earn($f['invoice']->id, $f['customer']->id));
        $this->assertSourceRejected(fn () => $service->reconcile($other->id, $other->id));
        $this->assertDatabaseCount('loyalty_ledger', 1);
        $this->assertSame($before, DB::table('finance_journals')->count());
    }

    public function test_damaged_source_cannot_trigger_new_reversals_or_disclose_spendable_points(): void
    {
        $f = $this->fixture();
        $service = app(LoyaltyService::class);
        $award = $service->earn($f['invoice']->id, $f['customer']->id);
        $this->assertSame(100, (int) $award->points);
        $this->assertSame(100, $service->account($f['customer']->id)['spendable_points']);
        $this->importInvalidOffsettingPostings($f);
        $before = DB::table('finance_journals')->count();

        $this->assertSourceRejected(fn () => $service->account($f['customer']->id));
        $this->assertSourceRejected(fn () => $service->reconcile($f['customer']->id, $f['customer']->id));
        $this->assertDatabaseCount('loyalty_awards', 1);
        $this->assertDatabaseCount('loyalty_ledger', 1);
        $this->assertSame($before, DB::table('finance_journals')->count());
    }
}
