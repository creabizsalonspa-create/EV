<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AdminSecondFactorGate;
use App\Models\Charging\ConnectorMapping;
use App\Models\Charging\Evse;
use App\Models\ChargingSession;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Charging\ConnectorTopology;
use App\Services\Charging\OperatingCalendar;
use App\Services\Charging\ReservationLifecycle;
use App\Services\Charging\ReservationPolicy;
use App\Services\Charging\SessionBridge;
use App\Services\Charging\StationGate;
use App\Services\Configuration\PlatformLanguages;
use App\Services\Discovery\CatalogGeo;
use App\Services\Discovery\CatalogPriceFilter;
use App\Services\Discovery\CatalogTextFilters;
use App\Services\Discovery\SourceReportFilter;
use App\Services\Discovery\StationCatalog;
use App\Services\Identity\AccountSecondFactor;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PlatformController extends Controller
{
    private function audit(Request $r, string $action, string $subject): void
    {
        DB::table('audit_events')->insert(['actor_id' => $r->user()->id, 'action' => $action, 'subject' => $subject, 'created_at' => now()]);
    }

    public function register(Request $r)
    {
        $v = $r->validate(['name' => 'required|string|max:100', 'email' => 'required|email|max:254|unique:users', 'password' => 'required|string|min:12|max:128', 'locale' => 'sometimes|required|in:en,ar']);
        $u = DB::transaction(function () use ($v) {
            $locale = $v['locale'] ?? 'en';
            PlatformLanguages::requireEnabled($locale);
            $user = User::create(['name' => $v['name'], 'email' => $v['email'], 'password' => Hash::make($v['password'])]);
            $user->locale = $locale;
            $user->save();

            return $user;
        }, 3);
        Auth::guard('web')->login($u);
        $r->session()->regenerate();
        $r->session()->put('account_auth_epoch', (int) $u->auth_epoch);

        return response()->json($u, 201);
    }

    public function login(Request $r)
    {
        $v = $r->validate(['email' => 'required|email', 'password' => 'required|string|max:128', 'second_factor_code' => 'nullable|string|max:128']);
        // Browser sign-in must always target the session guard, even after
        // an earlier Sanctum request changed the default guard in a
        // long-running worker or multi-request test process.
        $web = Auth::guard('web');
        if (! $web->attempt(['email' => $v['email'], 'password' => $v['password']])) {
            throw ValidationException::withMessages(['email' => 'Invalid credentials.']);
        }
        if ($web->user()->account_status !== 'active') {
            // Do not allow a suspended account to create a fresh browser
            // session. The same generic response avoids enumerating status.
            $web->logout();
            $r->session()->invalidate();
            $r->session()->regenerateToken();
            throw ValidationException::withMessages(['email' => 'Invalid credentials.']);
        }
        if (in_array($web->user()->role, ['customer', 'vendor'], true)) {
            try {
                $account = app(AccountSecondFactor::class)->authenticate($web->user(), $v['second_factor_code'] ?? '');
                $web->setUser($account);
            } catch (\Throwable $error) {
                // A password-only session must never survive failed MFA.
                $web->logout();
                $r->session()->invalidate();
                $r->session()->regenerateToken();
                throw $error;
            }
        }
        $r->session()->regenerate();
        $r->session()->put('account_auth_epoch', (int) $web->user()->auth_epoch);

        // A fresh password login cannot inherit a prior Admin MFA grant.
        $r->session()->forget([
            'admin_second_factor_user_id',
            'admin_second_factor_verified_at',
            'admin_second_factor_enrollment_proof',
            'admin_second_factor_pending',
            'admin_second_factor_recovery_user_id',
            'admin_second_factor_recovery_at',
            'admin_second_factor_recovery_enrollment_proof',
        ]);

        return response()->json($web->user()->toArray() + [
            'admin_second_factor_required' => $web->user()->role === 'admin' && AdminSecondFactorGate::required(),
        ]);
    }

    public function logout(Request $r)
    {
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->noContent();
    }

    public function stations(Request $r)
    {
        $v = $r->validate(['recent_source_status' => 'nullable|in:Available,Occupied,Preparing,Charging,SuspendedEV,SuspendedEVSE,Finishing,Reserved,Unavailable,Faulted', 'station_id' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:100', 'operator' => 'nullable|string|max:100', 'access' => 'nullable|string|max:150', 'address' => 'nullable|string|max:150', 'max_rate_per_kwh' => ['nullable', 'required_with:price_currency', 'string', 'regex:/^[0-9]{1,6}(\.[0-9]{1,3})?$/D'], 'price_currency' => 'nullable|required_with:max_rate_per_kwh|string|size:3|uppercase', 'connector_type' => 'sometimes|in:CCS2,Type2,CHAdeMO', 'country' => 'sometimes|string|size:2', 'min_power_kw' => 'sometimes|integer|min:1|max:1000', 'latitude' => 'required_with:longitude,radius_km|numeric|between:-90,90', 'longitude' => 'required_with:latitude,radius_km|numeric|between:-180,180', 'radius_km' => 'required_with:latitude,longitude|numeric|between:1,200']);
        $q = Station::query();
        if (isset($v['station_id'])) {
            $q->whereKey($v['station_id']);
        }
        app(CatalogTextFilters::class)->apply($q, $v);
        app(CatalogPriceFilter::class)->apply($q, $v);
        app(SourceReportFilter::class)->apply($q, $v);
        if (isset($v['country'])) {
            $q->where('country', $v['country']);
        }
        if (isset($v['connector_type']) || isset($v['min_power_kw'])) {
            $q->where(function ($q) use ($v) {
                $q->whereExists(function ($sub) use ($v) {
                    $sub->selectRaw('1')->from('charging_connector_mappings as m')->join('vendor_connectors as c', 'c.id', '=', 'm.connector_id')->whereColumn('m.station_id', 'stations.id');
                    if (isset($v['connector_type'])) {
                        $sub->where('c.connector_type', $v['connector_type']);
                    }
                    if (isset($v['min_power_kw'])) {
                        $sub->where('c.max_power_kw', '>=', $v['min_power_kw']);
                    }
                })->orWhere(function ($legacy) use ($v) {
                    $legacy->whereNotExists(fn ($sub) => $sub->selectRaw('1')->from('charging_connector_mappings as m')->whereColumn('m.station_id', 'stations.id'));
                    if (isset($v['connector_type'])) {
                        $legacy->where('connector_type', $v['connector_type']);
                    }
                    if (isset($v['min_power_kw'])) {
                        $legacy->where('power_kw', '>=', $v['min_power_kw']);
                    }
                });
            });
        }

        if (isset($v['latitude'])) {
            app(CatalogGeo::class)->within($q, (float) $v['latitude'], (float) $v['longitude'], (float) $v['radius_km']);
        }

        $page = $q->orderByDesc('id')->paginate(25)->appends($v);

        // Public discovery remains free of private preference data. Clients
        // obtain saved-state through the separately authenticated status API.
        return $page->setCollection(app(StationCatalog::class)->present($page->getCollection()));
    }

    public function createStation(Request $r)
    {
        abort_unless($r->user()->role === 'vendor', 403);
        $v = $r->validate(['name' => 'required|string|max:150', 'country' => 'required|string|size:2|uppercase|exists:regions,country', 'currency' => 'required|string|size:3|uppercase', 'timezone' => 'required|timezone', 'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180', 'source' => 'required|in:discovery,simulator,direct_unverified', 'connector_type' => 'required|in:CCS2,Type2,CHAdeMO', 'power_kw' => 'required|integer|between:1,1000']);

        abort_unless(DB::table('regions')->where('country', $v['country'])->where('currency', $v['currency'])->exists(), 422, 'Currency does not match configured region.');

        return DB::transaction(function () use ($r, $v) {
            $s = Station::create($v + ['vendor_id' => $r->user()->id]);
            $this->audit($r, 'station.created', (string) $s->id);

            return response()->json($s, 201);
        });
    }

    public function vehicles(Request $r)
    {
        $filters = $r->validate(['connector_type' => 'sometimes|in:CCS2,Type2,CHAdeMO']);

        return response()->json(Vehicle::where('user_id', $r->user()->id)->when(isset($filters['connector_type']), fn ($q) => $q->where('connector_type', $filters['connector_type']))->orderBy('id')->paginate(25)->through(fn ($vehicle) => $vehicle->toArray() + ['can_simulate_battery' => $r->user()->role === 'customer' && VehicleBatteryController::enabled()]))->header('Cache-Control', 'private, no-store');
    }

    public function createVehicle(Request $r)
    {
        $v = $r->validate(['name' => 'required|string|max:100', 'connector_type' => 'required|in:CCS2,Type2,CHAdeMO']);

        return response()->json(Vehicle::create($v + ['user_id' => $r->user()->id]), 201);
    }

    public function reservations(Request $r)
    {
        $q = Reservation::query();
        if ($r->user()->role === 'vendor') {
            $q->whereIn('station_id', Station::where('vendor_id', $r->user()->id)->select('id'));
        } elseif ($r->user()->role !== 'admin') {
            $q->where('user_id', $r->user()->id);
        }

        $page = $q->orderByDesc('id')->paginate(25);
        $bound = DB::table('csms_bindings')->whereIn('station_id', $page->getCollection()->pluck('station_id'))->pluck('station_id')->flip();

        $names = $r->user()->role === 'customer' ? Vehicle::where('user_id', $r->user()->id)->whereIn('id', $page->getCollection()->pluck('vehicle_id')->filter())->pluck('name', 'id') : collect();
        $expiredAt = DB::table('reservation_lifecycle_events')->where('event_type', 'expired_unused')
            ->whereIn('reservation_id', $page->getCollection()->where('status', 'expired_unused')->pluck('id'))
            ->pluck('created_at', 'reservation_id');

        // Station timezone is published location metadata, not private rider data.
        $zones = Station::whereIn('id', $page->getCollection()->pluck('station_id'))->pluck('timezone', 'id');

        return response()->json($page->through(function ($reservation) use ($bound, $names, $zones, $expiredAt, $r) {
            $csms = $bound->has($reservation->station_id);
            if ($reservation->connector_mapping_id) {
                $map = ConnectorMapping::findOrFail($reservation->connector_mapping_id);
                $csms = Evse::findOrFail($map->evse_id)->mode === 'csms';
            }

            $data = $reservation->toArray();
            if ($r->user()->role === 'vendor') {
                unset($data['vehicle_id']);
            }
            if ($r->user()->role === 'customer' && $reservation->vehicle_id) {
                $data['vehicle_label'] = $names->get($reservation->vehicle_id);
            }

            // The scheduled event may occur after slot end; report the recorded
            // event time, leaving legacy bookings without an event unresolved.
            $expiryEvent = $expiredAt->get($reservation->id);
            $expired = $expiryEvent === null ? null : CarbonImmutable::parse($expiryEvent, 'UTC');
            $timezone = $zones->get($reservation->station_id);
            $localTimes = null;
            if (is_string($timezone)) {
                try {
                    $zone = new DateTimeZone($timezone);
                } catch (\Exception) {
                    $zone = null;
                }
                if ($zone !== null) {
                    $localTimes = [
                        'starts_at' => CarbonImmutable::parse($reservation->starts_at, 'UTC')->setTimezone($zone)->toIso8601String(),
                        'checked_in_at' => $reservation->checked_in_at?->setTimezone($zone)->toIso8601String(),
                        'expired_unused_at' => $expired?->setTimezone($zone)->toIso8601String(),
                    ];
                }
            }

            return $data + ['station_timezone' => $timezone, 'station_times' => $localTimes,
                'expired_unused_at' => $expired?->toISOString(),
                'csms_bound' => $csms,
                'can_check_in' => $r->user()->role === 'customer'
                    && $r->user()->id === $reservation->user_id
                    && app(ReservationLifecycle::class)->eligible($reservation),
                'physical_presence_verified' => false];
        }))->header('Cache-Control', 'private, no-store');
    }

    public function reserve(Request $r)
    {
        abort_unless($r->user()->role === 'customer', 403);
        $v = $r->validate(['station_id' => 'required|integer|exists:stations,id', 'starts_at' => 'required|date_format:Y-m-d\TH:i:s\Z', 'idempotency_key' => 'required|string|max:100', 'connector_mapping_id' => 'nullable|integer|min:1', 'vehicle_id' => 'nullable|integer|min:1', 'vehicle_connector_type' => 'missing', 'expected_reservation_terms_version' => 'nullable|integer|min:1|max:2147483647', 'reservation_terms_snapshot' => 'prohibited']);
        $expectedTerms = isset($v['expected_reservation_terms_version']) ? (int) $v['expected_reservation_terms_version'] : null;
        unset($v['expected_reservation_terms_version']);
        $v['station_id'] = (int) $v['station_id'];
        $start = CarbonImmutable::parse($v['starts_at'], 'UTC');
        abort_unless($start->second === 0 && in_array($start->minute, [0, 30]), 422, 'Use a UTC half-hour boundary.');
        $v['starts_at'] = $start->format('Y-m-d H:i:s');
        $prior = Reservation::where('user_id', $r->user()->id)->where('idempotency_key', $v['idempotency_key'])->first();
        if ($prior) {
            abort_unless($prior->station_id === $v['station_id'] && $prior->starts_at === $v['starts_at'] && (int) $prior->connector_mapping_id === (int) ($v['connector_mapping_id'] ?? 0) && (int) $prior->vehicle_id === (int) ($v['vehicle_id'] ?? 0), 409, 'Idempotency key payload mismatch.');

            app(ReservationPolicy::class)->assertVersion($expectedTerms, $prior->reservation_terms_snapshot['version'] ?? null);

            return response()->json($prior);
        }
        abort_unless($start->isFuture() && $start->lessThan(now()->addDays(30)), 422, 'Choose a slot within the next 30 days.');
        abort_unless(Station::findOrFail($v['station_id'])->source === 'simulator', 409, 'Reservations are unavailable for discovery-only locations.');
        try {
            return DB::transaction(function () use ($r, $v, $expectedTerms) {
                $station = Station::whereKey($v['station_id'])->lockForUpdate()->firstOrFail();
                $prior = Reservation::where('user_id', $r->user()->id)->where('idempotency_key', $v['idempotency_key'])->first();
                if ($prior) {
                    abort_unless($prior->station_id === $v['station_id'] && $prior->starts_at === $v['starts_at'] && (int) $prior->connector_mapping_id === (int) ($v['connector_mapping_id'] ?? 0) && (int) $prior->vehicle_id === (int) ($v['vehicle_id'] ?? 0), 409, 'Idempotency key payload mismatch.');

                    app(ReservationPolicy::class)->assertVersion($expectedTerms, $prior->reservation_terms_snapshot['version'] ?? null);

                    return response()->json($prior);
                }
                app(ReservationPolicy::class)->assertVersion($expectedTerms);
                $bookingStart = CarbonImmutable::parse($v['starts_at'], 'UTC');
                app(StationGate::class)->requireReady($station, isset($v['connector_mapping_id']) ? (int) $v['connector_mapping_id'] : null, $bookingStart, $bookingStart->addMinutes(30));
                $v['operating_calendar_snapshot'] = app(OperatingCalendar::class)->requireWindow($station, $bookingStart, $bookingStart->addMinutes(30));
                $connectorType = $station->connector_type;
                if (! empty($v['connector_mapping_id'])) {
                    $target = app(ConnectorTopology::class)->target($station, (int) $v['connector_mapping_id']);
                    $v['charging_evse_id'] = $target['evse']->id;
                    $connectorType = $target['connector']->connector_type;
                    abort_if(Reservation::where('station_id', $station->id)->where('starts_at', $v['starts_at'])->where('status', 'confirmed')->whereNull('connector_mapping_id')->exists(), 409, 'Legacy reservation owns this slot.');
                }
                $v['reservation_terms_snapshot'] = app(ReservationPolicy::class)->snapshot($station, $bookingStart, $expectedTerms !== null);
                if (! empty($v['vehicle_id'])) {
                    $vehicle = Vehicle::where('user_id', $r->user()->id)->whereKey($v['vehicle_id'])->lockForUpdate()->firstOrFail();
                    abort_unless($vehicle->connector_type === $connectorType, 422, 'Selected vehicle connector does not match the reserved connector.');
                    $v['vehicle_id'] = (int) $vehicle->id;
                    $v['vehicle_connector_type'] = $vehicle->connector_type;
                }
                $b = Reservation::create($v + ['user_id' => $r->user()->id]);
                $this->audit($r, 'reservation.created', (string) $b->id);

                return response()->json($b, 201);
            });
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'])) {
                abort(409, 'Slot or idempotency key already used; refresh reservations.');
            } throw $e;
        }
    }

    public function cancel(Request $r, Reservation $reservation)
    {
        abort_unless($reservation->user_id === $r->user()->id, 404);

        return DB::transaction(function () use ($r, $reservation) {
            $reservation = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($reservation->status === 'cancelled') {
                return $reservation;
            }
            abort_unless($reservation->status === 'confirmed', 409, 'Reservation is already closed.');
            if ($session = ChargingSession::where('reservation_id', $reservation->id)->first()) {
                app(SessionBridge::class)->cancelUndispatched($session, $reservation);
            }
            $reservation->update(['status' => 'cancelled']);
            $this->audit($r, 'reservation.cancelled', (string) $reservation->id);

            return $reservation;
        });
    }
}
