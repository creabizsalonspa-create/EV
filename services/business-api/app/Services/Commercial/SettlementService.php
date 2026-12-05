<?php

namespace App\Services\Commercial;

use App\Models\Finance\Invoice;
use App\Models\User;
use App\Services\Commercial\Payments\CorporateHostedCollection;
use App\Services\Finance\InvoiceReconciliationAudit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SettlementService
{
    private const RESERVED = ['pending', 'approved', 'simulated_paid', 'provider_paid'];

    private const MAX_EXACT_MINOR = 9_007_199_254_740_991;

    /** Never round or truncate a canonical financial amount before settlement. */
    public static function exactMinor(mixed $value, bool $signed = false): int
    {
        abort_unless(is_int($value) || (is_string($value)
            && preg_match('/\A(?:0|-?[1-9][0-9]{0,15})\z/', $value) === 1), 409,
            'Settlement source minor units must be exact integers.');
        $number = filter_var($value, FILTER_VALIDATE_INT);
        abort_unless($number !== false && $number <= self::MAX_EXACT_MINOR
            && $number >= ($signed ? -self::MAX_EXACT_MINOR : 0),
            409, 'Settlement source amount exceeds exact integer bounds.');

        return $number;
    }

    /** Each bounded sum is checked before it can enter a ledger or report. */
    private static function addMinor(int $left, int $right, bool $signed = false): int
    {
        return self::exactMinor($left + $right, $signed);
    }

    private function enabled(): void
    {
        abort_if(app()->environment('production'), 503, 'Settlement simulation is disabled in production; no payout provider is connected.');
    }

    public function currencyPrecision(int $vendor, string $currency): int
    {
        $configured = DB::table('regions')->where('currency', $currency)->pluck('minor_units');
        $historical = DB::table('finance_invoices')->where('vendor_id', $vendor)->where('currency', $currency)->pluck('minor_units')
            ->merge(DB::table('commercial_adjustments')->where('vendor_id', $vendor)->where('currency', $currency)->pluck('minor_units'))
            ->merge(DB::table('commercial_settlements')->where('vendor_id', $vendor)->where('currency', $currency)->pluck('minor_units'));
        $units = $configured->merge($historical)->map(fn ($v) => self::exactMinor($v))->unique();
        abort_unless($configured->isNotEmpty() && $units->count() === 1 && $units->first() >= 0 && $units->first() <= 3, 409, 'Currency precision requires reconciliation.');

        return $units->first();
    }

    private static function requireInvoiceBounds(int $total, int $subtotal, int $vendor, int $commission, int $tax, int $paid, int $credited, int $refund, int $vendorRefund, int $commissionRefund, int $taxRefund): void
    {
        abort_unless(self::addMinor($vendor, $commission) === $subtotal
            && self::addMinor($subtotal, $tax) === $total
            && self::addMinor($paid, $credited) <= $total
            && $refund <= $paid
            && $vendorRefund <= $vendor && $commissionRefund <= $commission && $taxRefund <= $tax
            && self::addMinor(self::addMinor($vendorRefund, $commissionRefund), $taxRefund) === $refund,
            409, 'Settlement invoice amounts require reconciliation.');
    }

    /** Validate individual receipt linkage before aggregating signed ledger facts. */
    private function receiptTotal(object $invoice, string $table, string $kind): int
    {
        $total = 0;
        $receipts = DB::table($table.' as p')->leftJoin('finance_journals as j', 'j.id', '=', 'p.journal_id')
            ->where('p.invoice_id', $invoice->id)->select('p.amount_minor', 'p.journal_id', 'p.evidence',
                'j.invoice_id as journal_invoice_id', 'j.kind as journal_kind', 'j.currency as journal_currency',
                'j.amount_minor as journal_amount_minor')->orderBy('p.id')->cursor();
        $seen = [];
        foreach ($receipts as $receipt) {
            $amount = self::exactMinor($receipt->amount_minor);
            $evidence = $kind === 'unpaid_credit' ? 'SIMULATED_NONCASH' : 'SIMULATED';
            abort_unless($amount > 0 && $receipt->evidence === $evidence && $receipt->journal_invoice_id !== null
                && (int) $receipt->journal_invoice_id === (int) $invoice->id
                && $receipt->journal_kind === $kind && $receipt->journal_currency === $invoice->currency
                && self::exactMinor($receipt->journal_amount_minor) === $amount
                && ! isset($seen[$receipt->journal_id]), 409, 'Settlement receipt evidence requires reconciliation.');
            $seen[$receipt->journal_id] = true;
            $total = self::addMinor($total, $amount);
        }
        abort_unless(DB::table('finance_journals')->where('invoice_id', $invoice->id)
            ->where('kind', $kind)->count() === count($seen), 409, 'Settlement receipt evidence requires reconciliation.');

        return $total;
    }

    /** Normalize immutable database UTC timestamps without permissive date parsing. */
    private static function sourceClock(mixed $value): string
    {
        abort_unless(is_string($value)
            && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]{1,6}))?\z/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59,
            409, 'Settlement adjustment clock requires reconciliation.');

        return substr($value, 0, 19).'.'.str_pad($parts[7] ?? '', 6, '0');
    }

    /** Only a separately approved, exactly posted adjustment affects payables. */
    private function approvedAdjustmentAmount(object $adjustment): int
    {
        $amount = self::exactMinor($adjustment->amount_minor, true);
        $creator = self::exactMinor($adjustment->created_by);
        $approver = self::exactMinor($adjustment->approved_by);
        $approvedAt = self::sourceClock($adjustment->approved_at);
        abort_unless($amount !== 0 && $creator > 0 && $approver > 0 && $creator !== $approver
            && self::sourceClock($adjustment->created_at) <= $approvedAt
            && $approvedAt <= self::sourceClock(now()->format('Y-m-d H:i:s.u')),
            409, 'Settlement adjustment approval requires reconciliation.');
        $absolute = abs($amount);
        $expected = [
            'vendor_payable:'.$adjustment->vendor_id => $amount > 0 ? [0, $absolute] : [$absolute, 0],
            'platform_adjustment' => $amount > 0 ? [$absolute, 0] : [0, $absolute],
        ];
        foreach (DB::table('commercial_adjustment_entries')->where('adjustment_id', $adjustment->id)->get() as $entry) {
            abort_unless(isset($expected[$entry->account])
                && $expected[$entry->account] === [self::exactMinor($entry->debit_minor), self::exactMinor($entry->credit_minor)]
                && $approvedAt <= self::sourceClock($entry->created_at)
                && self::sourceClock($entry->created_at) <= self::sourceClock(now()->format('Y-m-d H:i:s.u')),
                409, 'Settlement adjustment journal requires reconciliation.');
            unset($expected[$entry->account]);
        }
        abort_unless($expected === [], 409, 'Settlement adjustment journal requires reconciliation.');

        return $amount;
    }

    /**
     * A reservation cannot manufacture a payable by moving an unrelated
     * invoice's earnings into this source or reversing an unreserved amount.
     * Refund debt after a completed payout remains a legitimate signed offset.
     */
    private function reservedSource(string $column, int $id, int $lower, int $upper, ?int $earned = null): array
    {
        $running = $completed = $positiveOpen = $negativeOpen = 0;
        $seen = [];
        $rows = DB::table('commercial_settlement_lines as l')
            ->join('commercial_settlements as s', 's.id', '=', 'l.settlement_id')
            ->where('l.'.$column, $id)->whereIn('s.state', self::RESERVED)
            ->orderBy('s.id')->orderBy('l.id')
            ->get(['l.settlement_id', 'l.amount_minor', 'l.invoice_id', 'l.adjustment_id', 's.state']);
        foreach ($rows as $line) {
            $amount = self::exactMinor($line->amount_minor, true);
            abort_unless($amount !== 0 && ! isset($seen[$line->settlement_id])
                && (($line->invoice_id === null) !== ($line->adjustment_id === null)),
                409, 'Settlement reservation source is inconsistent.');
            $seen[$line->settlement_id] = $amount;
            if (in_array($line->state, ['simulated_paid', 'provider_paid'], true)) {
                $completed = self::addMinor($completed, $amount, true);
            } elseif ($amount > 0) {
                $positiveOpen = self::addMinor($positiveOpen, $amount);
            } else {
                $negativeOpen = self::addMinor($negativeOpen, -$amount);
            }
            $running = self::addMinor($running, $amount, true);
            abort_unless($running >= $lower && $running <= $upper
                && ($earned === null || $amount > 0 || $running >= $earned)
                && ($earned !== null || ($upper === 0 ? $amount < 0 : $amount > 0)),
                409, 'Settlement reservation exceeds its own source.');
        }

        return ['reserved' => $running, 'completed' => $completed, 'positive_open' => $positiveOpen,
            'negative_open' => $negativeOpen, 'settlements' => $seen];
    }

    public function balances(int $vendor, string $currency, int $holdDays = 0, bool $lock = false, ?int $executingSettlement = null): array
    {
        $query = DB::table('finance_invoices')->where('vendor_id', $vendor)->where('currency', $currency)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $precision = $this->currencyPrecision($vendor, $currency);
        $invalidReservation = DB::table('commercial_settlement_lines as l')
            ->join('commercial_settlements as s', 's.id', '=', 'l.settlement_id')
            ->leftJoin('finance_invoices as i', 'i.id', '=', 'l.invoice_id')
            ->leftJoin('commercial_adjustments as a', 'a.id', '=', 'l.adjustment_id')
            ->leftJoin('commercial_adjustment_approvals as p', 'p.adjustment_id', '=', 'a.id')
            ->whereIn('s.state', self::RESERVED)
            // Check both directions: a foreign reservation must not suppress
            // our earnings, and our own malformed reservation must not be
            // silently omitted from a statement or new settlement draft.
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('s.vendor_id', $vendor)->where('s.currency', $currency))
                ->orWhere(fn ($q) => $q->where('i.vendor_id', $vendor)->where('i.currency', $currency))
                ->orWhere(fn ($q) => $q->where('a.vendor_id', $vendor)->where('a.currency', $currency)))
            ->where(fn ($q) => $q->where('s.vendor_id', '!=', $vendor)->orWhere('s.currency', '!=', $currency)
                ->orWhere('s.minor_units', '!=', $precision)->orWhere('s.evidence', '!=', 'SIMULATED')
                ->orWhere(fn ($q) => $q->whereNull('l.invoice_id')->whereNull('l.adjustment_id'))
                ->orWhere(fn ($q) => $q->whereNotNull('l.invoice_id')->whereNotNull('l.adjustment_id'))
                ->orWhere(fn ($q) => $q->whereNotNull('l.invoice_id')->where(fn ($q) => $q->whereNull('i.id')
                    ->orWhere('i.vendor_id', '!=', $vendor)->orWhere('i.currency', '!=', $currency)
                    ->orWhere('i.minor_units', '!=', $precision)->orWhere('i.evidence', '!=', 'SIMULATED')))
                ->orWhere(fn ($q) => $q->whereNotNull('l.adjustment_id')->where(fn ($q) => $q->whereNull('a.id')
                    ->orWhere('a.vendor_id', '!=', $vendor)->orWhere('a.currency', '!=', $currency)
                    ->orWhere('a.minor_units', '!=', $precision)->orWhereNull('p.adjustment_id'))))
            ->exists();
        abort_if($invalidReservation, 409, 'Settlement reservation scope requires reconciliation.');
        $lines = [];
        $gross = 0;
        $commission = 0;
        $tax = 0;
        $refunded = 0;
        foreach ($query->get() as $invoice) {
            // Settlement is simulation-only. Reuse the canonical read-only
            // audit, including exact account allocation and raw source checks,
            // instead of implementing a second chart of accounts here.
            abort_unless($invoice->evidence === 'SIMULATED', 409, 'Settlement invoice provenance requires reconciliation.');
            $audit = app(InvoiceReconciliationAudit::class)->inspect((new Invoice)->newFromBuilder((array) $invoice));
            abort_unless($audit['status'] === 'reconciled', 409, 'Settlement invoice postings require reconciliation.');
            $paid = $this->receiptTotal($invoice, 'finance_payments', 'payment');
            $refunds = DB::table('finance_refunds')->where('invoice_id', $invoice->id);
            $refund = $this->receiptTotal($invoice, 'finance_refunds', 'refund');
            $vendorRefund = self::exactMinor((clone $refunds)->sum('vendor_minor'));
            $commissionRefund = self::exactMinor((clone $refunds)->sum('commission_minor'));
            $taxRefund = self::exactMinor((clone $refunds)->sum('tax_minor'));
            $credited = $this->receiptTotal($invoice, 'finance_unpaid_credits', 'unpaid_credit');
            $invoiceTotal = self::exactMinor($invoice->total_minor);
            $invoiceVendor = self::exactMinor($invoice->vendor_minor);
            $invoiceSubtotal = self::exactMinor($invoice->subtotal_minor);
            $invoiceCommission = self::exactMinor($invoice->commission_minor);
            $invoiceTax = self::exactMinor($invoice->tax_minor);
            self::requireInvoiceBounds($invoiceTotal, $invoiceSubtotal, $invoiceVendor, $invoiceCommission, $invoiceTax,
                $paid, $credited, $refund, $vendorRefund, $commissionRefund, $taxRefund);
            // Original gross bounds preserve completed reservations even after
            // refunds, while negative offsets may never exceed actual refund debt.
            $sourceEarned = $paid === $invoiceTotal ? $invoiceVendor - $vendorRefund : 0;
            $reservations = $this->reservedSource('invoice_id', self::exactMinor($invoice->id),
                0, $paid === $invoiceTotal ? $invoiceVendor : 0, $sourceEarned);
            $reserved = $reservations['reserved'];
            // Positive earnings require full capture and a completed holding period.
            // Refund debt after a prior settlement is carried forward immediately.
            $mature = Carbon::parse($invoice->created_at)->addDays($holdDays)->lte(now());
            $earned = $paid === $invoiceTotal && ($mature || $reserved !== 0)
                ? self::addMinor($invoiceVendor, -$vendorRefund, true) : 0;
            if ($this->held((int) $invoice->id)) {
                $earned = min($earned, $reservations['completed']);
            }
            if ($executingSettlement !== null) {
                // An open negative offset is not yet a completed recovery.
                // It cannot make a positive reservation safe to dispatch.
                // Conversely, a negative reservation may offset only debt
                // from completed payouts, never an unexecuted reservation.
                $amount = $reservations['settlements'][$executingSettlement] ?? 0;
                if ($amount > 0) {
                    $exposure = self::addMinor($reservations['completed'], $reservations['positive_open'], true);
                    abort_if($exposure > $earned || ! $mature,
                        409, 'Reserved invoice earnings changed; reject and rebuild.');
                } elseif ($amount < 0) {
                    $debt = max(0, self::addMinor($reservations['completed'], -$sourceEarned, true));
                    abort_if($reservations['negative_open'] > $debt,
                        409, 'Settlement offset requires completed payout debt; reject and rebuild.');
                }
            }
            $available = self::addMinor($earned, -$reserved, true);
            if ($available !== 0) {
                $lines[] = ['invoice_id' => (int) $invoice->id, 'adjustment_id' => null, 'amount_minor' => $available];
            }
            $gross = self::addMinor($gross, $invoiceSubtotal);
            $commission = self::addMinor($commission, $invoiceCommission);
            $tax = self::addMinor($tax, $invoiceTax);
            $refunded = self::addMinor($refunded, $refund);
        }
        $adjustments = DB::table('commercial_adjustments as a')->join('commercial_adjustment_approvals as p', 'p.adjustment_id', '=', 'a.id')->where('a.vendor_id', $vendor)->where('a.currency', $currency)->select('a.*', 'p.approved_by', 'p.created_at as approved_at')->orderBy('a.id')->get();
        foreach ($adjustments as $adjustment) {
            $approved = $this->approvedAdjustmentAmount($adjustment);
            $reserved = $this->reservedSource('adjustment_id', self::exactMinor($adjustment->id),
                min(0, $approved), max(0, $approved))['reserved'];
            $available = self::addMinor($approved, -$reserved, true);
            if ($available !== 0) {
                $lines[] = ['invoice_id' => null, 'adjustment_id' => (int) $adjustment->id, 'amount_minor' => $available];
            }
        }

        $totalAvailable = 0;
        foreach ($lines as $line) {
            $totalAvailable = self::addMinor($totalAvailable, $line['amount_minor'], true);
        }

        return ['vendor_id' => $vendor, 'currency' => $currency, 'minor_units' => $precision, 'gross_invoiced_minor' => $gross, 'commission_invoiced_minor' => $commission, 'tax_invoiced_minor' => $tax, 'refunded_minor' => $refunded, 'available_minor' => $totalAvailable, 'lines' => $lines, 'evidence' => 'SIMULATED', 'real_payout_enabled' => false];
    }

    /**
     * One authoritative exact-money check for the settlement detail DTO.
     * Mixed signed refund-debt lines may reconcile to a positive payable;
     * neither oversized SQL sums nor float-origin amounts may pass as green.
     */
    public function reconciles(object $settlement, iterable $lines): bool
    {
        $total = 0;
        foreach ($lines as $line) {
            $total = self::addMinor($total, self::exactMinor($line->amount_minor, true), true);
        }

        return $total === self::exactMinor($settlement->amount_minor);
    }

    /** Persisted reservation lines must belong to this exact vendor denomination. */
    public function linesMatchScope(object $settlement, iterable $lines): bool
    {
        $precision = self::exactMinor($settlement->minor_units);
        if ($precision > 3 || $settlement->evidence !== 'SIMULATED') {
            return false;
        }
        $seen = [];
        foreach ($lines as $line) {
            if (($line->invoice_id === null) === ($line->adjustment_id === null)
                || self::exactMinor($line->amount_minor, true) === 0) {
                return false;
            }
            $invoice = $line->invoice_id !== null;
            $id = self::exactMinor($invoice ? $line->invoice_id : $line->adjustment_id);
            $key = ($invoice ? 'invoice:' : 'adjustment:').$id;
            if ($id === 0 || isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
            $source = DB::table($invoice ? 'finance_invoices' : 'commercial_adjustments')->find($id);
            if (! $source || self::exactMinor($source->vendor_id) !== self::exactMinor($settlement->vendor_id)
                || $source->currency !== $settlement->currency
                || self::exactMinor($source->minor_units) !== $precision) {
                return false;
            }
            if ($invoice && $source->evidence !== 'SIMULATED') {
                return false;
            }
            if (! $invoice && ! DB::table('commercial_adjustment_approvals')->where('adjustment_id', $id)->exists()) {
                return false;
            }
        }

        return $seen !== [];
    }

    private function held(int $invoice): bool
    {
        return CorporateHostedCollection::settlementHeld($invoice) || DB::table('finance_refund_requests')->where('invoice_id', $invoice)->where('status', 'pending')->exists()
            || DB::table('gateway_cases')->where('invoice_id', $invoice)->where('status', 'open')->exists();
    }

    public function draft(int $vendor, string $currency, int $actor, string $key): object
    {
        $this->enabled();

        return DB::transaction(function () use ($vendor, $currency, $actor, $key) {
            $requester = User::whereKey($actor)->lockForUpdate()->firstOrFail();
            abort_unless($requester->account_status === 'active'
                && ($requester->role === 'admin' || ($requester->role === 'vendor' && $requester->id === $vendor)), 403);
            $vendorAccount = User::whereKey($vendor)->where('role', 'vendor')->lockForUpdate()->firstOrFail();
            abort_unless($vendorAccount->account_status === 'active', 409,
                'A suspended vendor cannot reserve new payable settlements.');
            $requestKey = hash('sha256', $actor.':'.$key);
            if ($old = DB::table('commercial_settlements')->where('request_key', $requestKey)->first()) {
                abort_unless((int) $old->vendor_id === $vendor && $old->currency === $currency, 409, 'Settlement key payload mismatch.');

                return $old;
            }
            $schedule = DB::table('commercial_settlement_schedules')->where('vendor_id', $vendor)->where('currency', $currency)->lockForUpdate()->first();
            abort_unless($schedule && $schedule->enabled && $schedule->next_due_at <= now()->toDateTimeString(), 409, 'Settlement schedule is disabled or not due.');
            $balance = $this->balances($vendor, $currency, (int) $schedule->hold_days, true);
            abort_unless($balance['available_minor'] >= (int) $schedule->minimum_minor && $balance['available_minor'] > 0, 409, 'No eligible payable balance.');
            $id = DB::table('commercial_settlements')->insertGetId(['number' => 'SIM-SET-'.Str::ulid(), 'vendor_id' => $vendor, 'currency' => $currency, 'minor_units' => $balance['minor_units'], 'amount_minor' => $balance['available_minor'], 'state' => 'pending', 'request_key' => $requestKey, 'created_by' => $actor, 'evidence' => 'SIMULATED', 'created_at' => now(), 'updated_at' => now()]);
            foreach ($balance['lines'] as $line) {
                DB::table('commercial_settlement_lines')->insert($line + ['settlement_id' => $id, 'created_at' => now()]);
            }
            $this->event($id, $actor, 'drafted');

            return DB::table('commercial_settlements')->find($id);
        }, 3);
    }

    public function transition(int $id, int $actor, string $action): object
    {
        $this->enabled();

        return DB::transaction(function () use ($id, $actor, $action) {
            $reviewer = User::whereKey($actor)->lockForUpdate()->firstOrFail();
            abort_unless($reviewer->role === 'admin' && $reviewer->account_status === 'active', 403);
            $hint = DB::table('commercial_settlements')->find($id);
            abort_unless($hint, 404);
            $vendorAccount = User::whereKey($hint->vendor_id)->lockForUpdate()->firstOrFail();
            // Reject remains available for supervised release of an old
            // reservation; approval/execution must recheck current vendor status.
            if ($action !== 'reject') {
                abort_unless($vendorAccount->role === 'vendor'
                    && $vendorAccount->account_status === 'active', 409,
                    'Vendor payout approval is held until account review.');
            }
            $s = DB::table('commercial_settlements')->where('id', $id)->lockForUpdate()->first();
            // Durable provider claims retain this reservation even after a timeout.
            // Cancel only a provably unsent/failed payout through its own workflow.
            if (in_array($action, ['reject', 'simulate-payout'], true)) {
                abort_if(DB::table('commercial_payouts')->where('settlement_id', $id)->where('status', '!=', 'cancelled')->exists(), 409, 'A payout claim owns this settlement; reconcile or safely cancel it before a legacy transition.');
            }
            $target = ['approve' => 'approved', 'reject' => 'rejected', 'simulate-payout' => 'simulated_paid'][$action] ?? null;
            abort_unless($target, 422);
            if ($s->state === $target) {
                return $s;
            }
            abort_unless($action === 'reject' ? in_array($s->state, ['pending', 'approved'], true) : $s->state === ($action === 'simulate-payout' ? 'approved' : 'pending'), 409, 'Invalid settlement transition.');
            if ($action !== 'reject') {
                $lines = DB::table('commercial_settlement_lines')->where('settlement_id', $id)->get();
                abort_unless($lines->isNotEmpty() && $this->reconciles($s, $lines)
                    && $this->linesMatchScope($s, $lines)
                    && $s->amount_minor > 0, 409, 'Settlement lines do not reconcile.');
                // Lock invoices in the same order as draft; payment/refund writers
                // serialize on these exact invoice rows. Every held claim must remain covered.
                $schedule = DB::table('commercial_settlement_schedules')->where('vendor_id', $s->vendor_id)->where('currency', $s->currency)->first();
                abort_unless($schedule && $schedule->enabled, 409, 'Settlement schedule is disabled.');
                $balance = $this->balances((int) $s->vendor_id, $s->currency, (int) $schedule->hold_days, true, $id);
                abort_unless($balance['available_minor'] >= 0, 409, 'Refund or adjustment changed the payable balance; reject and rebuild.');
                foreach (DB::table('commercial_settlement_lines')->where('settlement_id', $id)->where('amount_minor', '>', 0)->whereNotNull('invoice_id')->pluck('invoice_id') as $invoiceId) {
                    abort_if($this->held((int) $invoiceId), 409, 'A refund request or dispute holds this settlement.');
                }

            }
            $values = ['state' => $target, 'updated_at' => now()];
            if ($action === 'approve') {
                $values += ['approved_by' => $actor, 'approved_at' => now()];
            }
            if ($action === 'simulate-payout') {
                $values['executed_at'] = now();
                DB::table('commercial_settlement_schedules')->where('vendor_id', $s->vendor_id)->where('currency', $s->currency)->update(['next_due_at' => now()->addDays((int) $schedule->interval_days), 'updated_at' => now()]);
            }
            DB::table('commercial_settlements')->where('id', $id)->update($values);
            $this->event($id, $actor, $action);

            return DB::table('commercial_settlements')->find($id);
        }, 3);
    }

    private function event(int $id, int $actor, string $action): void
    {
        DB::table('commercial_settlement_events')->insert(['settlement_id' => $id, 'actor_id' => $actor, 'action' => $action, 'created_at' => now()]);
        DB::table('audit_events')->insert(['actor_id' => $actor, 'action' => 'finance.settlement.'.$action, 'subject' => (string) $id, 'created_at' => now()]);
    }
}
