<?php

namespace App\Services\Ocpi;

use App\Models\Finance\Invoice;
use App\Models\OcpiProvider;
use App\Models\OcpiRecord;
use App\Services\Finance\FinanceService;
use App\Services\Finance\InvoiceReconciliationAudit;
use App\Services\Finance\Money;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Read-only lineage into the canonical ledger; no partner settlement authority. */
class PartnerBillingReconciliation
{
    public function page(OcpiProvider $provider, array $filters): array
    {
        $rows = $this->query($provider, $filters)->paginate(25, ['*'], 'page', $filters['page'] ?? 1);
        $rows->through(fn ($cdr) => $this->row($provider, $cdr));

        return $rows->toArray() + ['schema_version' => 1, 'provider_id' => $provider->id, 'read_only' => true, 'billing_authority' => false, 'payment_execution' => false];
    }

    public function exportRows(OcpiProvider $provider, array $filters): array
    {
        // Fail closed instead of silently exporting only a page of a larger report.
        $records = $this->query($provider, $filters)->limit(251)->get();
        abort_if($records->count() > 250, 409, 'Narrow partner filters to at most 250 source records.');

        return $records->map(fn ($cdr) => $this->row($provider, $cdr))->all();
    }

    private function query(OcpiProvider $provider, array $filters)
    {
        return OcpiRecord::where('ocpi_provider_id', $provider->id)->where('module', 'cdrs')
            ->when($filters['currency'] ?? null, fn ($q, $currency) => $q->where('normalized->currency', $currency))
            ->when($filters['country_code'] ?? null, fn ($q, $country) => $q->where('country_code', $country))
            ->when($filters['party_id'] ?? null, fn ($q, $party) => $q->where('party_id', $party))
            ->when(($filters['kind'] ?? 'all') === 'credits', fn ($q) => $q->where('normalized->credit', true))
            ->when(($filters['kind'] ?? 'all') === 'charges', fn ($q) => $q->where(fn ($x) => $x->where('normalized->credit', false)->orWhereNull('normalized->credit')))
            ->orderByDesc('id');
    }

    private function row(OcpiProvider $provider, OcpiRecord $cdr): array
    {
        $reconciler = new CdrReconciler;

        return ['id' => $cdr->id, 'external_id' => $cdr->external_id, 'country_code' => $cdr->country_code, 'party_id' => $cdr->party_id,
            'currency' => $cdr->normalized['currency'] ?? null, 'credit' => ($cdr->normalized['credit'] ?? false) === true,
            'received_at' => $cdr->received_at, 'source' => $reconciler->inspect($provider, $cdr), 'billing' => $this->lineage($provider, $cdr, $reconciler)];
    }

