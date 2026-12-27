<?php

use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Services\Charging\ReservationPolicy;
use Carbon\CarbonImmutable;

// Reuse the local-only guarded synthetic inventory setup; no remote data touched.
ob_start();
require __DIR__.'/canonical-topology.php';
$f = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
$customer = User::where('email', 'canonical-customer-'.$run.'@example.test')->firstOrFail();
$station = Station::findOrFail($f['station_id']);
$policy = app(ReservationPolicy::class);
$ids = [];
foreach (['current' => now()->subMinutes(5)->startOfSecond(), 'unused' => now()->subHours(2)->startOfHour(), 'unused_legacy' => now()->subHours(3)->startOfHour()] as $name => $start) {
    $ids[$name] = Reservation::create([
        'station_id' => $station->id,
        'user_id' => $customer->id,
        'starts_at' => $start->format('Y-m-d H:i:s'),
        'idempotency_key' => $name.'-'.$run,
        'status' => $name === 'unused_legacy' ? 'expired_unused' : 'confirmed',
        'reservation_terms_snapshot' => $name === 'unused_legacy' ? null : $policy->snapshot($station, CarbonImmutable::instance($start), true),
    ])->id;
}
echo json_encode([...$f, ...$ids], JSON_THROW_ON_ERROR);
