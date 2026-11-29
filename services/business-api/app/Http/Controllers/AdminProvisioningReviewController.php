<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Security\AdminTransactionAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Private inventory consistency review; no credentials, commands or live provisioning. */
final class AdminProvisioningReviewController extends Controller
{
    public function show(Request $request, int $station)
    {
        return DB::transaction(function () use ($request, $station) {
            $actor = $request->user();
            abort_unless($actor instanceof User, 403);
            AdminTransactionAuthority::requireCurrent($actor);
            abort_unless($station > 0 && $station <= 9_007_199_254_740_991, 422);
            $record = DB::table('stations')->where('id', $station)->first(['id', 'vendor_id', 'source']);
            abort_unless($record, 404);

            // A site owned by a different company must not count as provisioned.
            $sites = DB::table('vendor_sites as site')
                ->join('vendor_companies as company', 'company.id', '=', 'site.company_id')
                ->where('site.station_id', $station)->where('company.owner_id', $record->vendor_id);
            $siteCount = (clone $sites)->count();
            $chargers = (clone $sites)->join('vendor_chargers as charger', function ($join) {
                $join->on('charger.site_id', '=', 'site.id')->on('charger.company_id', '=', 'company.id');
            });
            $chargerCount = (clone $chargers)->count();
            $connectors = (clone $chargers)->join('vendor_connectors as connector', 'connector.charger_id', '=', 'charger.id');
            $connectorCount = (clone $connectors)->count();
            $validMappings = (clone $connectors)->join('charging_connector_mappings as mapping', 'mapping.connector_id', '=', 'connector.id')
                ->join('charging_evses as evse', 'evse.id', '=', 'mapping.evse_id')
                ->where('mapping.station_id', $station)->whereColumn('evse.charger_id', 'charger.id')->count();
            $stationMappings = DB::table('charging_connector_mappings')->where('station_id', $station)->count();

            abort_unless($validMappings <= $connectorCount && $validMappings <= $stationMappings, 409, 'Provisioning inventory changed; refresh review.');
            $state = match (true) {
                $siteCount !== 1 || $stationMappings !== $validMappings => 'association_review_required',
                $connectorCount === 0 || $chargerCount === 0 || $validMappings !== $connectorCount => 'incomplete',
                default => 'inventory_mapped',
            };

            return response()->json([
                'station_id' => $station,
                'source' => $record->source,
                'state' => $state,
                'owned_site_count' => $siteCount,
                'charger_count' => $chargerCount,
                'connector_count' => $connectorCount,
                'consistent_mapping_count' => $validMappings,
                'unmapped_connector_count' => $connectorCount - $validMappings,
                'inconsistent_station_mapping_count' => $stationMappings - $validMappings,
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
