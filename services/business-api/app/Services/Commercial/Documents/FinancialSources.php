<?php

namespace App\Services\Commercial\Documents;

use App\Models\User;
use App\Services\Commercial\CorporateBilling;
use App\Services\Commercial\SettlementService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class FinancialSources
{
    private const MAX_EXACT_MINOR = 9_007_199_254_740_991;

    /**
     * PostgreSQL SUM/numeric and other canonical records can be returned
     * as numeric strings. Reject decimals and any integer a web/native
     * report could round before creating an immutable signed PDF/CSV.
     */
    private static function exactMoney(mixed $value, bool $signed = false): int
    {
        // FILTER_VALIDATE_INT also accepts whole-valued PHP floats and true.
        // Those types can already have lost precision before we see them:
        // immutable invoice sources must be integers or decimal DB strings.
        abort_unless(is_int($value) || is_string($value), 409, 'Document source amount exceeds exact integer bounds.');
        $number = filter_var($value, FILTER_VALIDATE_INT);
        abort_unless($number !== false
            && $number <= self::MAX_EXACT_MINOR
            && $number >= ($signed ? -self::MAX_EXACT_MINOR : 0),
            409, 'Document source amount exceeds exact integer bounds.');

        return $number;
    }

    /**
     * An immutable TEST document must not be rendered from floating-point
     * array_sum results when individually valid line items overflow.
     * Signed settlement refund debts remain supported within exact bounds.
     */
    private static function sumExact(array $lines, string $field, bool $signed = false): int
    {
        $total = 0;
        foreach ($lines as $line) {
            $value = self::exactMoney($line[$field], $signed);
            $total = self::exactMoney($total + $value, $signed);
        }

        return $total;
    }

    public const TABLES = [
        'charging_invoice' => 'finance_invoices',
        'charging_credit' => 'finance_refunds',
        'charging_unpaid_credit' => 'finance_unpaid_credits',
        'subscription_invoice' => 'commercial_subscription_invoices',
        'subscription_credit' => 'subscription_credits',
        'vendor_settlement' => 'commercial_settlements',
        'corporate_statement' => 'corporate_statements',
    ];

    private function requireSubscriptionCreditSource(object $credit, object $invoice): void
    {
        $amount = self::exactMoney($credit->amount_minor);
        abort_unless($amount > 0 && $amount <= self::exactMoney($invoice->total_minor)
            && self::exactMoney($credit->subtotal_minor) <= self::exactMoney($invoice->subtotal_minor)
            && self::exactMoney($credit->tax_minor) <= self::exactMoney($invoice->tax_minor)
            && (int) $credit->subscription_id === (int) $invoice->subscription_id
            && $credit->currency === $invoice->currency
            && self::exactMoney($credit->minor_units) === self::exactMoney($invoice->minor_units),
            409, 'Subscription credit does not reconcile to its immutable invoice.');

        $linked = DB::table('subscription_credit_requests as request')
            ->join('commercial_subscription_receipts as receipt', 'receipt.id', '=', 'request.receipt_id')
            ->where('request.id', $credit->request_id)
            ->where('request.subscription_id', $invoice->subscription_id)
            ->where('request.invoice_id', $invoice->id)
            ->where('request.receipt_id', $credit->receipt_id)
            ->where('request.actor_id', $credit->actor_id)
            ->where('request.amount_minor', $amount)
            ->where('request.currency', $invoice->currency)
            ->where('request.reason', $credit->reason)
            ->where('receipt.invoice_id', $invoice->id)
            ->where('receipt.currency', $invoice->currency)
            ->where('receipt.amount_minor', self::exactMoney($invoice->total_minor))
            ->where('receipt.evidence', $credit->evidence)
            ->exists();
        abort_unless($linked, 409, 'Subscription credit request or receipt requires reconciliation.');
    }

    public function read(User $actor, string $kind, int $id, bool $lock = false): array
    {
        abort_unless(isset(self::TABLES[$kind]), 422);
        $query = DB::table(self::TABLES[$kind])->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row, 404);
        $credit = str_ends_with($kind, '_credit');
        if ($kind === 'corporate_statement') {
            $detail = app(CorporateBilling::class)->statement($id, $actor->id);
            $user = (int) $row->payer_id;
            $vendor = null;
            $lines = $detail['lines']->map(fn ($line) => ['reference' => $line->invoice_number, 'invoice_id' => (int) $line->invoice_id, 'amount_minor' => self::exactMoney($line->total_minor), 'subtotal_minor' => self::exactMoney($line->subtotal_minor), 'tax_minor' => self::exactMoney($line->tax_minor), 'cost_center_code' => $line->cost_center_code, 'cost_center_name' => $line->cost_center_name, 'reason' => $line->cost_center_code.' — '.$line->cost_center_name])->all();
            abort_unless(self::sumExact($lines, 'amount_minor') === self::exactMoney($row->total_minor)
                && self::sumExact($lines, 'subtotal_minor') === self::exactMoney($row->subtotal_minor)
                && self::sumExact($lines, 'tax_minor') === self::exactMoney($row->tax_minor),
                409, 'Corporate statement source lines do not reconcile.');
            $countries = DB::table('finance_invoices')->whereIn('id', array_column($lines, 'invoice_id'))->pluck('country')->unique();
            abort_unless($countries->count() === 1, 409, 'Corporate statement requires one immutable invoice jurisdiction.');
            $values = [
                'country' => $countries->first(), 'issuer_vendor_id' => null, 'tax_bps' => null,
                'original_number' => $row->number, 'invoice_reference' => $row->number,
                'subtotal_minor' => self::exactMoney($row->subtotal_minor), 'tax_minor' => self::exactMoney($row->tax_minor), 'total_minor' => self::exactMoney($row->total_minor),
                'currency' => $row->currency, 'minor_units' => (int) $row->minor_units,
                'evidence' => 'SIMULATED_CORPORATE_STATEMENT', 'state_at_generation' => $detail['state'],
                'description_en' => 'Corporate consolidated statement', 'description_ar' => 'كشف حساب شركة مجمع',
                'lines' => $lines, 'period' => $row->period, 'due_at' => $row->due_at,
                'tax_treatment' => 'CONSOLIDATED_SOURCE_TAX_NO_NEW_TAX',
                'status_notice_en' => 'Corporate statement state at generation: '.$detail['state'].'. Consolidation does not replace underlying invoices or prove real payment.',
                'status_notice_ar' => 'حالة كشف الشركة وقت الإنشاء: '.$detail['state'].'. التجميع لا يحل محل الفواتير الأصلية ولا يثبت دفعاً فعلياً.',
            ];
        } elseif ($kind === 'vendor_settlement') {
            $user = $vendor = (int) $row->vendor_id;
            abort_unless($actor->id === $vendor || $actor->role === 'admin', 404);
            $sourceLines = DB::table('commercial_settlement_lines')->where('settlement_id', $id)->orderBy('id')->get();
            // Reuse the canonical settlement scope guard before reading
            // invoice references or adjustment reasons into a private artifact.
            // A matching gross sum alone cannot authorize another vendor's data.
            abort_unless(app(SettlementService::class)->linesMatchScope($row, $sourceLines),
                409, 'Settlement statement source scope requires reconciliation.');
            $lines = $sourceLines->map(function ($line) {
                $invoice = $line->invoice_id ? DB::table('finance_invoices')->find($line->invoice_id) : null;
                $adjustment = $line->adjustment_id ? DB::table('commercial_adjustments')->find($line->adjustment_id) : null;
                abort_unless(($invoice !== null) !== ($adjustment !== null), 409, 'Settlement source line requires reconciliation.');

                return ['invoice_id' => $line->invoice_id ? (int) $line->invoice_id : null, 'adjustment_id' => $line->adjustment_id ? (int) $line->adjustment_id : null, 'reference' => $invoice?->number ?? ('ADJ-'.$adjustment->id), 'amount_minor' => self::exactMoney($line->amount_minor, true), 'reason' => $adjustment?->reason];
            })->all();
            abort_unless(self::sumExact($lines, 'amount_minor', true) === self::exactMoney($row->amount_minor, true),
                409, 'Settlement statement lines do not reconcile.');
            $values = [
                'country' => null, 'issuer_vendor_id' => null, 'tax_bps' => null,
                'original_number' => $row->number, 'invoice_reference' => $row->number,
                'subtotal_minor' => self::exactMoney($row->amount_minor, true), 'tax_minor' => 0, 'total_minor' => self::exactMoney($row->amount_minor, true),
                'currency' => $row->currency, 'minor_units' => (int) $row->minor_units,
                'evidence' => $row->evidence, 'state_at_generation' => $row->state,
                'description_en' => 'Vendor settlement statement', 'description_ar' => 'كشف تسوية المورد',
                'lines' => $lines, 'tax_treatment' => 'STATEMENT_ONLY_NO_NEW_TAX',
                'status_notice_en' => 'Settlement state at generation: '.$row->state.'. This snapshot is not proof of a real bank transfer; consult the current payout record.',
                'status_notice_ar' => 'حالة التسوية وقت الإنشاء: '.$row->state.'. هذه النسخة لا تثبت تحويلاً مصرفياً فعلياً؛ راجع سجل الصرف الحالي.',
            ];
        } elseif (str_starts_with($kind, 'charging_')) {
            $invoice = $credit ? DB::table('finance_invoices')->find($row->invoice_id) : $row;
            abort_unless($invoice, 409, 'Charging document invoice source requires reconciliation.');
            $user = (int) $invoice->user_id;
            $vendor = (int) $invoice->vendor_id;
            abort_unless($actor->id === $user || ($actor->role === 'vendor' && $actor->id === $vendor)
                || $actor->role === 'admin', 404);
            $quote = DB::table('finance_session_quotes')->find($invoice->quote_id);
            abort_unless($quote
                && self::exactMoney($quote->charging_session_id) === self::exactMoney($invoice->charging_session_id)
                && self::exactMoney($quote->user_id) === self::exactMoney($invoice->user_id)
                && self::exactMoney($quote->vendor_id) === self::exactMoney($invoice->vendor_id)
                && $quote->country === $invoice->country && $quote->currency === $invoice->currency
                && self::exactMoney($quote->minor_units) === self::exactMoney($invoice->minor_units)
                && self::exactMoney($quote->tax_bps) <= 10000,
                409, 'Charging document quote scope requires reconciliation.');
            $values = [
                'country' => $invoice->country,
                'tax_bps' => (int) $quote->tax_bps,
                'original_number' => $credit ? $row->credit_note_number : $row->number,
                'invoice_reference' => $invoice->number,
                'subtotal_minor' => $credit
                    ? self::exactMoney($row->amount_minor) - self::exactMoney($row->tax_minor)
                    : self::exactMoney($row->subtotal_minor),
                'tax_minor' => self::exactMoney($row->tax_minor),
                'total_minor' => $credit
                    ? self::exactMoney($row->amount_minor)
                    : self::exactMoney($row->total_minor),
                'currency' => $invoice->currency, 'minor_units' => (int) $invoice->minor_units,
                'evidence' => $row->evidence,
                'description_en' => $kind === 'charging_unpaid_credit' ? 'Unpaid charging invoice credit (no cash or refund)' : ($credit ? 'Charging credit note' : 'Charging session'),
                'description_ar' => $kind === 'charging_unpaid_credit' ? 'تسوية فاتورة شحن غير مدفوعة دون حركة نقدية أو استرداد' : ($credit ? 'إشعار دائن للشحن' : 'جلسة شحن'),
                'energy_wh' => $credit ? null : (int) $invoice->energy_wh,
            ];
        } else {
            $invoice = $credit ? DB::table('commercial_subscription_invoices')->find($row->invoice_id) : $row;
            abort_unless($invoice, 409, 'Subscription document invoice source requires reconciliation.');
            $subscription = DB::table('commercial_subscriptions')->find($invoice->subscription_id);
            abort_unless($subscription, 409, 'Subscription document account source requires reconciliation.');
            $user = (int) $subscription->user_id;
            abort_unless($actor->id === $user || $actor->role === 'admin', 404);
            if ($credit) {
                $this->requireSubscriptionCreditSource($row, $invoice);
            }
            $plan = DB::table('commercial_plan_versions')->find($invoice->plan_id);
            $vendor = null;
            $values = [
                'country' => null, 'tax_bps' => (int) $plan->tax_bps,
                'original_number' => $row->number, 'invoice_reference' => $invoice->number,
                'subtotal_minor' => self::exactMoney($row->subtotal_minor),
                'tax_minor' => self::exactMoney($row->tax_minor),
                'total_minor' => $credit
                    ? self::exactMoney($row->amount_minor)
                    : self::exactMoney($row->total_minor),
                'currency' => $invoice->currency, 'minor_units' => (int) $invoice->minor_units,
                'evidence' => $row->evidence,
                'description_en' => ($credit ? 'Subscription credit note — ' : 'Subscription — ').$plan->name,
                'description_ar' => ($credit ? 'إشعار دائن للاشتراك — ' : 'اشتراك — ').$plan->name,
                'period_start' => $invoice->period_start, 'period_end' => $invoice->period_end,
            ];
        }
        abort_unless($kind === 'corporate_statement' || $actor->id === $user || ($actor->role === 'vendor' && $actor->id === $vendor) || $actor->role === 'admin', 404);
        abort_unless($values['minor_units'] >= 0 && $values['minor_units'] <= 3
            && self::exactMoney($values['total_minor'], true) ===
                self::exactMoney($values['subtotal_minor'], true) +
                    self::exactMoney($values['tax_minor'])
            && $values['total_minor'] === $values['subtotal_minor'] + $values['tax_minor'],
            409, 'Source financial record does not reconcile.');
        $buyer = User::findOrFail($user);

        return $values + ['source_kind' => $kind, 'source_id' => $id, 'user_id' => $user, 'vendor_id' => $vendor, 'issued_at' => $row->created_at, 'reason' => $kind === 'charging_unpaid_credit' ? Crypt::decryptString($row->reason) : ($credit ? $row->reason : null), 'recipient' => ['id' => $user, 'name' => $buyer->name, 'email' => $buyer->email]];
    }
}