    private function lineage(OcpiProvider $provider, OcpiRecord $cdr, CdrReconciler $reconciler): array
    {
        $integrity = app(StoredSourceIntegrity::class);
        if ($cdr->module !== 'cdrs' || $cdr->ocpi_provider_id !== $provider->id || ! $integrity->consistent($cdr)) {
            return ['status' => 'source_requires_review'];
        }
        $credit = ($cdr->normalized['credit'] ?? false) === true;
        $original = $cdr;
        if ($credit) {
            $reference = $cdr->normalized['credit_reference_id'] ?? null;
            $original = is_string($reference) ? OcpiRecord::where('ocpi_provider_id', $provider->id)->where('module', 'cdrs')->where('country_code', $cdr->country_code)->where('party_id', $cdr->party_id)->where('external_id', $reference)->first() : null;
            if (! $original || ($original->normalized['credit'] ?? false) === true || $original->id === $cdr->id) {
                return ['status' => 'original_requires_review'];
            }
        }
        if ($credit && (! $integrity->consistent($original)
            || ! $reconciler->matchesCreditIdentity($original, $cdr))) {
            return ['status' => 'source_requires_review'];
        }
        $receipt = DB::table('ocpi_test_invoice_receipts')->where('source_cdr_record_id', $original->id)->first();
        if (! $receipt) {
            return ['status' => 'not_invoiced'];
        }
        $invoice = Invoice::find($receipt->invoice_id);
        // The receipt must still identify the original local session and payer.
        // A provider reassignment never grants access to its previous owner's invoices.
        if (! $invoice || $invoice->vendor_id !== $provider->owner_id
            || $invoice->charging_session_id !== (int) $receipt->charging_session_id
            || $invoice->user_id !== (int) $receipt->actor_id) {
            return ['status' => 'scope_requires_review'];
        }
        if ($invoice->evidence !== 'SIMULATED' || $invoice->currency !== ($original->normalized['currency'] ?? null)) {
            return ['status' => 'source_requires_review'];
        }
        // The invoice, its quote and the receipt must refer to the same recorded transaction.
        $linkedOrder = DB::table('charging_sessions as charging')
            ->join('ocpi_roaming_orders as roaming', 'roaming.id', '=', 'charging.roaming_order_id')
            ->join('finance_session_quotes as quote', 'quote.charging_session_id', '=', 'charging.id')
            ->where('quote.id', $invoice->quote_id)
            ->where('quote.user_id', $receipt->actor_id)
            ->where('quote.vendor_id', $invoice->vendor_id)
            ->where('charging.id', $receipt->charging_session_id)
            ->where('roaming.id', $receipt->order_id)
            ->where('roaming.user_id', $receipt->actor_id)
            ->where('roaming.provider_id', $provider->id)
            ->where('roaming.provider_owner_id', $invoice->vendor_id)
            ->first([
                'charging.status as charging_status',
                'charging.created_at as charging_started_at',
                'charging.stopped_at as charging_stopped_at',
                'charging.energy_wh as charging_energy_wh',
                'charging.currency as charging_currency',
                'charging.total_minor as charging_subtotal_minor',
                'charging.rate_minor_per_kwh as charging_rate_minor_per_kwh',
                'quote.evidence as quote_evidence',
                'quote.country as quote_country',
                'quote.currency as quote_currency',
                'quote.minor_units as quote_minor_units',
                'quote.rate_minor_per_kwh as quote_rate_minor_per_kwh',
                'quote.tax_bps as quote_tax_bps',
                'quote.commission_bps as quote_commission_bps',
                'roaming.state',
                'roaming.source_status',
                'roaming.reconciliation_state',
                'roaming.energy_wh',
                'roaming.source_session_record_id',
                'roaming.source_cdr_record_id',
                'roaming.source_session_hash',
                'roaming.source_cdr_hash',
            ]);
        if (! $linkedOrder) {
            return ['status' => 'scope_requires_review'];
        }
        // The canonical charging transaction records the finalized amount before tax.
        if ($linkedOrder->charging_status !== 'stopped'
            || (string) $linkedOrder->charging_energy_wh !== (string) $invoice->energy_wh
            || $linkedOrder->charging_currency !== $invoice->currency
            || (string) $linkedOrder->charging_subtotal_minor !== (string) $invoice->subtotal_minor) {
            return ['status' => 'source_requires_review'];
        }
        // The original authorization only supports the exact source evidence
        // recorded by the completed order and its TEST invoice receipt.
        if ($linkedOrder->state !== 'source_completed'
            || $linkedOrder->source_status !== 'COMPLETED'
            || $linkedOrder->reconciliation_state !== 'source_consistent'
            || (! is_int($linkedOrder->energy_wh) && ! is_string($linkedOrder->energy_wh))
            || (string) $linkedOrder->energy_wh !== (string) $invoice->energy_wh
            || (int) $linkedOrder->source_session_record_id !== (int) $receipt->source_session_record_id
            || (int) $linkedOrder->source_cdr_record_id !== (int) $receipt->source_cdr_record_id
            || $linkedOrder->source_session_hash !== $receipt->source_session_hash
            || $linkedOrder->source_cdr_hash !== $receipt->source_cdr_hash
            || ! $this->matchesConsentSnapshot($receipt, $provider, $invoice, $linkedOrder)) {
            return ['status' => 'source_requires_review'];
        }
        $session = OcpiRecord::find($receipt->source_session_record_id);
        $normalizer = app(RecordNormalizer::class);
        // The original charge may omit evidence supplied by both the credit and session.
        try {
            $verified = $session && $session->module === 'sessions' && $integrity->consistent($session) && $session->ocpi_provider_id === $provider->id && $original->ocpi_provider_id === $provider->id
                && $session->country_code === $original->country_code && $session->party_id === $original->party_id
                && $reconciler->matchesChargingIdentity($original, $session, $session->external_id)
                && (! $credit || $reconciler->matchesChargingIdentity($cdr, $session, $session->external_id))
                && hash_equals($receipt->source_cdr_hash, $original->content_hash) && hash_equals($receipt->source_session_hash, $session->content_hash)
                && hash_equals($receipt->source_cdr_hash, $normalizer->hash($original->payload)) && hash_equals($receipt->source_session_hash, $normalizer->hash($session->payload))
                && hash_equals($cdr->content_hash, $normalizer->hash($cdr->payload));
        } catch (\Throwable) {
            $verified = false;
        }
        if (! $verified) {
            return ['status' => 'source_requires_review'];
        }
        // The original charge and its credits require a clear current source
        // history in addition to the recorded consent snapshot.
        if (app(SessionMeterHistory::class)->requiresReview($session)
            || app(CdrSessionClaims::class)->hasCompetingCharge($original, $session->external_id)) {
            return ['status' => 'source_requires_review'];
        }
        // A balanced aggregate is not sufficient: a capture posted to the
        // wrong account or an orphan journal must not certify partner billing.
        // Keep the existing review DTO and never disclose contradictory totals.
        try {
            $audit = app(InvoiceReconciliationAudit::class)->inspect($invoice);
        } catch (HttpException $error) {
            if ($error->getStatusCode() !== 409) {
                throw $error;
            }

            return ['status' => 'source_requires_review'];
        }
        if ($audit['status'] !== 'reconciled') {
            return ['status' => 'source_requires_review'];
        }
        // A later payment or reversal must not replace the amounts that passed the audit.
        $state = FinanceService::collectionState(
            $audit['invoiced_minor'], $audit['paid_minor'], $audit['refunded_minor'],
            $audit['unpaid_credited_minor'], $audit['amount_due_minor']
        );
        $reviews = DB::table('finance_refund_requests')->where('invoice_id', $invoice->id)
            ->when($credit, fn ($q) => $q->where('ocpi_credit_record_id', $cdr->id));
        $notes = DB::table('finance_unpaid_credits')->where('invoice_id', $invoice->id)
            ->when($credit, fn ($q) => $q->where('credit_record_id', $cdr->id));

        return ['status' => 'test_invoice_linked', 'invoice' => ['id' => $invoice->id, 'number' => $invoice->number, 'currency' => $invoice->currency, 'minor_units' => $invoice->minor_units, 'total_minor' => $invoice->total_minor, 'evidence' => $invoice->evidence],
            'state' => $state, 'paid_minor' => $audit['paid_minor'], 'refunded_minor' => $audit['refunded_minor'], 'unpaid_credited_minor' => $audit['unpaid_credited_minor'], 'due_minor' => $audit['amount_due_minor'], 'ledger_balanced' => true,
            'refund_review_count' => $reviews->count(), 'refund_reviews' => $reviews->orderByDesc('id')->limit(5)->get(['id', 'status', 'amount_minor'])->all(), 'noncash_credit_count' => $notes->count()];
    }

