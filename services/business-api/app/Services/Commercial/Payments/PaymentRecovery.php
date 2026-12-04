<?php

namespace App\Services\Commercial\Payments;

use App\Models\Finance\Invoice;
use App\Services\Commercial\SubscriptionCreditService;
use App\Services\Commercial\SubscriptionGateway;
use App\Services\Finance\InvoiceReconciliationAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** Durable operational journal; immutable invoices/payment journals remain the financial truth. */
class PaymentRecovery
{
    private static ?array $context = null;

    public static function providerKey(string $fallback): string
    {
        return self::$context ? 'recovery:'.self::$context['id'] : $fallback;
    }

    public static function metadata(): array
    {
        return self::$context ? ['creabiz_recovery' => (string) self::$context['id']] : [];
    }

    public static function sent(): void
    {
        if (! self::$context) {
            return;
        }
        abort_unless(DB::table('payment_recovery_intents')->where('id', self::$context['id'])->where('lease', self::$context['lease'])->where('lease_until', '>', now())->exists(), 409, 'Payment operation lease expired; reconcile before retrying.');
        self::$context['sent'] = true;
    }

    public static function observe(array $body): void
    {
        if (! self::$context) {
            return;
        }
        // Never retain PaymentMethod tokens, client secrets, card details or raw provider payloads.
        $observation = array_intersect_key($body, array_flip(['id', 'status', 'amount', 'amount_received', 'currency', 'payment_intent', 'livemode']));
        // Expanded provider objects may contain customer data and client secrets.
        self::$context['observation'] = array_filter($observation, 'is_scalar');
    }

