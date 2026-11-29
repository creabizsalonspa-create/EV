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
    private static function exactAggregate(mixed $value): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT);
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
        $payments = DB::table('finance_payments')->select('invoice_id')->selectRaw('SUM(amount_minor) AS paid')->groupBy('invoice_id');
        $refunds = DB::table('finance_refunds')->select('invoice_id')->selectRaw('SUM(amount_minor) AS refunded, SUM(commission_minor) AS commission_refunded, SUM(vendor_minor) AS vendor_refunded')->groupBy('invoice_id');
        $credits = DB::table('finance_unpaid_credits')->select('invoice_id')->selectRaw('SUM(amount_minor) AS credited, SUM(commission_minor) AS commission_credited, SUM(vendor_minor) AS vendor_credited')->groupBy('invoice_id');
        $rows = DB::query()->fromSub($q->select('id', 'currency', 'minor_units', 'total_minor', 'commission_minor', 'vendor_minor'), 'i')
            ->leftJoinSub($payments, 'p', 'p.invoice_id', '=', 'i.id')->leftJoinSub($refunds, 'r', 'r.invoice_id', '=', 'i.id')->leftJoinSub($credits, 'c', 'c.invoice_id', '=', 'i.id')
            ->select('i.currency', 'i.minor_units')->selectRaw('COUNT(*) AS invoice_count, SUM(i.total_minor) AS invoiced_minor, SUM(COALESCE(p.paid,0)) AS paid_minor, SUM(COALESCE(r.refunded,0)) AS refunded_minor, SUM(COALESCE(c.credited,0)) AS unpaid_credited_minor, SUM(CASE WHEN i.total_minor > COALESCE(p.paid,0) + COALESCE(c.credited,0) THEN i.total_minor - COALESCE(p.paid,0) - COALESCE(c.credited,0) ELSE 0 END) AS outstanding_minor, SUM(i.commission_minor) AS commission_minor, SUM(i.vendor_minor) AS vendor_allocated_minor, SUM(COALESCE(r.commission_refunded,0)) AS commission_refunded_minor, SUM(COALESCE(r.vendor_refunded,0)) AS vendor_refunded_minor, SUM(COALESCE(c.commission_credited,0)) AS commission_credited_minor, SUM(COALESCE(c.vendor_credited,0)) AS vendor_credited_minor')
            ->groupBy('i.currency', 'i.minor_units')->orderBy('i.currency')->orderBy('i.minor_units')->get();
        $groups = $rows->map(function ($row) use ($r) {
            $result = ['currency' => $row->currency, 'minor_units' => (int) $row->minor_units, 'evidence' => 'SIMULATED'];
            $fields = ['invoice_count', 'invoiced_minor', 'paid_minor', 'refunded_minor', 'unpaid_credited_minor', 'outstanding_minor'];
            if (in_array($r->user()->role, ['vendor', 'admin'], true)) {
                $fields = array_merge($fields, ['commission_minor', 'vendor_allocated_minor', 'commission_refunded_minor', 'vendor_refunded_minor', 'commission_credited_minor', 'vendor_credited_minor']);
            }
            foreach ($fields as $field) {
                $result[$field] = self::exactAggregate($row->$field);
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