    private function matchesConsentSnapshot(object $receipt, OcpiProvider $provider, Invoice $invoice, object $linkedOrder): bool
    {
        try {
            $snapshot = json_decode(Crypt::decryptString($receipt->snapshot_ciphertext), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return false;
        }
        if (! is_array($snapshot)) {
            return false;
        }

        // The snapshot records the completed source and amounts the customer
        // approved. Ledger balance alone cannot establish that agreement.
        $expected = [
            'order_id' => (int) $receipt->order_id,
            'provider_id' => $provider->id,
            'vendor_id' => $invoice->vendor_id,
            'country' => $invoice->country,
            'currency' => $invoice->currency,
            'minor_units' => $invoice->minor_units,
            'energy_wh' => $invoice->energy_wh,
            'subtotal_minor' => $invoice->subtotal_minor,
            'tax_minor' => $invoice->tax_minor,
            'total_minor' => $invoice->total_minor,
            'policy_hash' => $receipt->policy_hash,
            'source_session_record_id' => (int) $receipt->source_session_record_id,
            'source_cdr_record_id' => (int) $receipt->source_cdr_record_id,
            'source_session_hash' => $receipt->source_session_hash,
            'source_cdr_hash' => $receipt->source_cdr_hash,
        ];
        foreach ($expected as $field => $expectedValue) {
            if (($snapshot[$field] ?? null) !== $expectedValue) {
                return false;
            }
        }

        if ($linkedOrder->quote_evidence !== $invoice->evidence
            || $linkedOrder->quote_country !== $invoice->country
            || $linkedOrder->quote_currency !== $invoice->currency) {
            return false;
        }
        foreach (['minor_units', 'rate_minor_per_kwh', 'tax_bps', 'commission_bps'] as $field) {
            $approved = $snapshot[$field] ?? null;
            $quoted = $linkedOrder->{'quote_'.$field};
            if (! is_int($approved) || ($quoted !== $approved && $quoted !== (string) $approved)) {
                return false;
            }
        }

        // Laravel persists these transaction timestamps at whole-second precision.
        $interval = [
            'started_at' => $linkedOrder->charging_started_at,
            'stopped_at' => $linkedOrder->charging_stopped_at,
        ];
        foreach ($interval as $field => $stored) {
            $approved = StoredSourceTimestamp::formatUtc($snapshot[$field] ?? null);
            if ($approved === null || ! StoredSourceTimestamp::matches($stored, substr($approved, 0, 19).'Z')) {
                return false;
            }
        }

        $approvedRate = $snapshot['rate_minor_per_kwh'];
        $chargingRate = $linkedOrder->charging_rate_minor_per_kwh;
        if ($approvedRate < 1 || $approvedRate > 1_000_000
            || (! is_int($chargingRate) && ! is_string($chargingRate))
            || (string) $chargingRate !== (string) $approvedRate) {
            return false;
        }

        // A balanced journal must still reconcile with the tax and vendor
        // allocation terms approved for the TEST invoice.
        $taxBps = $snapshot['tax_bps'];
        $commissionBps = $snapshot['commission_bps'];
        $energyWh = $invoice->energy_wh;
        $subtotal = $invoice->subtotal_minor;
        if ($taxBps < 0 || $taxBps > 10_000 || $commissionBps < 0 || $commissionBps > 10_000
            || $energyWh < 1 || $energyWh > 1_000_000
            || $subtotal <= 0 || $subtotal > 2_000_000_000
            || $subtotal !== Money::multiplyDivide($energyWh, $approvedRate, 1000)) {
            return false;
        }
        $commission = Money::multiplyDivide($subtotal, $commissionBps, 10_000);

        return $invoice->tax_minor === Money::multiplyDivide($subtotal, $taxBps, 10_000)
            && $invoice->commission_minor === $commission
            && $invoice->vendor_minor === $subtotal - $commission;
    }
}
