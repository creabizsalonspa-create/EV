<?php

namespace App\Http\Controllers;

use App\Models\OcpiProvider;
use App\Models\OcpiRecord;
use App\Models\Station;
use App\Models\User;
use App\Services\Charging\ConnectorFreshness;
use App\Services\Discovery\CatalogTextFilters;
use App\Services\Discovery\DiscoveryViewport;
use App\Services\Discovery\PartnerCatalogAge;
use App\Services\Discovery\PartnerCatalogText;
use App\Services\Discovery\PublicPartnerLocation;
use App\Services\Discovery\SourceReportFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Private, bounded inventory overview. A map pin never grants charger authority. */
final class AdminOperationsMapController extends Controller
{
    public function index(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $snapshot = $request->user();
            $actor = User::whereKey($snapshot->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->role === 'admin' && $actor->account_status === 'active', 403);
            abort_unless($actor->role === $snapshot->role && (int) $actor->auth_epoch === (int) $snapshot->auth_epoch
                && hash_equals((string) $actor->password, (string) $snapshot->password), 409, 'Account credentials changed; authenticate again.');
            $v = $request->validate([
                'q' => 'nullable|string|max:80', 'country' => ['nullable', 'regex:/^[A-Z]{2,3}$/D'],
                'source_scope' => 'nullable|in:platform,partner',
                'company_id' => 'nullable|integer|between:1,9007199254740991',
                'recent_source_status' => 'nullable|in:'.implode(',', ConnectorFreshness::STATUSES),
                'south' => 'required_with:north,west,east|numeric|between:-90,90',
                'north' => 'required_with:south,west,east|numeric|between:-90,90|gte:south',
                'west' => 'required_with:south,north,east|numeric|between:-180,180',
                'east' => 'required_with:south,north,west|numeric|between:-180,180',
                'page' => 'nullable|integer|between:1,100000',
            ]);
            $partner = ($v['source_scope'] ?? 'platform') === 'partner';
            if (isset($v['country']) && strlen($v['country']) !== ($partner ? 3 : 2)) {
                throw ValidationException::withMessages(['country' => 'Use the selected source country code format.']);
            }
            if ($partner) {
                if (isset($v['company_id']) || isset($v['recent_source_status'])) {
                    throw ValidationException::withMessages(['source_scope' => 'Company and simulator status filters apply only to platform inventory.']);
                }

                return $this->partnerPage($v, $actor);
            }
            $query = Station::query()->leftJoin('vendor_sites as site', 'site.station_id', '=', 'stations.id')
                ->leftJoin('vendor_companies as company', fn ($join) => $join->on('company.id', '=', 'site.company_id')->on('company.owner_id', '=', 'stations.vendor_id'))
                ->whereBetween('stations.latitude', [-90, 90])->whereBetween('stations.longitude', [-180, 180]);
            app(CatalogTextFilters::class)->apply($query, $v);
            if (! empty($v['country'])) {
                $query->where('stations.country', $v['country']);
            }
            if (! empty($v['company_id'])) {
                $query->where('company.id', $v['company_id']);
            }
            if (isset($v['south'])) {
                $query->whereBetween('stations.latitude', [$v['south'], $v['north']]);
                if ($v['west'] <= $v['east']) {
                    $query->whereBetween('stations.longitude', [$v['west'], $v['east']]);
                } else {
                    $query->where(fn ($q) => $q->where('stations.longitude', '>=', $v['west'])->orWhere('stations.longitude', '<=', $v['east']));
                }
            }
            app(SourceReportFilter::class)->apply($query, $v);
            $page = $query->select(['stations.id', 'stations.name', 'stations.country', 'stations.timezone', 'stations.latitude', 'stations.longitude', 'stations.source',
                'company.id as company_id', 'company.legal_name as company_name', 'company.status as company_status'])
                ->selectRaw('(SELECT COUNT(*) FROM vendor_chargers AS charger WHERE charger.site_id = site.id AND charger.company_id = company.id) AS charger_count')
                ->selectRaw('(SELECT COUNT(*) FROM charging_connector_mappings AS mapping WHERE mapping.station_id = stations.id) AS mapped_connector_count')
                ->orderByDesc('stations.id')->paginate(25)->through(fn ($row) => [
                    'id' => $row->id, 'name' => $row->name, 'country' => $row->country, 'timezone' => $row->timezone,
                    'latitude' => (float) $row->latitude, 'longitude' => (float) $row->longitude, 'source' => $row->source,
                    'company' => $row->company_id === null ? null : ['id' => (int) $row->company_id, 'name' => $row->company_name, 'review_status' => $row->company_status],
                    'charger_count' => (int) $row->charger_count, 'mapped_connector_count' => (int) $row->mapped_connector_count,
                    'availability' => 'unknown', 'physical_availability_verified' => false, 'remote_control' => false,
                ])->toArray();

            // This cross-company, private map is a deliberate Admin review.
            // Keep only its bounded scope in audit, never coordinates,
            // search text, vendor names, map contents or credentials.
            $scope = isset($v['company_id']) ? 'company:'.$v['company_id']
                : (isset($v['country']) ? 'country:'.$v['country'] : 'all');
            DB::table('audit_events')->insert([
                'actor_id' => $actor->id,
                'action' => 'admin.private_list.operations_map_viewed',
                'subject' => $scope,
                'created_at' => now(),
            ]);

            return response()->json($page + ['as_of' => now()->toISOString(), 'coordinate_scope' => 'valid_coordinates_only',
                'recent_source_status' => $v['recent_source_status'] ?? null, 'source_max_age_seconds' => 300,
                'scope' => 'platform_inventory_all_companies', 'charging_authority_granted' => false, 'payment_authority_granted' => false])
                ->header('Cache-Control', 'private, no-store');
        });
    }

    /** Separate published partner layer; never counts a partner pin as an owned charger. */
    private function partnerPage(array $v, User $actor)
    {
        $query = OcpiRecord::query()->where('module', 'locations')->where('normalized->publish', true)
            ->whereIn('ocpi_provider_id', OcpiProvider::publiclyDiscoverable()->select('id'));
        $geo = app(DiscoveryViewport::class);
        if (isset($v['south'])) {
            if ((float) $v['south'] >= (float) $v['north'] || (float) $v['west'] === (float) $v['east']) {
                throw ValidationException::withMessages(['north' => 'Nondegenerate viewport bounds are required.']);
            }
            $geo->apply(Station::query(), $query, $v);
        }
        [$latitude, $longitude] = $geo->partnerCoordinates();
        $query->whereRaw("$latitude BETWEEN -90 AND 90")->whereRaw("$longitude BETWEEN -180 AND 180");
        if (isset($v['country'])) {
            $query->where('normalized->country', $v['country']);
        }
        if (trim($v['q'] ?? '') !== '') {
            $driver = DB::connection()->getDriverName();
            $operator = $driver === 'pgsql' ? 'ILIKE' : 'LIKE';
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($v['q'])).'%';
            $query->where(function ($match) use ($operator, $pattern) {
                foreach (['name', 'address', 'city'] as $field) {
                    $column = PartnerCatalogText::field($field);
                    $match->orWhereRaw("$column $operator ? ESCAPE '!'", [$pattern]);
                }
                $match->orWhereIn('ocpi_provider_id', OcpiProvider::publiclyDiscoverable()
                    ->whereRaw("name $operator ? ESCAPE '!'", [$pattern])->select('id'));
            });
        }
        $page = $query->orderByDesc('id')->paginate(25, ['id', 'ocpi_provider_id', 'normalized', 'source_updated_at', 'received_at']);
        $labels = OcpiProvider::publiclyDiscoverable()->whereIn('id', $page->getCollection()->pluck('ocpi_provider_id'))->pluck('name', 'id');
        $page->setCollection($page->getCollection()->filter(fn ($row) => $labels->has($row->ocpi_provider_id))->map(function ($row) use ($labels) {
            $location = PublicPartnerLocation::project($row->normalized ?? []);

            return [
                'id' => $row->id, 'provider_id' => $row->ocpi_provider_id,
                'provider_label' => $labels->get($row->ocpi_provider_id),
                'name' => $location['name'] ?? 'Partner location #'.$row->id,
                'country' => $location['country'] ?? null,
                'latitude' => (float) $location['latitude'], 'longitude' => (float) $location['longitude'],
                'source_updated_at' => PartnerCatalogAge::storedInstant($row, 'source_updated_at')?->toISOString(),
                'received_at' => PartnerCatalogAge::storedInstant($row, 'received_at')?->toISOString(),
                'evidence' => 'PARTNER_REPORTED_UNVERIFIED',
                'availability' => 'unknown', 'physical_availability_verified' => false, 'remote_control' => false,
                'reservable' => false, 'billing_eligible' => false,
            ];
        })->values());
        DB::table('audit_events')->insert([
            'actor_id' => $actor->id, 'action' => 'admin.private_list.operations_map_viewed',
            'subject' => isset($v['country']) ? 'partner:country:'.$v['country'] : 'partner:all', 'created_at' => now(),
        ]);

        return response()->json($page->toArray() + ['as_of' => now()->toISOString(),
            'coordinate_scope' => 'valid_coordinates_only', 'scope' => 'authorized_published_partner_reports',
            'charging_authority_granted' => false, 'payment_authority_granted' => false])
            ->header('Cache-Control', 'private, no-store');
    }

}
