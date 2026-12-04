<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Security\AdminTransactionAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Private inventory consistency review; no credentials, commands or live provisioning. */
final class AdminProvisioningReviewController extends Controller
{
    public function show(Request $request, string $station)
    {
        // The route accepts only canonical positive decimal IDs.
        $station = (int) $station;

        return DB::transaction(function () use ($request, $station) {
            $actor = $request->user();
            abort_unless($actor instanceof User, 403);
            AdminTransactionAuthority::requireCurrent($actor);
            abort_unless($station > 0 && $station <= 9_007_199_254_740_991, 422);
            // Correlated aggregate subqueries share one database statement and
            // snapshot. A mixed set of old/new ownership counts must not imply
            // that the inventory is consistently mapped.
            $allSites = DB::table('vendor_sites as site')->whereColumn('site.station_id', 'station.id');
            $sites = (clone $allSites)
                ->join('vendor_companies as company', 'company.id', '=', 'site.company_id')
                ->whereColumn('company.owner_id', 'station.vendor_id')
                ->whereColumn('company.country', 'station.country')
                ->whereColumn('site.country', 'station.country');
            $allChargers = (clone $allSites)->join('vendor_chargers as charger', 'charger.site_id', '=', 'site.id');
            $chargers = (clone $sites)->join('vendor_chargers as charger', function ($join) {
                $join->on('charger.site_id', '=', 'site.id')->on('charger.company_id', '=', 'company.id');
            });
            $connectors = (clone $chargers)->join('vendor_connectors as connector', 'connector.charger_id', '=', 'charger.id');
            $validMappings = (clone $connectors)->join('charging_connector_mappings as mapping', 'mapping.connector_id', '=', 'connector.id')
                ->join('charging_evses as evse', 'evse.id', '=', 'mapping.evse_id')
                ->whereColumn('mapping.station_id', 'station.id')->whereColumn('evse.charger_id', 'charger.id');
            $stationMappings = DB::table('charging_connector_mappings as station_mapping')->whereColumn('station_mapping.station_id', 'station.id');
            // Inspect the inverse association too: an owned connector mapped
            // to a different station must not look merely unconfigured.
            $foreignStationMappings = (clone $connectors)
                ->join('charging_connector_mappings as outbound_mapping', 'outbound_mapping.connector_id', '=', 'connector.id')
                ->whereColumn('outbound_mapping.station_id', '<>', 'station.id');

            $record = DB::table('stations as station')->where('station.id', $station)
                ->select(['station.id', 'station.source'])
                ->selectSub($allSites->selectRaw('COUNT(*)'), 'all_sites')
                ->selectSub($sites->selectRaw('COUNT(*)'), 'owned_sites')
                ->selectSub($allChargers->selectRaw('COUNT(*)'), 'all_chargers')
                ->selectSub($chargers->selectRaw('COUNT(*)'), 'owned_chargers')
                ->selectSub($connectors->selectRaw('COUNT(*)'), 'owned_connectors')
                ->selectSub($validMappings->selectRaw('COUNT(*)'), 'valid_mappings')
                ->selectSub($stationMappings->selectRaw('COUNT(*)'), 'station_mappings')
                ->selectSub($foreignStationMappings->selectRaw('COUNT(*)'), 'foreign_station_mappings')->first();
            abort_unless($record, 404);

            $siteCount = (int) $record->owned_sites;
            $chargerCount = (int) $record->owned_chargers;
            $connectorCount = (int) $record->owned_connectors;
            $validMappings = (int) $record->valid_mappings;
            $stationMappings = (int) $record->station_mappings;
            $foreignStationMappings = (int) $record->foreign_station_mappings;
            $foreignSites = (int) $record->all_sites - $siteCount;
            $foreignChargers = (int) $record->all_chargers - $chargerCount;
            abort_unless($validMappings <= $connectorCount && $validMappings <= $stationMappings
                && $foreignSites >= 0 && $foreignChargers >= 0, 409, 'Provisioning inventory is inconsistent; refresh review.');
            $state = match (true) {
                $siteCount !== 1 || $foreignSites !== 0 || $foreignChargers !== 0 || $stationMappings !== $validMappings || $foreignStationMappings !== 0 => 'association_review_required',
                $connectorCount === 0 || $chargerCount === 0 || $validMappings !== $connectorCount => 'incomplete',
                default => 'inventory_mapped',
            };

            return response()->json([
                'station_id' => $station,
                'source' => $record->source,
                'state' => $state,
                'owned_site_count' => $siteCount,
                'inconsistent_site_count' => $foreignSites,
                'inconsistent_charger_count' => $foreignChargers,
                'charger_count' => $chargerCount,
                'connector_count' => $connectorCount,
                'consistent_mapping_count' => $validMappings,
                'unmapped_connector_count' => $connectorCount - $validMappings,
                'inconsistent_station_mapping_count' => $stationMappings - $validMappings,
                'foreign_station_mapping_count' => $foreignStationMappings,
                'as_of' => now('UTC')->toISOString(),
                'evidence' => 'LOCAL_INVENTORY_ASSOCIATIONS_ONLY',
                'physical_connectivity_verified' => false,
                'production_provisioning_verified' => false,
                'commands_sent' => false,
                'external_requests_sent' => false,
            ])->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
