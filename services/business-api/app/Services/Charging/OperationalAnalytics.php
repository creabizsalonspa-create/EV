<?php

namespace App\Services\Charging;

use App\Models\VendorOps\VendorCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only canonical simulator facts. Missing telemetry is unknown, never uptime. */
class OperationalAnalytics
{
    public const MAX = 9007199254740991;

    private function add(int $a, int $b): int
    {
        abort_unless($b >= 0 && $a <= self::MAX - $b, 409, 'Report exceeds exact numeric bounds.');

        return $a + $b;
    }

    private function sourceInteger(mixed $value): int
    {
        // Raw query results must not silently truncate damaged source meters
        // or sequences (SQLite permits REAL values in integer-affinity columns).
        abort_unless(is_int($value) || (is_string($value)
            && preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/', $value) === 1), 409, 'Invalid accepted meter source.');
        $number = filter_var($value, FILTER_VALIDATE_INT);
        abort_unless($number !== false && $number >= 0 && $number <= self::MAX, 409, 'Invalid accepted meter source.');

        return $number;
    }

    private function seconds(mixed $value): int
    {
        return CarbonImmutable::parse($value)->getTimestamp();
    }

    public function report(VendorCompany $company, array $filters, bool $financial = false): array
    {
        $asOf = CarbonImmutable::now('UTC');
        $from = CarbonImmutable::parse($filters['from'] ?? $asOf->subDays(6)->toDateString(), 'UTC')->startOfDay();
        $until = CarbonImmutable::parse($filters['to'] ?? $asOf->toDateString(), 'UTC')->startOfDay()->addDay();
        abort_unless($from->lt($until) && $until->lte($asOf->addDay()->startOfDay()) && $from->diffInDays($until) <= 31, 422, 'Select one to31UTC days ending today or earlier.');
        $exclusiveEnd = $until;
        $until = $until->min($asOf);
        $a = $from->getTimestamp();
        $z = $until->getTimestamp();
        abort_unless($a < $z, 422);
        $sites = DB::table('vendor_sites as v')->join('stations as s', 's.id', '=', 'v.station_id')->where('v.company_id', $company->id)->where('s.vendor_id', $company->owner_id)
            ->when(isset($filters['site_id']), fn ($q) => $q->where('v.id', $filters['site_id']))->select('v.id', 'v.name', 'v.station_id', 's.source as station_source')->limit(501)->get();
        abort_if($sites->count() > 500, 409, 'Narrow the site filter.');
        if (isset($filters['site_id'])) {
            abort_unless($sites->count() === 1, 404);
        }
        $bindings = DB::table('csms_bindings as b')->join('vendor_chargers as c', 'c.id', '=', 'b.vendor_charger_id')->where('c.company_id', $company->id)->whereIn('c.site_id', $sites->pluck('id'))->where('c.source', 'simulator')->whereColumn('c.ocpp_protocol', 'b.protocol')->select('b.*', 'c.site_id')->limit(501)->get();
        abort_if($bindings->count() > 500, 409, 'Narrow the site filter.');
        $siteByStation = $sites->keyBy('station_id');
        $bindings = $bindings->filter(fn ($b) => isset($siteByStation[$b->station_id]) && $siteByStation[$b->station_id]->station_source === 'simulator' && $siteByStation[$b->station_id]->id === $b->site_id && in_array($b->protocol, ['1.6', '2.0.1'], true));
        $evses = DB::table('charging_evses')->whereIn('binding_id', $bindings->pluck('id'))->whereIn('charger_id', $bindings->pluck('vendor_charger_id'))->limit(501)->get();
        abort_if($evses->count() > 500, 409, 'Narrow the site filter.');
        $bindingOwners = $bindings->keyBy('id');
        $evses = $evses->filter(fn ($e) => $e->charger_id === $bindingOwners[$e->binding_id]->vendor_charger_id);
        $maps = DB::table('charging_connector_mappings')->whereIn('evse_id', $evses->pluck('id'))->limit(1001)->get();
        abort_if($maps->count() > 1000, 409, 'Narrow the site filter.');
        $byBinding = $bindings->keyBy('id');
        $byEvse = $evses->keyBy('id');
        $byMap = $maps->keyBy('id');
        $rows = [];
        foreach ($sites as $s) {
            $rows[$s->id] = ['site_id' => $s->id, 'name' => $s->name, 'mapped_evses' => 0, 'mapped_connectors' => 0, 'source_started' => 0, 'source_completed' => 0, 'pending_source' => 0, 'excluded_sessions' => 0, 'completed_energy_wh' => 0, 'observed_busy_seconds' => 0, 'possible_evse_seconds' => 0, 'status_known_seconds' => 0, 'status_unknown_seconds' => 0, 'reported_fault_seconds' => 0, 'possible_connector_seconds' => 0, 'maximum_session_interval_average_w' => 0];
        }
        foreach ($evses as $evse) {
            $site = $byBinding[$evse->binding_id]->site_id;
            $rows[$site]['mapped_evses']++;
            $rows[$site]['possible_evse_seconds'] += $z - $a;
        }
        $links = DB::table('csms_session_links as l')->join('charging_sessions as s', 's.id', '=', 'l.charging_session_id')->join('reservations as r', 'r.id', '=', 's.reservation_id')->whereIn('l.binding_id', $bindings->pluck('id'))->where('l.created_at', '<=', $asOf)->whereNull('l.closed_without_dispatch_at')
            ->where(fn ($q) => $q->whereNull('l.ended_at')->orWhere('l.ended_at', '>=', $from))->select('l.*', 's.energy_wh', 's.status as session_status', 'r.station_id as reservation_station', 'r.connector_mapping_id as reservation_mapping', 'r.charging_evse_id as reservation_evse', 's.charging_evse_id as session_evse')->limit(10001)->get();
        abort_if($links->count() > 10000, 409, 'Narrow the report period/site.');
        $events = DB::table('csms_inbox_events')->whereIn('link_id', $links->pluck('id'))->where('outcome', 'applied')->where('created_at', '<=', $asOf)->where('occurred_at', '<=', $asOf)->where(fn ($q) => $q->whereIn('type', ['started', 'ended'])->orWhereBetween('occurred_at', [$from, $until]))->orderBy('sequence')->limit(20001)->get();
        abort_if($events->count() > 20000, 409, 'Narrow the report period/site.');
        $byLink = $events->groupBy('link_id');
        $intervals = [];
        $demand = [];
        $validCompleted = [];
        foreach ($links as $l) {
            $b = $byBinding[$l->binding_id];
            $site = $b->site_id;
            $map = $l->connector_mapping_id ? ($byMap[$l->connector_mapping_id] ?? null) : null;
            $evse = $map ? ($byEvse[$map->evse_id] ?? null) : null;
            // Admission pins the reservation mapping and EVSE into both
            // the charging session and its source link. Matching only the
            // station permits a contradictory same-station target to count.
            if (! $map || ! $evse || $l->reservation_mapping !== $map->id || $l->reservation_evse !== $evse->id || $l->session_evse !== $evse->id || $evse->binding_id !== $b->id || $map->station_id !== $b->station_id || $l->reservation_station !== $b->station_id || $l->identifier !== $b->identifier || $l->protocol !== $b->protocol) {
                $rows[$site]['excluded_sessions']++;

                continue;
            }
            $source = $byLink[$l->id] ?? collect();
            $start = $source->first(fn ($e) => $e->type === 'started' && $e->sequence === 0);
            if (! $start || ! $l->started_at || ! $l->transaction_id || $this->seconds($start->occurred_at) !== $this->seconds($l->started_at) || $start->meter_wh !== $l->meter_start_wh) {
                $rows[$site]['pending_source']++;

                continue;
            }
            $startAt = $this->seconds($l->started_at);
            if ($startAt >= $z) {
                continue;
            }
            if ($startAt >= $a) {
                $rows[$site]['source_started']++;
            }
            $end = $source->first(fn ($e) => $e->type === 'ended' && $e->sequence === $l->last_sequence);
            $completed = $l->ended_at && $end
                && $this->seconds($end->occurred_at) === $this->seconds($l->ended_at)
                && CarbonImmutable::parse($end->occurred_at)->gte(CarbonImmutable::parse($start->occurred_at))
                && $l->session_status === 'stopped'
                && $end->meter_wh === $l->last_meter_wh
                && $l->last_meter_wh >= $l->meter_start_wh
                && $l->energy_wh === $l->last_meter_wh - $l->meter_start_wh;
            if ($l->ended_at && ! $completed) {
                $rows[$site]['excluded_sessions']++;

                continue;
            }
            $last = $source->last();
            $endAt = $completed ? $this->seconds($l->ended_at) : min($last ? $this->seconds($last->occurred_at) : $startAt, $startAt + 86400 * 31);
            if ($endAt > $startAt) {
                $intervals[$site][$evse->id][] = [max($a, $startAt), min($z, $endAt)];
            }
            if ($completed && $endAt >= $a && $endAt < $z) {
                $rows[$site]['source_completed']++;
                $rows[$site]['completed_energy_wh'] = $this->add($rows[$site]['completed_energy_wh'], (int) $l->energy_wh);
                $validCompleted[] = $l->charging_session_id;
            }
            $previous = null;
            foreach ($source as $e) {
                $time = $this->seconds($e->occurred_at);
                $sequence = $this->sourceInteger($e->sequence);
                $meter = $this->sourceInteger($e->meter_wh);
                // A filtered or missing source sequence cannot establish a
                // consecutive accepted meter interval. Do not bridge the gap.
                if ($previous && $sequence === $previous[2] + 1 && $previous[0] >= $a && $time <= $z && $time > $previous[0] && $meter >= $previous[1]) {
                    $delta = $meter - $previous[1];
                    $duration = $time - $previous[0];
                    // Divide before scaling: a valid cumulative meter delta can
                    // overflow PHP's integer range when multiplied by 3600.
                    $whole = intdiv($delta, $duration);
                    $fraction = intdiv(($delta % $duration) * 3600, $duration);
                    abort_unless($whole <= intdiv(self::MAX - $fraction, 3600), 409, 'Report exceeds exact numeric bounds.');
                    $watts = $whole * 3600 + $fraction;
                    $demand[$site][] = [$previous[0], $time, $evse->id, $watts];
                    $rows[$site]['maximum_session_interval_average_w'] = max($rows[$site]['maximum_session_interval_average_w'], $watts);
                }
                $previous = [$time, $meter, $sequence];
            }
        }
        foreach ($intervals as $site => $groups) {
            foreach ($groups as $spans) {
                usort($spans, fn ($x, $y) => $x[0] <=> $y[0]);
                $end = 0;
                foreach ($spans as [$s,$e]) {
                    if ($e > max($s, $end)) {
                        $rows[$site]['observed_busy_seconds'] += $e - max($s, $end);
                    } $end = max($end, $e);
                }
            }
        }
        $observations = DB::table('charging_status_observations')->whereIn('binding_id', $bindings->pluck('id'))->where('occurred_at', '>=', $from->subSeconds(300))->where('occurred_at', '<=', $until)->where('created_at', '<=', $asOf)->orderBy('occurred_at')->orderBy('source_event_id')->limit(20001)->get();
        abort_if($observations->count() > 20000, 409, 'Narrow the report period/site.');
        $components = [];
        $generations = [];
        foreach ($byBinding as $binding) {
            $generations[$binding->id] = FaultMonitor::generation($binding);
        }
        $unavailableBySite = [];
        foreach ($maps as $m) {
            $evse = $byEvse[$m->evse_id];
            $b = $byBinding[$evse->binding_id];
            if ($m->source_connector_number === null || $m->station_id !== $b->station_id) {
                continue;
            }
            $key = $b->id.':'.$evse->source_evse_number.':'.$m->source_connector_number;
            abort_if(isset($components[$key]), 409, 'Ambiguous source connector mapping.');
            $components[$key] = ['site' => $b->site_id, 'generation' => $generations[$b->id], 'protocol' => $b->protocol, 'events' => []];
            $rows[$b->site_id]['mapped_connectors']++;
            $rows[$b->site_id]['possible_connector_seconds'] += $z - $a;
        }
        $lastSourceId = [];
        $conflictingGenerations = [];
        foreach ($observations as $o) {
            $generation = $generations[$o->binding_id] ?? null;
            if ($generation === null || ! is_string($o->source_generation)
                || ! hash_equals($generation, $o->source_generation)) {
                continue;
            }
            // Source progression belongs to the binding, not merely the subset
            // of its connector observations that are currently mapped.
            if (! SourceStatusDurations::followsSourceEvent($o->source_event_id, $lastSourceId[$generation] ?? 0)) {
                $conflictingGenerations[$generation] = true;

                continue;
            }
            $lastSourceId[$generation] = (int) $o->source_event_id;
            $key = $o->binding_id.':'.$o->evse_number.':'.$o->connector_number;
            if (isset($components[$key])) {
                $components[$key]['events'][] = $o;
            }
        }
        foreach ($components as $component) {
            // Conflicting source chronology leaves the mapped exposure unknown.
            if (isset($conflictingGenerations[$component['generation']])) {
                continue;
            }
            $timeline = [];
            foreach ($component['events'] as $e) {
                $instant = CarbonImmutable::parse($e->occurred_at, 'UTC');
                $t = $instant->getTimestamp();
                $prior = $timeline[$t] ?? null;
                $observation = SourceStatusDurations::mergeObservation(
                    $prior, $component['protocol'], $e->status, $e->error_code
                );
                // Report only full seconds supported by source evidence. A
                // fractional observation cannot prove the earlier portion of
                // its first second, while an observation retained from before
                // the report window can support the whole window boundary.
                $observation['whole_second_start'] = $prior['whole_second_start']
                    ?? ($t + ((int) $instant->format('u') > 0 ? 1 : 0));
                $timeline[$t] = $observation;
            }
            $times = array_keys($timeline);
            $known = 0;
            $fault = 0;
            $unavailable = 0;
            foreach ($times as $i => $t) {
                $e = $timeline[$t];
                $seconds = max(0, min($z, $t + 300, $times[$i + 1] ?? $z) - max($a, $e['whole_second_start']));
                if ($e['ambiguous'] || $e['status'] === null) {
                    continue;
                } $known += $seconds;
                if ($e['status'] === 'Faulted') {
                    $fault += $seconds;
                } elseif ($e['status'] === 'Unavailable') {
                    $unavailable += $seconds;
                }
            }
            $site = $component['site'];
            $rows[$site]['status_known_seconds'] += $known;
            $rows[$site]['reported_fault_seconds'] += $fault;
            $unavailableBySite[$site] = ($unavailableBySite[$site] ?? 0) + $unavailable;
        }
        foreach ($rows as &$row) {
            $row += app(ObservedSiteDemand::class)->project($demand[$row['site_id']] ?? []);
            $row['status_unknown_seconds'] = $row['possible_connector_seconds'] - $row['status_known_seconds'];
            $row['reported_non_fault_unavailable_seconds'] = $unavailableBySite[$row['site_id']] ?? 0;
            // These are disjoint source-status buckets, not physical uptime.
            $row['reported_downtime_seconds'] = $row['reported_fault_seconds'] + $row['reported_non_fault_unavailable_seconds'];
            abort_unless($row['reported_downtime_seconds'] <= $row['status_known_seconds'], 409, 'Inconsistent source coverage.');
            $row['other_known_status_seconds'] = $row['status_known_seconds'] - $row['reported_downtime_seconds'];
        }unset($row);
        // Canonical invoice facts stay separate by currency, precision and provenance.
        $money = [];
        foreach (($financial ? DB::table('finance_invoices')->whereIn('charging_session_id', $validCompleted)->where('vendor_id', $company->owner_id)->where('created_at', '<=', $asOf)->get(['currency', 'minor_units', 'evidence', 'total_minor', 'vendor_minor']) : collect()) as $i) {
            $key = $i->currency.':'.$i->minor_units.':'.$i->evidence;
            $money[$key] ??= ['currency' => $i->currency, 'minor_units' => $i->minor_units, 'evidence' => $i->evidence, 'invoices' => 0, 'invoiced_minor' => 0, 'vendor_allocated_minor' => 0];
            $money[$key]['invoices']++;
            $money[$key]['invoiced_minor'] = $this->add($money[$key]['invoiced_minor'], (int) $i->total_minor);
            $money[$key]['vendor_allocated_minor'] = $this->add($money[$key]['vendor_allocated_minor'], (int) $i->vendor_minor);
        }

        // Current public feedback only. The window applies to the current content
        // revision, not historical approval state or the charging-session date.
        $feedback = DB::table('charging_reviews as r')
            ->join('charging_review_events as e', fn ($j) => $j->on('e.review_id', '=', 'r.id')->on('e.revision', '=', 'r.revision'))
            ->where('r.vendor_id', $company->owner_id)->whereIn('r.station_id', $sites->where('station_source', 'simulator')->pluck('station_id'))
            ->where('r.state', 'published')->whereIn('r.evidence', ['SIMULATED_SOURCE_OBSERVED', 'SIMULATED_APP_ONLY'])
            ->whereIn('e.action', ['create', 'revise'])->where('e.created_at', '>=', $from)->where('e.created_at', '<', $exclusiveEnd)->where('e.created_at', '<=', $asOf)
            ->select('r.station_id', 'r.evidence')->selectRaw('COUNT(*) as ratings, SUM(e.rating) as rating_sum')->groupBy('r.station_id', 'r.evidence')->get()
            ->map(function ($g) use ($siteByStation) {
                $ratings = $this->add(0, (int) $g->ratings);
                $sum = $this->add(0, (int) $g->rating_sum);
                abort_unless($sum >= $ratings && $sum <= $ratings * 5, 409, 'Invalid feedback aggregate.');

                return ['site_id' => $siteByStation[$g->station_id]->id, 'evidence' => $g->evidence, 'ratings' => $ratings, 'rating_sum' => $sum];
            })->all();

        return ['company_id' => $company->id, 'from' => $from->toDateString(), 'to' => CarbonImmutable::parse($filters['to'] ?? $asOf->toDateString(), 'UTC')->toDateString(), 'as_of' => $asOf->toISOString(), 'until' => $until->toISOString(), 'window_seconds' => $z - $a, 'status_freshness_seconds' => 300, 'sites' => array_values($rows), 'invoice_facts' => array_values($money), 'feedback_groups' => $feedback, 'feedback_scope' => 'currently_published_revisions_created_in_window', 'feedback_physical_charging_verified' => false, 'evidence' => 'SIMULATED_SOURCE', 'physical_uptime_verified' => false, 'billing_authority' => false, 'demand_scope' => 'sum_of_floored_accepted_session_interval_averages_within_window_excluding_same_evse_overlaps', 'physical_site_demand_verified' => false];
    }

    public function csv(array $report): string
    {
        $f = fopen('php://temp', 'w+');
        $safe = fn ($v) => is_string($v) && preg_match('/^[\s\x00-\x1f]*[=+@-]/u', $v) ? "'".$v : $v;
        fputcsv($f, ['SIMULATED_SOURCE', 'from_utc', $report['from'], 'to_utc', $report['to'], 'as_of', $report['as_of']], ',', '"', '');
        fputcsv($f, ['PARTIAL_INTERVAL_AVERAGES_NOT_GRID_PEAK', 'same_evse_overlaps_excluded', 'blank_demand_is_unknown'], ',', '"', '');
        if ($report['sites']) {
            fputcsv($f, array_keys($report['sites'][0]), ',', '"', '');
            foreach ($report['sites'] as $row) {
                fputcsv($f, array_map($safe, array_values($row)), ',', '"', '');
            }
        }
        fputcsv($f, ['CURRENT_PUBLIC_SIMULATOR_FEEDBACK_NOT_PHYSICAL_VERIFICATION'], ',', '"', '');
        if ($report['feedback_groups']) {
            fputcsv($f, array_keys($report['feedback_groups'][0]), ',', '"', '');
            foreach ($report['feedback_groups'] as $row) {
                fputcsv($f, array_values($row), ',', '"', '');
            }
        }
        fputcsv($f, ['INVOICES_NOT_CASH_OR_SETTLEMENT'], ',', '"', '');
        if ($report['invoice_facts']) {
            fputcsv($f, array_keys($report['invoice_facts'][0]), ',', '"', '');
            foreach ($report['invoice_facts'] as $row) {
                fputcsv($f, array_map($safe, array_values($row)), ',', '"', '');
            }
        }
        rewind($f);
        $text = stream_get_contents($f);
        fclose($f);

        return $text;
    }
}
