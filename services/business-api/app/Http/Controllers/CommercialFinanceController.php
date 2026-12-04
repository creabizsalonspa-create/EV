<?php

namespace App\Http\Controllers;

use App\Models\Finance\Invoice;
use App\Models\Finance\Payment;
use App\Models\Finance\Refund;
use App\Security\CurrentFinanceReader;
use App\Services\Finance\FinanceService;
use App\Services\Ocpi\CreditRefundEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CommercialFinanceController extends Controller
{
    private const MAX_EXACT_MINOR = 9_007_199_254_740_991;

    /** Never serialize >2^53-1 integers that native/browser reports round. */
    private static function exactAggregate(mixed $value, bool $sqlite = false): int
    {
        if ($sqlite && is_float($value)) {
            abort_unless(is_finite($value) && $value >= 0 && $value <= self::MAX_EXACT_MINOR
                && floor($value) === $value, 409, 'Financial aggregate exceeds supported exact integer bounds; narrow the period.');

            return (int) $value;
        }
        $number = (is_int($value) || is_string($value)) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        abort_if($number === false || $number < 0 ||
            $number > self::MAX_EXACT_MINOR,
            409, 'Financial aggregate exceeds supported exact integer bounds; narrow the period.');

        return $number;
    }

    /**
     * Invoice allocations are original nonnegative postings, not signed
     * settlement balances. Refunds and unpaid credits cannot reverse more
     * than their original allocation, even when each aggregate fits JSON.
     */
    private static function netAllocation(int $original, int $refunded, int $credited = 0): int
    {
        abort_if($refunded > $original || $credited > $original - $refunded,
            409, 'Financial reversals exceed the original posting; reconcile the source.');

        return $original - $refunded - $credited;
    }

    /** Never echo client replay keys or their future fingerprints in an API DTO. */
    private static function safeRefundRequest(object $row): object
    {
        unset($row->request_key, $row->fingerprint);

        return $row;
    }

    /**
     * Only the authenticated POST acknowledgement carries a domain-separated
     * binding to its persisted request identity. Neither the original replay
     * key nor this binding is returned in history or reviewer responses.
     */
    private static function refundAcknowledgement(object $row): object
    {
        $row->request_receipt = hash('sha256', 'refund-request-v1:'.$row->user_id.':'.$row->invoice_id.':'.$row->id.':'.$row->request_key);

        return self::safeRefundRequest($row);
    }

    private function invoices(Request $r)
    {
        return Invoice::query()->when($r->user()->role !== 'admin', fn ($q) => $q->where($r->user()->role === 'vendor' ? 'vendor_id' : 'user_id', $r->user()->id));
    }

    public function report(Request $r)
    {
        return DB::transaction(fn () => $this->currentReport($r), 3);
    }

    /** Only scoped, individually valid receipt facts enter the report aggregate. */
    private function receiptAggregate($scope, string $table, string $kind, string $alias, bool $sqlite)
    {
        $max = self::MAX_EXACT_MINOR;
        $sum = $sqlite ? 'TOTAL' : 'SUM';
        $evidence = $kind === 'unpaid_credit' ? 'SIMULATED_NONCASH' : 'SIMULATED';
        $valid = "p.amount_minor BETWEEN 1 AND {$max} AND p.amount_minor <= i.total_minor AND p.evidence = '{$evidence}' AND j.invoice_id = i.id AND j.kind = '{$kind}' AND j.currency = i.currency AND j.amount_minor = p.amount_minor AND j.created_at >= i.created_at AND p.created_at >= j.created_at";
        if ($sqlite) {
            $valid .= " AND typeof(p.amount_minor) = 'integer' AND typeof(j.amount_minor) = 'integer'";
        }
        if ($kind !== 'payment') {
            foreach (['tax_minor', 'commission_minor', 'vendor_minor'] as $field) {
                $valid .= " AND p.{$field} BETWEEN 0 AND {$max} AND p.{$field} <= i.{$field}";
                if ($sqlite) {
                    $valid .= " AND typeof(p.{$field}) = 'integer'";
                }
            }
            $valid .= ' AND CAST(p.tax_minor AS DECIMAL) + CAST(p.commission_minor AS DECIMAL) + CAST(p.vendor_minor AS DECIMAL) = p.amount_minor';
        }
        if ($kind === 'unpaid_credit') {
            $valid .= ' AND p.currency = i.currency AND p.minor_units = i.minor_units AND p.amount_minor = i.total_minor';
        }
        $q = DB::table($table.' as p')->join('finance_invoices as i', 'i.id', '=', 'p.invoice_id')
            ->leftJoin('finance_journals as j', 'j.id', '=', 'p.journal_id')
            ->whereIn('p.invoice_id', (clone $scope)->select('id'))
            ->select('p.invoice_id')->groupBy('p.invoice_id')
            ->selectRaw("MIN(CASE WHEN {$valid} THEN 1 ELSE 0 END) AS source_valid")
            ->selectRaw('COUNT(*) AS receipt_count, COUNT(DISTINCT p.journal_id) AS distinct_journals')
            ->selectRaw("{$sum}(CASE WHEN {$valid} THEN p.amount_minor ELSE 0 END) AS {$alias}");
        if ($kind !== 'payment') {
            foreach (['tax', 'commission', 'vendor'] as $field) {
                $q->selectRaw("{$sum}(CASE WHEN {$valid} THEN p.{$field}_minor ELSE 0 END) AS {$field}_{$alias}");
            }
        }

        return $q;
    }

    /** Group same-second receipts before checking historical captured balance. */
    private function cashChronology($scope, bool $sqlite)
    {
        $sum = $sqlite ? 'TOTAL' : 'SUM';
        $max = self::MAX_EXACT_MINOR;
        $events = function (string $table, string $sign) use ($scope, $max) {
            return DB::table($table)->whereIn('invoice_id', (clone $scope)->select('id'))
                ->select(['invoice_id', 'created_at'])
                ->selectRaw("CASE WHEN amount_minor BETWEEN 1 AND {$max} THEN {$sign}amount_minor ELSE 0 END AS cash_delta");
        };
        $buckets = DB::query()->fromSub($events('finance_payments', '')->unionAll($events('finance_refunds', '-')), 'cash_events')
            ->select(['invoice_id', 'created_at'])->selectRaw("{$sum}(cash_delta) AS delta")
            ->groupBy('invoice_id', 'created_at');
        $running = DB::query()->fromSub($buckets, 'cash_buckets')->select('invoice_id')
            ->selectRaw("{$sum}(delta) OVER (PARTITION BY invoice_id ORDER BY created_at ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS cash_balance");

        return DB::query()->fromSub($running, 'running_cash')->select('invoice_id')
            ->selectRaw('MIN(cash_balance) AS minimum_balance')->groupBy('invoice_id');
    }

    private function currentReport(Request $r)
    {
        app(CurrentFinanceReader::class)->requireCurrent($r);
        $v = $r->validate(['currency' => 'sometimes|regex:/^[A-Z]{3}$/', 'from' => 'sometimes|date_format:Y-m-d', 'to' => ['sometimes', 'date_format:Y-m-d', Rule::when($r->filled('from'), 'after_or_equal:from')]]);
        $q = $this->invoices($r)->when($r->filled('currency'), fn ($q) => $q->where('currency', $r->input('currency')));
        if (isset($v['from'])) {
            $q->where('created_at', '>=', $v['from'].' 00:00:00');
        }
        if (isset($v['to'])) {
            $q->where('created_at', '<=', $v['to'].' 23:59:59.999999');
        }
        // One SQL statement observes invoice/payment/refund postings in a consistent
        // database snapshot and avoids a query per invoice on long financial reports.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $payments = $this->receiptAggregate($q, 'finance_payments', 'payment', 'paid', $sqlite);
        $refunds = $this->receiptAggregate($q, 'finance_refunds', 'refund', 'refunded', $sqlite);
        $credits = $this->receiptAggregate($q, 'finance_unpaid_credits', 'unpaid_credit', 'credited', $sqlite);
        $cashChronology = $this->cashChronology($q, $sqlite);
        $max = self::MAX_EXACT_MINOR;
        $valid = "i.minor_units BETWEEN 0 AND 3 AND i.evidence = 'SIMULATED'";
        foreach (['total_minor', 'subtotal_minor', 'tax_minor', 'commission_minor', 'vendor_minor'] as $field) {
            $valid .= " AND i.{$field} BETWEEN 0 AND {$max}";
            if ($sqlite) {
                $valid .= " AND typeof(i.{$field}) = 'integer'";
            }
        }
        if ($sqlite) {
            $valid .= " AND typeof(i.minor_units) = 'integer'";
        }
        $valid .= ' AND CAST(i.vendor_minor AS DECIMAL) + CAST(i.commission_minor AS DECIMAL) = i.subtotal_minor AND CAST(i.subtotal_minor AS DECIMAL) + CAST(i.tax_minor AS DECIMAL) = i.total_minor';
        $valid .= ' AND COALESCE(p.source_valid,1) = 1 AND COALESCE(r.source_valid,1) = 1 AND COALESCE(c.source_valid,1) = 1';
        // Balanced postings do not prove that the original quote belongs
        // to this invoice's charging session, customer or vendor.
        $valid .= ' AND q.evidence = i.evidence AND q.charging_session_id = i.charging_session_id
            AND q.user_id = i.user_id AND q.vendor_id = i.vendor_id AND q.country = i.country
            AND q.currency = i.currency AND q.minor_units = i.minor_units AND q.created_at <= i.created_at';
        // Invoice issuance must itself be represented by exactly one matching
        // journal, not merely by an imported invoice with plausible totals.
        $issuanceValid = 'source_invoice.currency = i.currency AND source_invoice.amount_minor = i.total_minor AND source_invoice.created_at >= i.created_at';
        if ($sqlite) {
            $issuanceValid .= " AND typeof(source_invoice.amount_minor) = 'integer'";
        }
        $valid .= " AND (SELECT COUNT(*) FROM finance_journals AS source_invoice WHERE source_invoice.invoice_id = i.id AND source_invoice.kind = 'invoice') = 1";
        $valid .= " AND EXISTS (SELECT 1 FROM finance_journals AS source_invoice WHERE source_invoice.invoice_id = i.id AND source_invoice.kind = 'invoice' AND {$issuanceValid})";
        // Count the authoritative journals in the same snapshot. An orphaned
        // payment/refund/credit journal must not silently disappear from totals.
        foreach (['payment' => 'p', 'refund' => 'r', 'unpaid_credit' => 'c'] as $kind => $alias) {
            $valid .= " AND COALESCE({$alias}.receipt_count,0) = COALESCE({$alias}.distinct_journals,0) AND COALESCE({$alias}.receipt_count,0) = (SELECT COUNT(*) FROM finance_journals AS source_journal WHERE source_journal.invoice_id = i.id AND source_journal.kind = '{$kind}')";
        }
        // An unpaid source credit extinguishes the entire unpaid obligation.
        // A captured or refunded invoice cannot also carry an unpaid credit.
        $valid .= ' AND (COALESCE(c.receipt_count,0) = 0 OR (c.receipt_count = 1 AND COALESCE(p.receipt_count,0) = 0 AND COALESCE(r.receipt_count,0) = 0))';
        $valid .= ' AND COALESCE(p.paid,0) + COALESCE(c.credited,0) <= i.total_minor AND COALESCE(r.refunded,0) <= COALESCE(p.paid,0)';
        $valid .= ' AND COALESCE(clock.minimum_balance,0) >= 0';
        $valid .= ' AND COALESCE(r.commission_refunded,0) + COALESCE(c.commission_credited,0) <= i.commission_minor AND COALESCE(r.vendor_refunded,0) + COALESCE(c.vendor_credited,0) <= i.vendor_minor';
        $valid .= ' AND COALESCE(r.tax_refunded,0) + COALESCE(c.tax_credited,0) <= i.tax_minor';
        $projection = 'COUNT(*) AS invoice_count, SUM(i.total_minor) AS invoiced_minor, SUM(COALESCE(p.paid,0)) AS paid_minor, SUM(COALESCE(r.refunded,0)) AS refunded_minor, SUM(COALESCE(c.credited,0)) AS unpaid_credited_minor, SUM(CASE WHEN i.total_minor > COALESCE(p.paid,0) + COALESCE(c.credited,0) THEN i.total_minor - COALESCE(p.paid,0) - COALESCE(c.credited,0) ELSE 0 END) AS outstanding_minor, SUM(i.commission_minor) AS commission_minor, SUM(i.vendor_minor) AS vendor_allocated_minor, SUM(COALESCE(r.commission_refunded,0)) AS commission_refunded_minor, SUM(COALESCE(r.vendor_refunded,0)) AS vendor_refunded_minor, SUM(COALESCE(c.commission_credited,0)) AS commission_credited_minor, SUM(COALESCE(c.vendor_credited,0)) AS vendor_credited_minor';
        if ($sqlite) {
            // Nonnegative validated facts are exact up to 2^53-1; TOTAL
            // avoids SQLite signed-64-bit SUM overflow on oversized groups.
            $projection = str_replace('SUM(', 'TOTAL(', $projection);
        }
        $rows = DB::query()->fromSub($q->select('id', 'currency', 'minor_units', 'total_minor', 'subtotal_minor', 'tax_minor', 'commission_minor', 'vendor_minor', 'evidence', 'created_at', 'quote_id', 'charging_session_id', 'user_id', 'vendor_id', 'country'), 'i')
            ->leftJoin('finance_session_quotes as q', 'q.id', '=', 'i.quote_id')
            ->leftJoinSub($payments, 'p', 'p.invoice_id', '=', 'i.id')->leftJoinSub($refunds, 'r', 'r.invoice_id', '=', 'i.id')->leftJoinSub($credits, 'c', 'c.invoice_id', '=', 'i.id')
            ->leftJoinSub($cashChronology, 'clock', 'clock.invoice_id', '=', 'i.id')
            ->select('i.currency', 'i.minor_units')->selectRaw($projection)
            ->selectRaw("MIN(CASE WHEN {$valid} THEN 1 ELSE 0 END) AS source_valid")
            ->groupBy('i.currency', 'i.minor_units')->orderBy('i.currency')->orderBy('i.minor_units')->get();
        $groups = $rows->map(function ($row) use ($r, $sqlite) {
            abort_unless((int) $row->source_valid === 1 && preg_match('/\A[A-Z]{3}\z/', $row->currency) === 1,
                409, 'Financial report source requires reconciliation.');
            $result = ['currency' => $row->currency, 'minor_units' => (int) $row->minor_units, 'evidence' => 'SIMULATED'];
            $fields = ['invoice_count', 'invoiced_minor', 'paid_minor', 'refunded_minor', 'unpaid_credited_minor', 'outstanding_minor'];
            if (in_array($r->user()->role, ['vendor', 'admin'], true)) {
                $fields = array_merge($fields, ['commission_minor', 'vendor_allocated_minor', 'commission_refunded_minor', 'vendor_refunded_minor', 'commission_credited_minor', 'vendor_credited_minor']);
            }
            foreach ($fields as $field) {
                $result[$field] = self::exactAggregate($row->$field, $sqlite);
            }
            $result['net_collected_minor'] = self::netAllocation($result['paid_minor'], $result['refunded_minor']);
            if (isset($result['commission_minor'])) {
                $result['net_commission_allocated_minor'] = self::netAllocation($result['commission_minor'], $result['commission_refunded_minor'], $result['commission_credited_minor']);
                $result['net_vendor_allocated_minor'] = self::netAllocation($result['vendor_allocated_minor'], $result['vendor_refunded_minor'], $result['vendor_credited_minor']);
            }

            return $result;
        });

        return response()->json(['groups' => $groups, 'real_money_movement' => false, 'note' => 'Invoice allocations are not payout eligibility. Settlement balances are separately reconciled.'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function requests(Request $r)
    {
        return DB::transaction(function () use ($r) {
            app(CurrentFinanceReader::class)->requireCurrent($r);

            return response()->json(DB::table('finance_refund_requests')
                ->whereIn('invoice_id', $this->invoices($r)->select('id'))
                ->orderByDesc('id')->paginate(25)->through(function ($row) {
                    if ($row->ocpi_credit_record_id !== null) {
                        $row->source_credit_evidence = app(CreditRefundEvidence::class)->present(
                            Invoice::findOrFail($row->invoice_id), (int) $row->ocpi_credit_record_id
                        );
                    }

                    return self::safeRefundRequest($row);
                }))->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function requestRefund(Request $r, Invoice $invoice)
    {
        abort_unless($invoice->user_id === $r->user()->id, 404);

        return DB::transaction(function () use ($r, $invoice) {
            $current = app(CurrentFinanceReader::class)->requireCurrent($r);
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->role === 'customer' && $invoice->user_id === $current->id, 404);
            // Validate private refund terms only after the persisted current
            // customer and original invoice owner are authorized.
            $v = $r->validate(['ocpi_credit_record_id' => 'sometimes|integer|min:1', 'amount_minor' => 'required|integer|between:1,2000000000', 'reason' => 'required|string|max:500', 'idempotency_key' => 'required|string|max:100']);
            if (isset($v['ocpi_credit_record_id'])) {
                $v['ocpi_credit_record_id'] = (int) $v['ocpi_credit_record_id'];
            }
            $old = DB::table('finance_refund_requests')->where('user_id', $current->id)->where('request_key', $v['idempotency_key'])->first();
            if ($old) {
                abort_unless($old->invoice_id === $invoice->id && (int) $old->amount_minor === (int) $v['amount_minor'] && $old->reason === $v['reason'] && ($old->ocpi_credit_record_id ?? null) === ($v['ocpi_credit_record_id'] ?? null), 409, 'Refund request key conflict.');

                return response()->json(self::refundAcknowledgement($old))
                    ->header('Cache-Control', 'private, no-store');
            }
            if (isset($v['ocpi_credit_record_id'])) {
                $credit = app(CreditRefundEvidence::class)->require($invoice, (int) $v['ocpi_credit_record_id']);
                abort_if(DB::table('finance_refund_requests')->where('ocpi_credit_record_id', $credit->id)->exists(), 409, 'Credit source already has a refund review.');
            }
            $available = (int) Payment::where('invoice_id', $invoice->id)->sum('amount_minor') - (int) Refund::where('invoice_id', $invoice->id)->sum('amount_minor') - (int) DB::table('finance_refund_requests')->where('invoice_id', $invoice->id)->where('status', 'pending')->sum('amount_minor');
            abort_unless((int) $v['amount_minor'] <= $available, 409, 'Requested amount exceeds unreserved captured funds.');
            $id = DB::table('finance_refund_requests')->insertGetId(['invoice_id' => $invoice->id, 'user_id' => $current->id, 'request_key' => $v['idempotency_key'], 'ocpi_credit_record_id' => $v['ocpi_credit_record_id'] ?? null, 'amount_minor' => (int) $v['amount_minor'], 'reason' => $v['reason'], 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

            return response()->json(
                self::refundAcknowledgement(DB::table('finance_refund_requests')->find($id)), 201
            )->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function review(Request $r, int $request, FinanceService $finance)
    {
        return DB::transaction(function () use ($r, $request, $finance) {
            // Lock the current reviewer before the invoice and request. A
            // demoted/suspended cached Admin cannot authorize money changes.
            $current = app(CurrentFinanceReader::class)->requireCurrent($r);
            $row = DB::table('finance_refund_requests')->find($request);
            abort_unless($row, 404);
            // Same lock order as payments/settlements: invoice first, then workflow row.
            $invoice = Invoice::whereKey($row->invoice_id)->lockForUpdate()->firstOrFail();
            abort_unless($current->role === 'admin'
                || ($current->role === 'vendor' && $invoice->vendor_id === $current->id), 404);
            $v = $r->validate([
                'decision' => 'required|in:approve,reject',
                'note' => 'required|string|max:500',
            ]);
            $row = DB::table('finance_refund_requests')->where('id', $request)->lockForUpdate()->first();
            $status = $v['decision'] === 'approve' ? 'approved' : 'rejected';
            if ($row->status !== 'pending') {
                abort_unless($row->status === $status && $row->decision_note === $v['note'], 409, 'Refund request already reviewed.');

                return response()->json(self::safeRefundRequest($row))
                    ->header('Cache-Control', 'private, no-store');
            }
            if ($status === 'approved' && $row->ocpi_credit_record_id !== null) {
                app(CreditRefundEvidence::class)->require($invoice, (int) $row->ocpi_credit_record_id);
            }
            abort_if($status === 'approved' && (config('payments.provider', 'mock') !== 'mock' || DB::table('gateway_checkouts')->where('invoice_id', $invoice->id)->where('provider', '!=', 'mock')->exists()), 503, 'Provider refund execution is required; ledger-only approval is disabled.');
            $refund = $status === 'approved' ? $finance->refund($invoice, $current->id, (int) $row->amount_minor, 'request-'.$row->id, $row->reason) : null;
            DB::table('finance_refund_requests')->where('id', $request)->update(['status' => $status, 'reviewed_by' => $current->id, 'decision_note' => $v['note'], 'refund_id' => $refund?->id, 'updated_at' => now()]);
            DB::table('audit_events')->insert(['actor_id' => $current->id, 'action' => 'finance.refund_request.'.$status, 'subject' => (string) $request, 'created_at' => now()]);

            return response()->json(
                self::safeRefundRequest(DB::table('finance_refund_requests')->find($request))
            )->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
