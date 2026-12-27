<?php

namespace App\Services\Enterprise;

use App\Models\Fleet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class FleetReport
{
    /** Only claims deliberately shared with this fleet are read; never personal session history. */
    public function read(Fleet $fleet, array $filters): array
    {
        $asOf = CarbonImmutable::now('UTC');
        $cutoff = $asOf->format('Y-m-d H:i:s.u');
        $timezone = DB::table('regions')->where('country', $fleet->country)->value('timezone');
        abort_unless(is_string($timezone) && in_array($timezone, timezone_identifiers_list(), true), 409, 'Fleet timezone unavailable.');
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], $timezone);
        $until = CarbonImmutable::createFromFormat('!Y-m-d', $filters['through'], $timezone)->addDay();
        abort_unless($from < $until && $from->diffInDays($until) <= 366, 422, 'Choose at most 366 local dates.');
        $center = $filters['cost_center_id'] ?? null;
        if ($center !== null) {
            abort_unless(DB::table('cost_centers')->where('fleet_id', $fleet->id)->where('id', $center)->exists(), 404);
        }
        $claims = DB::table('corporate_claims as c')
            ->join('corporate_agreements as a', 'a.id', '=', 'c.agreement_id')
            ->join('corporate_claim_decisions as d', 'd.claim_id', '=', 'c.id')
            ->leftJoin('corporate_agreement_acceptances as acceptance', 'acceptance.agreement_id', '=', 'a.id')
            ->leftJoin('finance_invoices as i', 'i.id', '=', 'c.invoice_id')
            ->leftJoin('cost_centers as center', 'center.id', '=', 'c.cost_center_id')
            ->where('a.fleet_id', $fleet->id)->where('d.decision', 'approved')
            ->where('c.created_at', '>=', $from->utc())->where('c.created_at', '<', $until->utc())
            ->where('c.created_at', '<=', $cutoff)->where('d.created_at', '<=', $cutoff)
            ->when($center !== null, fn ($q) => $q->where('c.cost_center_id', $center))
            ->orderBy('c.id')->limit(2501)
            ->get(['c.cost_center_id', 'c.cost_center_code', 'c.cost_center_name', 'c.currency', 'c.minor_units', 'c.amount_minor',
                'center.fleet_id as center_fleet_id', 'c.created_at as claim_created_at', 'd.created_at as decision_created_at',
                'c.driver_id', 'a.currency as agreement_currency', 'a.minor_units as agreement_precision',
                'a.created_at as agreement_created_at', 'a.effective_from as agreement_effective_from',
                'a.expires_at as agreement_expires_at', 'acceptance.created_at as agreement_accepted_at',
                'i.user_id as invoice_driver_id', 'i.country as invoice_country', 'i.currency as invoice_currency',
                'i.minor_units as invoice_precision', 'i.total_minor as invoice_total', 'i.subtotal_minor as invoice_subtotal',
                'i.tax_minor as invoice_tax', 'i.vendor_minor as invoice_vendor', 'i.commission_minor as invoice_commission',
                'i.evidence as invoice_evidence', 'i.created_at as invoice_created_at']);
        abort_if($claims->count() > 2500, 422, 'Report exceeds 2500 claims. Select a shorter period or cost center.');
        $groups = [];
        foreach ($claims as $claim) {
            // Keep historic descriptive snapshots, but reject contradictory
            // fleet ownership or an approval predating its submitted claim.
            // Never silently discard a malformed claim from the report total.
            abort_unless((is_int($claim->center_fleet_id) || is_string($claim->center_fleet_id))
                && (string) $claim->center_fleet_id === (string) $fleet->id
                && $this->sourceClock($claim->claim_created_at) <= $this->sourceClock($claim->decision_created_at),
                409, 'Recorded fleet claim requires source reconciliation.');
            // Reject malformed database values before string/integer conversion.
            abort_unless((is_int($claim->cost_center_id) || is_string($claim->cost_center_id))
                && preg_match('/\A[1-9][0-9]{0,15}\z/', (string) $claim->cost_center_id) === 1
                && (int) $claim->cost_center_id <= 9007199254740991
                && (is_int($claim->minor_units) || is_string($claim->minor_units))
                && preg_match('/\A[0-3]\z/', (string) $claim->minor_units) === 1
                && (is_int($claim->amount_minor) || is_string($claim->amount_minor))
                && preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', (string) $claim->amount_minor) === 1
                && is_string($claim->currency) && preg_match('/\A[A-Z]{3}\z/', $claim->currency) === 1
                && is_string($claim->cost_center_code) && is_string($claim->cost_center_name),
                409, 'Invalid recorded fleet claim source.');
            // Reconcile each approved claim to its original invoice and
            // agreement before grouping. A correct aggregate cannot hide
            // an imported claim with a different driver, amount or currency.
            $this->requireAgreementLineage($claim);
            $this->requireInvoiceLineage($claim, $fleet->country);
            // Historic cost-center snapshots and precision form separate groups.
            $key = json_encode([(int) $claim->cost_center_id, $claim->cost_center_code, $claim->cost_center_name, $claim->currency, (int) $claim->minor_units], JSON_THROW_ON_ERROR);
            $groups[$key] ??= ['cost_center_id' => (int) $claim->cost_center_id, 'code' => $claim->cost_center_code, 'name' => $claim->cost_center_name, 'currency' => $claim->currency, 'minor_units' => (int) $claim->minor_units, 'claims' => 0, 'amount_minor' => '0'];
            $groups[$key]['claims']++;
            $groups[$key]['amount_minor'] = $this->add($groups[$key]['amount_minor'], (string) $claim->amount_minor);
        }

        return ['as_of' => $asOf->toISOString(), 'fleet' => ['id' => $fleet->id, 'name' => $fleet->name, 'country' => $fleet->country],
            'period' => ['from' => $filters['from'], 'through' => $filters['through'], 'timezone' => $timezone, 'from_utc' => $from->utc()->toIso8601String(), 'until_utc_exclusive' => $until->utc()->toIso8601String(), 'cost_center_id' => $center === null ? null : (int) $center],
            'current_inventory' => ['active_members' => DB::table('fleet_members')->where('fleet_id', $fleet->id)->where('status', 'active')->count(), 'invited_members' => DB::table('fleet_members')->where('fleet_id', $fleet->id)->where('status', 'invited')->count(), 'assigned_vehicles' => DB::table('fleet_vehicles')->where('fleet_id', $fleet->id)->count(), 'cost_centers' => DB::table('cost_centers')->where('fleet_id', $fleet->id)->count()],
            'basis' => 'approved_claims_submitted_in_period', 'approved_claims' => $claims->count(), 'groups' => array_values($groups), 'physical_charging_verified' => false];
    }

    /** A historical approval must have been authorized at the time, not merely be attached to an agreement now. */
    private function requireAgreementLineage(object $claim): void
    {
        $dates = [];
        foreach (['agreement_created_at', 'agreement_effective_from', 'agreement_expires_at', 'agreement_accepted_at', 'claim_created_at', 'decision_created_at'] as $field) {
            $dates[$field] = in_array($field, ['agreement_effective_from', 'agreement_expires_at'], true)
                ? $this->termClock($claim->{$field})
                : $this->sourceClock($claim->{$field});
        }

        abort_unless($dates['agreement_created_at'] <= $dates['agreement_accepted_at']
            && $dates['agreement_accepted_at'] <= $dates['claim_created_at']
            && $dates['agreement_effective_from'] <= $dates['claim_created_at']
            && $dates['claim_created_at'] <= $dates['decision_created_at']
            && $dates['decision_created_at'] < $dates['agreement_expires_at'],
            409, 'Fleet claim or approval was outside accepted corporate terms.');
    }

    /**
     * Historical agreement terms preserve the original ISO-8601 request on
     * SQLite; PostgreSQL may return a normalized SQL timestamp instead.
     * Normalize only explicit, valid instants before comparing them to
     * UTC acceptance/claim/approval events. Never parse relative text.
     */
    private function termClock(mixed $value): string
    {
        if (is_string($value) && preg_match('/\A([0-9]{4}-[0-9]{2}-[0-9]{2})T([0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?)(Z|[+-](?:0[0-9]|1[0-4]):[0-5][0-9])\z/', $value, $parts)) {
            $clock = $this->sourceClock($parts[1].' '.$parts[2]);
            $offset = $parts[3] === 'Z' ? '+00:00' : $parts[3];
            abort_unless(substr($offset, 1, 2) !== '14' || substr($offset, 4, 2) === '00',
                409, 'Fleet agreement timezone offset requires reconciliation.');
            $instant = CarbonImmutable::createFromFormat('!Y-m-d H:i:s.uP', $clock.$offset);
            abort_unless($instant instanceof CarbonImmutable, 409, 'Fleet agreement evidence requires reconciliation.');

            return $instant->utc()->format('Y-m-d H:i:s.u');
        }

        return $this->sourceClock($value);
    }

    /** Exact database UTC clock; never accept relative or normalized invalid dates. */
    private function sourceClock(mixed $value): string
    {
        abort_unless(is_string($value)
            && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]{1,6}))?\z/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59,
            409, 'Fleet agreement evidence requires reconciliation.');

        return substr($value, 0, 19).'.'.str_pad($parts[7] ?? '', 6, '0');
    }

    private function requireInvoiceLineage(object $claim, string $country): void
    {
        $decimal = static function (mixed $value): string {
            abort_unless((is_int($value) || is_string($value))
                && preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', (string) $value) === 1,
                409, 'Fleet invoice source requires reconciliation.');

            return (string) $value;
        };
        abort_unless($decimal($claim->driver_id) !== '0'
            && $decimal($claim->driver_id) === $decimal($claim->invoice_driver_id)
            && $claim->invoice_country === $country && $claim->invoice_evidence === 'SIMULATED'
            && $claim->currency === $claim->invoice_currency && $claim->currency === $claim->agreement_currency
            && $decimal($claim->minor_units) === $decimal($claim->invoice_precision)
            && $decimal($claim->minor_units) === $decimal($claim->agreement_precision)
            && $decimal($claim->amount_minor) === $decimal($claim->invoice_total)
            && $this->add($decimal($claim->invoice_subtotal), $decimal($claim->invoice_tax)) === $decimal($claim->invoice_total)
            && $this->add($decimal($claim->invoice_vendor), $decimal($claim->invoice_commission)) === $decimal($claim->invoice_subtotal)
            && $this->sourceClock($claim->invoice_created_at) <= $this->sourceClock($claim->claim_created_at),
            409, 'Recorded fleet claim does not match original invoice.');
    }

    private function add(string $left, string $right): string
    {
        abort_unless(preg_match('/^\d+$/D', $left) && preg_match('/^\d+$/D', $right), 409, 'Invalid recorded claim amount.');
        $a = strrev($left);
        $b = strrev($right);
        $carry = 0;
        $out = '';
        for ($i = 0; $i < max(strlen($a), strlen($b)); $i++) {
            $sum = (int) ($a[$i] ?? '0') + (int) ($b[$i] ?? '0') + $carry;
            $out .= (string) ($sum % 10);
            $carry = intdiv($sum, 10);
        }
        if ($carry) {
            $out .= (string) $carry;
        }

        return ltrim(strrev($out), '0') ?: '0';
    }
}