    public function run(string $scope, object $checkout, int $actor, string $kind, string $key, array $payload, callable $action): object
    {
        abort_unless(in_array($scope, ['charging', 'subscription'], true) && in_array($kind, ['authorize', 'capture', 'refund', 'cancel', 'authenticate'], true), 422);
        if ($checkout->provider !== 'stripe_test') {
            return $action();
        }
        abort_if(app()->environment('production'), 503);
        // A caller-owned outer transaction would roll back the supposedly durable preparation.
        abort_unless(DB::transactionLevel() === 0 || app()->runningUnitTests(), 409, 'Invoke payment operations outside caller transactions.');
        $identity = hash('sha256', json_encode([$scope, $checkout->id, $kind, $kind === 'refund' ? $key : 'single'], JSON_THROW_ON_ERROR));
        $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        abort_if(DB::table('payment_recovery_intents')->where('identity', $identity)->where('status', 'executing')->where('lease_until', '>', now())->exists(), 409, 'Payment operation is executing; refresh its recovery state.');
        $lease = Str::random(48);
        $row = DB::transaction(function () use ($scope, $checkout, $actor, $kind, $identity, $fingerprint, $lease) {
            // Serialize at the canonical billable root before locking a checkout.
            $table = $scope === 'charging' ? 'gateway_checkouts' : 'subscription_gateway_checkouts';
            if ($scope === 'charging') {
                DB::table('finance_invoices')->where('id', $checkout->invoice_id)->lockForUpdate()->firstOrFail();
            } else {
                DB::table('commercial_subscriptions')->where('id', $checkout->subscription_id)->lockForUpdate()->firstOrFail();
            }
            DB::table($table)->where('id', $checkout->id)->lockForUpdate()->firstOrFail();
            $old = DB::table('payment_recovery_intents')->where('identity', $identity)->lockForUpdate()->first();
            if ($old) {
                abort_unless(hash_equals($old->fingerprint, $fingerprint), 409, 'Recovery operation payload changed.');
                if ($old->status === 'completed') {
                    return $old;
                }
                abort_if($old->status === 'executing' && $old->lease_until > now()->toDateTimeString(), 409, 'Payment operation is executing; refresh its recovery state.');
                abort_if(in_array($old->status, ['uncertain', 'executing', 'needs_review'], true) && $old->retry_until <= now()->toDateTimeString(), 409, 'Provider retry window expired; signed evidence or reconciliation is required.');
            }
            if ($scope === 'charging') {
                abort_if(DB::table('payment_recovery_intents as p')->join('gateway_checkouts as c', 'c.id', '=', 'p.checkout_id')->where('p.scope', 'charging')->where('c.invoice_id', $checkout->invoice_id)->where('p.identity', '!=', $identity)->whereIn('p.status', ['executing', 'uncertain', 'needs_review'])->exists(), 409, 'An unresolved provider operation holds this invoice.');
            }
            if ($scope === 'subscription') {
                abort_if(DB::table('payment_recovery_intents as p')->join('subscription_gateway_checkouts as c', 'c.id', '=', 'p.checkout_id')->where('p.scope', 'subscription')->where('c.invoice_id', $checkout->invoice_id)->where('p.identity', '!=', $identity)->whereIn('p.status', ['executing', 'uncertain', 'needs_review'])->exists(), 409, 'An unresolved provider operation holds this invoice.');
            }
            abort_if(DB::table('payment_recovery_intents')->where('scope', $scope)->where('checkout_id', $checkout->id)->when($old, fn ($q) => $q->where('id', '!=', $old->id))->whereIn('status', ['executing', 'uncertain', 'needs_review'])->exists(), 409, 'Another unresolved payment operation blocks this checkout.');
            if (! $old) {
                $id = DB::table('payment_recovery_intents')->insertGetId(['identity' => $identity, 'scope' => $scope, 'checkout_id' => $checkout->id, 'actor_id' => $actor, 'kind' => $kind, 'fingerprint' => $fingerprint, 'provider' => 'stripe_test', 'currency' => $checkout->currency, 'amount_minor' => (int) ($payload[1] ?? $checkout->amount_minor), 'status' => 'prepared', 'retry_until' => now()->addHours(23), 'created_at' => now(), 'updated_at' => now()]);
                $old = DB::table('payment_recovery_intents')->find($id);
            }
            DB::table('payment_recovery_intents')->where('id', $old->id)->update(['status' => 'executing', 'lease' => $lease, 'lease_until' => now()->addMinutes(3), 'attempts' => $old->attempts + 1, 'updated_at' => now()]);
            $this->event($old->id, 'executing');

            $claimed = DB::table('payment_recovery_intents')->find($old->id);
            $claimed->prior_uncertain = in_array($old->status, ['uncertain', 'executing', 'needs_review'], true);

            return $claimed;
        }, 3);
        if ($row->status === 'completed') {
            return DB::table($scope === 'charging' ? 'gateway_checkouts' : 'subscription_gateway_checkouts')->find($checkout->id);
        }
        $prior = self::$context;
        self::$context = ['id' => $row->id, 'lease' => $lease, 'sent' => false, 'observation' => null, 'prior_uncertain' => $row->prior_uncertain];
        try {
            $result = $action();
            $this->finish($row->id, $lease, 'completed', self::$context['observation']);

            return $result;
        } catch (Throwable $error) {
            $this->finish($row->id, $lease, (self::$context['sent'] || self::$context['prior_uncertain']) ? 'uncertain' : 'rejected', self::$context['observation']);
            throw $error;
        } finally {
            self::$context = $prior;
        }
    }

