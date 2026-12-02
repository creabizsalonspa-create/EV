<?php

namespace App\Services\Commercial;

use App\Models\Finance\Invoice;
use App\Models\Fleet;
use App\Models\User;
use App\Services\Commercial\Payments\CorporateHostedCollection;
use App\Services\Finance\FinanceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CorporateBilling
{
    private const MAX_EXACT_MINOR = 9_007_199_254_740_991;

    public static function exactMinor(mixed $value): int
    {
        abort_unless(is_int($value) || (is_string($value)
            && preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/', $value) === 1), 409,
            'Corporate source amount must be an exact minor-unit integer.');
        $amount = filter_var($value, FILTER_VALIDATE_INT);
        abort_unless($amount !== false && $amount >= 0 && $amount <= self::MAX_EXACT_MINOR,
            409, 'Corporate source amount exceeds exact minor-unit bounds.');

        return $amount;
    }

    public static function addMinor(int $left, int $right): int
    {
        return self::exactMinor($left + $right);
    }

    private static function sumMinor(iterable $rows, string $column): int
    {
        $total = 0;
        foreach ($rows as $row) {
            $total = self::addMinor($total, self::exactMinor($row->{$column}));
        }

        return $total;
    }

    /** Validate persisted source before Eloquent's integer casts can hide bad data. */
    public static function invoiceComponents(Invoice $invoice): array
    {
        $subtotal = self::exactMinor($invoice->getRawOriginal('subtotal_minor'));
        $tax = self::exactMinor($invoice->getRawOriginal('tax_minor'));
        $total = self::exactMinor($invoice->getRawOriginal('total_minor'));
        $vendor = self::exactMinor($invoice->getRawOriginal('vendor_minor'));
        $commission = self::exactMinor($invoice->getRawOriginal('commission_minor'));
        abort_unless($invoice->getRawOriginal('evidence') === 'SIMULATED'
            && self::addMinor($subtotal, $tax) === $total
            && self::addMinor($vendor, $commission) === $subtotal, 409,
            'Corporate invoice components do not reconcile.');

        return ['subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'total_minor' => $total];
    }

    /** Shared exact source check for consolidated statement and hosted collection. */
    public static function validateStatementLines(object $statement, iterable $lines, array $invoices): void
    {
        $totals = ['subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];
        $seen = [];
        foreach ($lines as $line) {
            $invoice = $invoices[$line->invoice_id] ?? null;
            abort_unless($invoice instanceof Invoice && ! isset($seen[$line->invoice_id])
                && (int) $line->statement_id === (int) $statement->id
                && (int) $line->driver_id === (int) $invoice->user_id
                && $invoice->currency === $statement->currency
                && (int) $invoice->minor_units === (int) $statement->minor_units,
                409, 'Corporate statement invoice lineage does not reconcile.');
            $seen[$line->invoice_id] = true;
            foreach (self::invoiceComponents($invoice) as $field => $amount) {
                abort_unless(self::exactMinor($line->{$field}) === $amount, 409,
                    'Corporate statement line differs from immutable invoice components.');
                $totals[$field] = self::addMinor($totals[$field], $amount);
            }
        }
        abort_unless($totals['total_minor'] > 0, 409, 'Corporate statement has no collectible total.');
        foreach ($totals as $field => $amount) {
            abort_unless(self::exactMinor($statement->{$field}) === $amount, 409,
                'Corporate statement totals do not reconcile.');
        }
    }

    public function fleet(int $id, int $actor, bool $manage = false): object
    {
        $fleet = Fleet::findOrFail($id);
        $admin = User::findOrFail($actor)->role === 'admin';
        $owner = (int) $fleet->owner_id === $actor;
        abort_unless($admin || $owner || (! $manage && DB::table('fleet_members')->where('fleet_id', $id)->where('user_id', $actor)->where('status', 'active')->exists()), 404);

        return $fleet;
    }

    /** Internal ID-based callers must still use persisted, active authority. */
    private function lockActor(int $actor): User
    {
        $current = User::whereKey($actor)->lockForUpdate()->firstOrFail();
        abort_unless($current->account_status === 'active', 403, 'Corporate account is not active.');

        return $current;
    }

    /** Authorization and payer identity must come from the row after acquiring its lock. */
    private function lockManager(int $fleetId, int $actor): object
    {
        $fleet = Fleet::whereKey($fleetId)->lockForUpdate()->firstOrFail();
        abort_unless(User::findOrFail($actor)->role === 'admin' || (int) $fleet->owner_id === $actor, 404);

        return $fleet;
    }

    private function active(object $agreement): void
    {
        abort_unless(Carbon::parse($agreement->effective_from)->lte(now()) && Carbon::parse($agreement->expires_at)->gt(now()) && DB::table('corporate_agreement_acceptances')->where('agreement_id', $agreement->id)->exists(), 409, 'An accepted effective corporate agreement is required.');
    }

    public function agreement(int $id): object
    {
        return DB::table('corporate_agreements')->find($id) ?? abort(404);
    }

    private function key(int $actor, string $key): string
    {
        return hash('sha256', $actor.':'.$key);
    }

    private function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function replay(string $table, string $key, string $hash): ?object
    {
        $old = DB::table($table)->where('request_key', $key)->first();
        if ($old) {
            abort_unless(hash_equals($old->fingerprint, $hash), 409, 'Corporate request key payload changed.');
        }

        return $old;
    }

    public function publish(int $fleetId, int $actor, array $v): object
    {
        return DB::transaction(function () use ($fleetId, $actor, $v) {
            abort_unless($this->lockActor($actor)->role === 'admin', 403);
            Fleet::whereKey($fleetId)->lockForUpdate()->firstOrFail();
            $key = $this->key($actor, $v['idempotency_key']);
            unset($v['idempotency_key']);
            $hash = $this->hash([$fleetId, $v]);
            if ($old = $this->replay('corporate_agreements', $key, $hash)) {
                return $old;
            }
            $fleet = Fleet::findOrFail($fleetId);
            $region = DB::table('regions')->where('country', $fleet->country)->first();
            abort_unless($region && $region->currency === $v['currency'] && (int) $region->minor_units === (int) $v['minor_units'], 409, 'Agreement currency/precision must match the configured corporate region.');
            abort_unless(Carbon::parse($v['effective_from'])->lt(Carbon::parse($v['expires_at'])), 422);
            // Immutable versions never overlap within a corporate currency.
            abort_if(DB::table('corporate_agreements')->where('fleet_id', $fleetId)->where('currency', $v['currency'])->where('effective_from', '<', $v['expires_at'])->where('expires_at', '>', $v['effective_from'])->exists(), 409, 'Corporate agreement terms overlap an existing immutable version.');
            $id = DB::table('corporate_agreements')->insertGetId($v + ['fleet_id' => $fleetId, 'created_by' => $actor, 'reference' => 'CB-AGR-'.Str::ulid(), 'request_key' => $key, 'fingerprint' => $hash, 'created_at' => now()]);

            return $this->agreement($id);
        }, 3);
    }

    public function accept(int $id, int $actor): object
    {
        return DB::transaction(function () use ($id, $actor) {
            $this->lockActor($actor);
            $a = $this->agreement($id);
            $f = Fleet::whereKey($a->fleet_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $f->owner_id === $actor, 404);
            abort_unless(Carbon::parse($a->expires_at)->gt(now()), 409, 'Agreement expired.');
            if (! DB::table('corporate_agreement_acceptances')->where('agreement_id', $id)->exists()) {
                DB::table('corporate_agreement_acceptances')->insert(['agreement_id' => $id, 'accepted_by' => $actor, 'created_at' => now()]);
            }

            return $a;
        }, 3);
    }

    private function cleanInvoice(Invoice $invoice): void
    {
        self::invoiceComponents($invoice);
        CorporateHostedCollection::guardPayment((int) $invoice->id);
        abort_if(DB::table('finance_unpaid_credits')->where('invoice_id', $invoice->id)->exists(), 409, 'A noncash-credited invoice cannot be billed again.');
        abort_unless(self::sumMinor(DB::table('finance_payments')->where('invoice_id', $invoice->id)
            ->get(['amount_minor']), 'amount_minor') === 0, 409, 'Corporate billing only accepts wholly unpaid invoices.');
        abort_if(DB::table('gateway_checkouts')->where('invoice_id', $invoice->id)->exists(), 409, 'An invoice with a PSP checkout must remain on its original provider collection path.');
        abort_if(DB::table('finance_refund_requests')->where('invoice_id', $invoice->id)->where('status', 'pending')->exists() || DB::table('gateway_cases')->where('invoice_id', $invoice->id)->where('status', 'open')->exists(), 409, 'Unresolved financial cases hold corporate billing.');
    }

    public function claim(int $agreementId, int $actor, array $v): object
    {
        return DB::transaction(function () use ($agreementId, $actor, $v) {
            $this->lockActor($actor);
            $a = $this->agreement($agreementId);
            $this->fleet((int) $a->fleet_id, $actor);
            $fleet = Fleet::whereKey($a->fleet_id)->lockForUpdate()->firstOrFail();
            if ((int) $fleet->owner_id !== $actor) {
                $member = DB::table('fleet_members')->where('fleet_id', $a->fleet_id)->where('user_id', $actor)->lockForUpdate()->first();
                abort_unless($member && $member->status === 'active', 404);
            }
            $key = $this->key($actor, $v['idempotency_key']);
            $hash = $this->hash([$agreementId, (int) $v['invoice_id'], (int) $v['cost_center_id']]);
            if ($old = $this->replay('corporate_claims', $key, $hash)) {
                return $old;
            }
            $this->active($a);
            $invoice = Invoice::whereKey($v['invoice_id'])->lockForUpdate()->firstOrFail();
            abort_unless((int) $invoice->user_id === $actor, 404);
            $center = DB::table('cost_centers')->where('id', $v['cost_center_id'])->where('fleet_id', $a->fleet_id)->first();
            abort_unless($center, 404);
            abort_unless($invoice->currency === $a->currency && (int) $invoice->minor_units === (int) $a->minor_units && $invoice->country === Fleet::findOrFail($a->fleet_id)->country, 409, 'Corporate invoice jurisdiction/currency mismatch.');
            $this->cleanInvoice($invoice);
            abort_if(DB::table('corporate_claims')->where('invoice_id', $invoice->id)->exists(), 409, 'This invoice already has a corporate claim.');
            $id = DB::table('corporate_claims')->insertGetId(['agreement_id' => $a->id, 'invoice_id' => $invoice->id, 'driver_id' => $actor, 'cost_center_id' => $center->id, 'cost_center_code' => $center->code, 'cost_center_name' => $center->name, 'amount_minor' => $invoice->total_minor, 'currency' => $a->currency, 'minor_units' => $a->minor_units, 'request_key' => $key, 'fingerprint' => $hash, 'created_at' => now()]);

            return DB::table('corporate_claims')->find($id);
        }, 3);
    }

    /** Direct approval and issuance must enforce the same source scope as cycle review. */
    private function claimComponents(object $claim, Invoice $invoice, object $agreement, Fleet $fleet, ?object $decision = null): array
    {
        $components = self::invoiceComponents($invoice);
        $center = DB::table('cost_centers')->where('id', $claim->cost_center_id)->first();
        $issuedAt = $invoice->getRawOriginal('created_at');
        abort_unless($center && self::exactMinor($center->fleet_id) === self::exactMinor($fleet->id)
            && self::exactMinor($claim->agreement_id) === self::exactMinor($agreement->id)
            && self::exactMinor($claim->invoice_id) === self::exactMinor($invoice->id)
            && self::exactMinor($claim->driver_id) === self::exactMinor($invoice->user_id)
            && self::exactMinor($claim->amount_minor) === $components['total_minor']
            && $invoice->country === $fleet->country
            && $claim->currency === $invoice->currency && $claim->currency === $agreement->currency
            && self::exactMinor($claim->minor_units) === self::exactMinor($invoice->getRawOriginal('minor_units'))
            && self::exactMinor($claim->minor_units) === self::exactMinor($agreement->minor_units)
            && is_string($issuedAt) && is_string($claim->created_at) && $issuedAt <= $claim->created_at
            && ($decision === null || ($decision->decision === 'approved'
                && is_string($decision->created_at) && $claim->created_at <= $decision->created_at)),
            409, 'Approved claim differs from its canonical invoice.');

        return $components;
    }

    public function decide(int $claimId, int $actor, string $decision, string $reason): object
    {
        return DB::transaction(function () use ($claimId, $actor, $decision, $reason) {
            $this->lockActor($actor);
            $claim = DB::table('corporate_claims')->find($claimId) ?? abort(404);
            $a = $this->agreement($claim->agreement_id);
            $fleet = $this->lockManager((int) $a->fleet_id, $actor);
            if ($old = DB::table('corporate_claim_decisions')->where('claim_id', $claimId)->first()) {
                abort_unless($old->decision === $decision && $old->reason === $reason, 409, 'Claim decision is immutable.');

                return $old;
            }
            if ($decision === 'approved') {
                $this->active($a);
                $invoice = Invoice::whereKey($claim->invoice_id)->lockForUpdate()->firstOrFail();
                $this->claimComponents($claim, $invoice, $a, $fleet);
                $this->cleanInvoice($invoice);
            }
            $id = DB::table('corporate_claim_decisions')->insertGetId(['claim_id' => $claimId, 'actor_id' => $actor, 'decision' => $decision, 'reason' => $reason, 'created_at' => now()]);

            return DB::table('corporate_claim_decisions')->find($id);
        }, 3);
    }

    /** Caller retains the fleet lock. Mixed historical precision cannot be
     * added or silently ignored when enforcing a single-currency credit cap.
     */
    public function outstandingMinor(object $agreement): int
    {
        $precision = self::exactMinor($agreement->minor_units);
        abort_unless($precision <= 3, 409, 'Invalid corporate agreement precision.');
        $open = 0;
        $rows = DB::table('corporate_statements')->where('fleet_id', $agreement->fleet_id)
            ->where('currency', $agreement->currency)
            ->orderBy('id')->cursor();
        foreach ($rows as $row) {
            // A receipt header alone cannot restore available corporate credit.
            // Historical paid statements may have a different precision, but
            // only a fully allocated receipt proves they are no longer open.
            $receipt = DB::table('corporate_receipts')->where('statement_id', $row->id)->first();
            if ($receipt) {
                $this->verifiedReceipt($row, $receipt);

                continue;
            }
            abort_unless(self::exactMinor($row->minor_units) === $precision,
                409, 'Outstanding corporate statements have incompatible currency precision.');
            $open = self::addMinor($open, self::exactMinor($row->total_minor));
        }

        return $open;
    }

    public function issue(int $agreementId, int $actor, array $v): object
    {
        return DB::transaction(function () use ($agreementId, $actor, $v) {
            $this->lockActor($actor);
            $a = $this->agreement($agreementId);
            $fleet = $this->lockManager((int) $a->fleet_id, $actor);
            $ids = array_map('intval', $v['claim_ids']);
            sort($ids);
            abort_unless(count($ids) === count(array_unique($ids)), 422, 'Duplicate claim IDs.');
            $key = $this->key($actor, $v['idempotency_key']);
            $hash = $this->hash([$agreementId, $v['period'], $ids]);
            if ($old = $this->replay('corporate_statements', $key, $hash)) {
                return $old;
            }
            $this->active($a);
            $subtotal = 0;
            $tax = 0;
            $total = 0;
            $items = [];
            foreach ($ids as $id) {
                $claim = DB::table('corporate_claims')->where('id', $id)->where('agreement_id', $agreementId)->first();
                abort_unless($claim, 404);
                $decision = DB::table('corporate_claim_decisions')->where('claim_id', $id)->where('decision', 'approved')->first();
                abort_unless($decision, 409, 'Every consolidated claim requires approval.');
                abort_if(DB::table('corporate_statement_lines')->where('claim_id', $id)->exists(), 409, 'Claim already consolidated.');
                $invoice = Invoice::whereKey($claim->invoice_id)->lockForUpdate()->firstOrFail();
                $this->cleanInvoice($invoice);
                abort_unless(Carbon::parse($invoice->created_at)->format('Y-m') === $v['period'], 409, 'Invoice is outside statement month.');
                $components = $this->claimComponents($claim, $invoice, $a, $fleet, $decision);
                $subtotal = self::addMinor($subtotal, $components['subtotal_minor']);
                $tax = self::addMinor($tax, $components['tax_minor']);
                $total = self::addMinor($total, $components['total_minor']);
                $items[] = [$claim, $invoice];
            }
            $open = $this->outstandingMinor($a);
            $limit = self::exactMinor($a->credit_limit_minor);
            abort_unless($total > 0 && $open <= $limit && $total <= $limit - $open,
                409, 'Corporate credit limit exceeded.');
            $due = now()->addDays((int) $a->payment_terms_days);
            $id = DB::table('corporate_statements')->insertGetId(['agreement_id' => $a->id, 'fleet_id' => $a->fleet_id, 'issued_by' => $actor, 'payer_id' => $fleet->owner_id, 'number' => 'CB-CORP-'.Str::ulid(), 'period' => $v['period'], 'currency' => $a->currency, 'minor_units' => $a->minor_units, 'subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'total_minor' => $total, 'due_at' => $due, 'agreement_snapshot' => json_encode($a, JSON_THROW_ON_ERROR), 'request_key' => $key, 'fingerprint' => $hash, 'created_at' => now()]);
            foreach ($items as [$claim,$invoice]) {
                DB::table('corporate_statement_lines')->insert(['statement_id' => $id, 'claim_id' => $claim->id, 'invoice_id' => $invoice->id, 'invoice_number' => $invoice->number, 'driver_id' => $claim->driver_id, 'cost_center_id' => $claim->cost_center_id, 'cost_center_code' => $claim->cost_center_code, 'cost_center_name' => $claim->cost_center_name, 'subtotal_minor' => $invoice->subtotal_minor, 'tax_minor' => $invoice->tax_minor, 'total_minor' => $invoice->total_minor, 'created_at' => now()]);
            }

            return DB::table('corporate_statements')->find($id);
        }, 3);
    }

    /** Corporate collection is complete only when every source invoice has its linked canonical payment. */
    public function verifiedReceipt(object $statement, object $receipt): void
    {
        abort_unless((int) $receipt->actor_id === (int) $statement->payer_id
            && self::exactMinor($receipt->amount_minor) === self::exactMinor($statement->total_minor)
            && in_array($receipt->evidence, ['SIMULATED', 'STRIPE_TEST_CONTRACT'], true),
            409, 'Corporate receipt terms require reconciliation.');
        $expected = [];
        foreach (DB::table('corporate_statement_lines')->where('statement_id', $statement->id)->get() as $line) {
            abort_if(isset($expected[$line->invoice_id]), 409, 'Duplicate corporate invoice source.');
            $expected[$line->invoice_id] = self::exactMinor($line->total_minor);
        }
        abort_unless($expected !== [], 409, 'Corporate receipt has no invoice sources.');
        $seen = [];
        $total = 0;
        $payments = DB::table('corporate_receipt_payments as l')
            ->leftJoin('finance_payments as p', 'p.id', '=', 'l.payment_id')
            ->leftJoin('finance_journals as j', 'j.id', '=', 'p.journal_id')
            ->where('l.receipt_id', $receipt->id)->get([
                'l.invoice_id', 'l.payment_id', 'p.invoice_id as payment_invoice_id',
                'p.actor_id', 'p.amount_minor', 'p.evidence', 'j.invoice_id as journal_invoice_id',
                'j.amount_minor as journal_amount', 'j.kind', 'j.currency',
            ]);
        foreach ($payments as $p) {
            abort_unless(isset($expected[$p->invoice_id]) && ! isset($seen[$p->payment_id])
                && (int) $p->payment_invoice_id === (int) $p->invoice_id
                && (int) $p->journal_invoice_id === (int) $p->invoice_id
                && (int) $p->actor_id === (int) $receipt->actor_id
                && $p->evidence === 'SIMULATED' && $p->kind === 'payment' && $p->currency === $statement->currency
                && self::exactMinor($p->amount_minor) === $expected[$p->invoice_id]
                && self::exactMinor($p->journal_amount) === $expected[$p->invoice_id],
                409, 'Corporate receipt payment lineage requires reconciliation.');
            $total = self::addMinor($total, $expected[$p->invoice_id]);
            $seen[$p->payment_id] = true;
            unset($expected[$p->invoice_id]);
        }
        abort_unless($expected === [] && $total === self::exactMinor($receipt->amount_minor),
            409, 'Corporate receipt allocations are incomplete.');
    }

    /** Internal derived state; callers must authorize the containing financial resource first. */
    public function statementStatus(object $statement): string
    {
        if ($receipt = DB::table('corporate_receipts')->where('statement_id', $statement->id)->first()) {
            $this->verifiedReceipt($statement, $receipt);

            return $receipt->evidence === 'STRIPE_TEST_CONTRACT' ? 'test_provider_collected' : 'simulated_paid';
        }
        $invoiceIds = DB::table('corporate_statement_lines')->where('statement_id', $statement->id)->select('invoice_id');
        if (DB::table('finance_payments')->whereIn('invoice_id', $invoiceIds)->exists() || DB::table('gateway_checkouts')->whereIn('invoice_id', $invoiceIds)->exists()) {
            return 'collection_attention';
        }

        return Carbon::parse($statement->due_at)->lt(now()) ? 'overdue' : 'issued';
    }

    public function statement(int $id, int $actor): array
    {
        $s = DB::table('corporate_statements')->find($id) ?? abort(404);
        $this->fleet((int) $s->fleet_id, $actor, true);
        $receipt = DB::table('corporate_receipts')->where('statement_id', $id)->first();

        $lines = DB::table('corporate_statement_lines')->where('statement_id', $id)->orderBy('id')->get();
        $invoiceIds = $lines->pluck('invoice_id');
        $paid = self::sumMinor(DB::table('finance_payments')->whereIn('invoice_id', $invoiceIds)
            ->get(['amount_minor']), 'amount_minor');
        $refunded = self::sumMinor(DB::table('finance_refunds')->whereIn('invoice_id', $invoiceIds)
            ->get(['amount_minor']), 'amount_minor');
        abort_unless($refunded <= $paid, 409, 'Corporate refunds exceed collected funds.');

        return app(CorporateHostedCollection::class)->statementContract($s, $lines, $actor) + ['statement' => $s, 'lines' => $lines, 'receipt' => $receipt, 'state' => $this->statementStatus($s), 'paid_minor' => $paid, 'refunded_minor' => $refunded, 'net_collected_minor' => $paid - $refunded, 'credit_notes' => DB::table('finance_refunds')->whereIn('invoice_id', $invoiceIds)->orderBy('id')->get(['id', 'invoice_id', 'credit_note_number', 'amount_minor', 'tax_minor', 'reason', 'evidence', 'created_at']), 'real_payment_processed' => false];
    }

    public function simulatePayment(int $id, int $actor, string $key): object
    {
        abort_unless(! app()->environment('production') && config('payments.provider') === 'mock', 503, 'Corporate payment simulation requires non-production mock provider.');

        return DB::transaction(function () use ($id, $actor, $key) {
            $this->lockActor($actor);
            $s = DB::table('corporate_statements')->find($id) ?? abort(404);
            $fleet = Fleet::whereKey($s->fleet_id)->lockForUpdate()->firstOrFail();
            // Only the snapshotted corporate payer can authorize even simulated collection.
            abort_unless($actor === (int) $s->payer_id && $actor === (int) $fleet->owner_id, 404);
            $request = $this->key($actor, $key);
            $hash = $this->hash([$id]);
            if ($old = $this->replay('corporate_receipts', $request, $hash)) {
                $this->verifiedReceipt($s, $old);

                return $old;
            }
            abort_if(DB::table('corporate_receipts')->where('statement_id', $id)->exists(), 409, 'Statement already paid.');
            $lines = DB::table('corporate_statement_lines')->where('statement_id', $id)->orderBy('invoice_id')->get();
            $invoices = [];
            foreach ($lines as $line) {
                $invoice = Invoice::whereKey($line->invoice_id)->lockForUpdate()->firstOrFail();
                $this->cleanInvoice($invoice);
                $invoices[$line->invoice_id] = $invoice;
            }
            self::validateStatementLines($s, $lines, $invoices);
            $payments = [];
            foreach ($lines as $line) {
                $payments[] = app(FinanceService::class)->pay($invoices[$line->invoice_id], $actor,
                    self::exactMinor($line->total_minor), 'corporate-'.$id.'-'.$line->id);
            }
            $receipt = DB::table('corporate_receipts')->insertGetId(['statement_id' => $id, 'actor_id' => $actor, 'number' => 'SIM-CORP-RCPT-'.Str::ulid(), 'request_key' => $request, 'fingerprint' => $hash, 'amount_minor' => $s->total_minor, 'evidence' => 'SIMULATED', 'created_at' => now()]);
            foreach ($payments as $payment) {
                DB::table('corporate_receipt_payments')->insert(['receipt_id' => $receipt, 'payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id, 'created_at' => now()]);
            }

            return DB::table('corporate_receipts')->find($receipt);
        }, 3);
    }
}