    /** Internal boundary: invoke only after verified provider evidence and its ledger post, in one transaction. */
    public function resolveEvidence(string $scope, int $checkout, string $kind, array $evidence): void
    {
        $query = DB::table('payment_recovery_intents')->where('scope', $scope)->where('checkout_id', $checkout)->where('kind', $kind)->where('status', '!=', 'completed');
        foreach ($query->lockForUpdate()->get() as $intent) {
            if ((int) $intent->amount_minor !== ($evidence['amount'] ?? null) || $intent->currency !== ($evidence['currency'] ?? null)) {
                continue;
            }
            if ($kind === 'refund') {
                $reference = $evidence['id'] ?? null;
                if (! is_string($reference) || preg_match('/^re_[A-Za-z0-9]+$/D', $reference) !== 1) {
                    continue;
                }
                // Authenticated explicit recovery metadata takes precedence.
                // A malformed cached observation cannot veto committed evidence.
                $recoveryId = $evidence['recovery_id'] ?? null;
                if ($recoveryId !== null) {
                    if ((! is_int($recoveryId) && ! is_string($recoveryId))
                        || (string) $recoveryId !== (string) $intent->id) {
                        continue;
                    }
                } else {
                    $observation = is_string($intent->observation)
                        ? json_decode($intent->observation, true, 16) : null;
                    if (! is_array($observation) || ($observation['id'] ?? null) !== $reference) {
                        continue;
                    }
                }
            }
            DB::table('payment_recovery_intents')->where('id', $intent->id)->update(['status' => 'completed', 'lease' => null, 'lease_until' => null, 'observation' => json_encode(array_intersect_key($evidence, array_flip(['id', 'amount', 'currency'])), JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            $this->event($intent->id, 'completed');
        }
    }

    /** Bounded worker reconciles only committed local/provider evidence; it never sends payment mutations. */
    public function scan(int $limit = 100): int
    {
        $ids = DB::table('payment_recovery_intents')->whereIn('status', ['executing', 'uncertain', 'needs_review'])->where(function ($q) {
            $q->whereNull('lease_until')->orWhere('lease_until', '<=', now());
        })->orderByRaw('CASE WHEN last_local_scan_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('last_local_scan_at')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $hint = DB::table('payment_recovery_intents')->find($id);
                $table = $hint->scope === 'charging' ? 'gateway_checkouts' : 'subscription_gateway_checkouts';
                $source = DB::table($table)->find($hint->checkout_id);
                // Match the posting transaction's serialization root before
                // locking the checkout. Otherwise the receipt and journal
                // audit can observe different committed invoice populations.
                if ($source) {
                    if ($hint->scope === 'charging') {
                        Invoice::whereKey($source->invoice_id)->lockForUpdate()->first();
                    } else {
                        DB::table('commercial_subscriptions')->where('id', $source->subscription_id)->lockForUpdate()->first();
                    }
                }
                $checkout = DB::table($table)->where('id', $hint->checkout_id)->lockForUpdate()->first();
                $intent = DB::table('payment_recovery_intents')->where('id', $id)->lockForUpdate()->first();
                if (! in_array($intent->status, ['executing', 'uncertain', 'needs_review'], true) || ($intent->lease_until && $intent->lease_until > now()->toDateTimeString())) {
                    return;
                }
                DB::table('payment_recovery_intents')->where('id', $id)
                    ->update(['last_local_scan_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
                $operations = $hint->scope === 'charging' ? 'gateway_operations' : 'subscription_gateway_operations';
                $op = DB::table($operations)->where('checkout_id', $intent->checkout_id)->where('kind', $intent->kind);
                $match = null;
                if ($intent->kind === 'refund' && $hint->scope === 'charging') {
                    // A damaged or missing observation cannot prove a particular refund.
                    // Leave it for review rather than aborting the entire bounded scan.
                    $observation = $intent->observation ? json_decode($intent->observation, true, 16) : null;
                    $reference = is_array($observation) ? ($observation['id'] ?? null) : null;
                    if (is_string($reference) && preg_match('/^re_[A-Za-z0-9]+$/D', $reference)) {
                        $match = $op->where('provider_reference', $reference)->where('amount_minor', $intent->amount_minor)->first();
                    }
                } elseif ($intent->kind !== 'refund') {
                    $match = $op->where('amount_minor', $intent->amount_minor)->first();
                }
                if ($hint->scope === 'subscription' && $intent->kind === 'refund') {
                    $match = DB::table('subscription_credits as c')->join('subscription_credit_requests as r', 'r.id', '=', 'c.request_id')->where('r.recovery_identity', $intent->identity)->where('r.checkout_id', $intent->checkout_id)->where('c.amount_minor', $intent->amount_minor)->select('c.*')->first();
                }
                if ($checkout && $match && $this->committedEvidenceMatches($intent, $checkout, $match)) {
                    DB::table('payment_recovery_intents')->where('id', $id)->update(['status' => 'completed', 'lease' => null, 'lease_until' => null, 'updated_at' => now()]);
                    $this->event($id, 'completed');
                } elseif ($intent->status !== 'needs_review') {
                    DB::table('payment_recovery_intents')->where('id', $id)->update(['status' => 'needs_review', 'lease' => null, 'lease_until' => null, 'updated_at' => now()]);
                    $this->event($id, 'needs_review');
                }
            }, 3);
        }

        return $ids->count();
    }

    /** A local operation row alone is not proof that money was posted. */
    private function committedEvidenceMatches(object $intent, object $checkout, object $operation): bool
    {
        if ($checkout->provider !== $intent->provider || $checkout->currency !== $intent->currency) {
            return false;
        }
        if ($intent->kind === 'capture') {
            if ($checkout->status !== 'captured') {
                return false;
            }
            if ($intent->scope === 'subscription') {
                return (string) $checkout->amount_minor === (string) $intent->amount_minor
                    && $this->subscriptionCaptureMatches($checkout, $operation);
            }

            return is_string($checkout->provider_reference)
                && preg_match('/^pi_[A-Za-z0-9]+$/D', $checkout->provider_reference) === 1
                && $operation->provider_reference === $checkout->provider_reference.':capture'
                && (string) $checkout->amount_minor === (string) $intent->amount_minor
                && $this->chargingPostingMatches($intent, $checkout, 'finance_payments', $operation->payment_id, 'payment');
        }
        if ($intent->kind === 'refund') {
            if ($intent->scope === 'subscription') {
                return (int) $operation->invoice_id === (int) $checkout->invoice_id
                    && (int) $operation->subscription_id === (int) $checkout->subscription_id
                    && $operation->currency === $intent->currency && $operation->evidence === 'STRIPE_TEST_CONTRACT'
                    && DB::table('commercial_subscription_receipts')->where('id', $operation->receipt_id)
                        ->where('invoice_id', $checkout->invoice_id)->where('currency', $intent->currency)
                        ->where('evidence', 'STRIPE_TEST_CONTRACT')->exists();
            }

            return $this->chargingPostingMatches($intent, $checkout, 'finance_refunds', $operation->refund_id, 'refund');
        }

        // A receipt for a non-financial operation must agree with its
        // committed checkout state; an imported operation alone cannot
        // release the recovery hold.
        return match ($intent->kind) {
            'cancel' => $checkout->status === 'cancelled',
            'authorize' => in_array($checkout->status, ['authorized', 'action_required', 'failed', 'captured', 'cancelled'], true),
            default => false,
        };
    }

    public function subscriptionCaptureMatches(object $checkout, ?object $operation): bool
    {
        if (! $operation || ! is_string($checkout->provider_reference)
            || preg_match('/^pi_[A-Za-z0-9]+$/D', $checkout->provider_reference) !== 1
            || $operation->provider_operation_reference !== $checkout->provider_reference.':capture'
            || (string) $operation->checkout_id !== (string) $checkout->id
            || $operation->kind !== 'capture'
            || (string) $operation->amount_minor !== (string) $checkout->amount_minor) {
            return false;
        }
        $receipt = DB::table('commercial_subscription_receipts as r')
            ->join('commercial_subscription_invoices as i', 'i.id', '=', 'r.invoice_id')
            ->where('r.id', $operation->receipt_id)->where('r.invoice_id', $checkout->invoice_id)
            ->where('i.subscription_id', $checkout->subscription_id)
            ->where('r.amount_minor', $checkout->amount_minor)->whereColumn('i.total_minor', 'r.amount_minor')
            ->where('r.currency', $checkout->currency)->whereColumn('i.currency', 'r.currency')
            ->where('r.evidence', 'STRIPE_TEST_CONTRACT')
            ->where('r.provider_reference', $operation->provider_operation_reference)
            ->first(['r.created_at']);
        if (! $receipt) {
            return false;
        }
        $entries = DB::table('commercial_subscription_ledger')->where('invoice_id', $checkout->invoice_id)
            ->where('kind', 'payment')->limit(3)->get(['account', 'debit_minor', 'credit_minor', 'created_at'])
            ->keyBy('account');
        $cash = $entries->get('cash:stripe_test_subscription');
        $receivable = $entries->get('subscription_receivable');

        return $entries->count() === 2 && $cash && $receivable
            && (string) $cash->debit_minor === (string) $checkout->amount_minor
            && (string) $cash->credit_minor === '0'
            && (string) $receivable->debit_minor === '0'
            && (string) $receivable->credit_minor === (string) $checkout->amount_minor
            && $cash->created_at >= $receipt->created_at && $receivable->created_at >= $receipt->created_at;
    }

    /** Shared recovery and authenticated provider replay gate; never posts money. */
    public function chargingPostingMatches(object $intent, object $checkout, string $table, mixed $receiptId, string $kind): bool
    {
        $linked = DB::table($table.' as p')->join('finance_journals as j', 'j.id', '=', 'p.journal_id')
            ->where('p.id', $receiptId)->where('p.invoice_id', $checkout->invoice_id)
            ->where('p.amount_minor', $intent->amount_minor)->where('p.evidence', 'SIMULATED')
            ->whereColumn('j.invoice_id', 'p.invoice_id')->whereColumn('j.amount_minor', 'p.amount_minor')
            ->where('j.kind', $kind)->where('j.currency', $intent->currency)->exists();
        if (! $linked) {
            return false;
        }
        $invoice = Invoice::find($checkout->invoice_id);
        if (! $invoice || $invoice->currency !== $intent->currency || $invoice->evidence !== 'SIMULATED') {
            return false;
        }
        try {
            return app(InvoiceReconciliationAudit::class)->inspect($invoice)['status'] === 'reconciled';
        } catch (HttpException $error) {
            // Bad immutable source evidence must not starve unrelated intents.
            if ($error->getStatusCode() !== 409) {
                throw $error;
            }

            return false;
        }
    }

    public function reconcileProvider(int $id): object
    {
        abort_if(app()->environment('production'), 503);
        $intent = DB::table('payment_recovery_intents')->find($id);
        abort_unless($intent, 404);
        if ($intent->status === 'completed') {
            return $intent;
        }
        abort_if($intent->status === 'executing' && $intent->lease_until > now()->toDateTimeString(), 409, 'Payment operation is still executing.');
        if ($intent->scope === 'subscription' && $intent->kind === 'refund') {
            app(SubscriptionCreditService::class)->recoverFromProvider($intent);
        } elseif ($intent->scope === 'subscription') {
            app(SubscriptionGateway::class)->recoverFromProvider($intent);
        } else {
            app(GatewayService::class)->recoverFromProvider($intent);
        }

        return DB::table('payment_recovery_intents')->find($id);
    }

    public function applyCancellation(object $intent, array $evidence): array
    {
        abort_unless(($evidence['status'] ?? null) === 'canceled', 409, 'Provider cancellation is not final.');

        return DB::transaction(function () use ($intent, $evidence) {
            $charging = $intent->scope === 'charging';
            $table = $charging ? 'gateway_checkouts' : 'subscription_gateway_checkouts';
            $checkout = DB::table($table)->where('id', $intent->checkout_id)->lockForUpdate()->first();
            abort_unless($checkout && in_array($checkout->status, ['pending', 'authorized', 'action_required', 'cancelled'], true), 409, 'Captured payments cannot be cancelled.');
            $operations = $charging ? 'gateway_operations' : 'subscription_gateway_operations';
            $key = hash('sha256', 'recovered-cancel:'.$intent->id);
            if (! DB::table($operations)->where('request_key', $key)->exists()) {
                DB::table($operations)->insert(['checkout_id' => $checkout->id, 'kind' => 'cancel', 'request_key' => $key, 'fingerprint' => hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR)), 'amount_minor' => $intent->amount_minor, $charging ? 'provider_reference' : 'provider_operation_reference' => 'recovered-cancel:'.$intent->id, 'created_at' => now()]);
            }
            DB::table($table)->where('id', $checkout->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->resolveEvidence($intent->scope, $checkout->id, 'cancel', ['id' => $evidence['id'], 'amount' => (int) $evidence['amount'], 'currency' => strtoupper($evidence['currency'])]);
            DB::table('audit_events')->insert(['actor_id' => $intent->actor_id, 'action' => 'finance.recovery.cancellation_observed', 'subject' => (string) $intent->id, 'created_at' => now()]);

            return ['accepted' => true, 'provenance' => 'TEST_PROVIDER_GET', 'real_money_moved' => false];
        }, 3);
    }

    private function finish(int $id, string $lease, string $status, ?array $observation): void
    {
        DB::transaction(function () use ($id, $lease, $status, $observation) {
            $changed = DB::table('payment_recovery_intents')->where('id', $id)->where('lease', $lease)->update(['status' => $status, 'lease' => null, 'lease_until' => null, 'updated_at' => now()]);
            if ($changed && $observation) {
                DB::table('payment_recovery_intents')->where('id', $id)->update(['observation' => json_encode($observation, JSON_THROW_ON_ERROR)]);
            }
            if ($changed) {
                $this->event($id, $status);
            }
        });
    }

    private function event(int $id, string $status): void
    {
        DB::table('payment_recovery_events')->insert(['intent_id' => $id, 'status' => $status, 'created_at' => now()]);
    }
}
