<?php

use App\Models\OcpiProvider;
use App\Models\OcpiRecord;
use App\Models\Station;
use App\Models\User;

// Reuse the strict local/SQLite/random-run guard. Never seed a deployed database.
ob_start();
require __DIR__.'/canonical-topology.php';
$f = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
$admin = User::create(['name' => 'Synthetic map Admin', 'email' => 'map-admin-'.$run.'@example.test', 'password' => $password]);
$admin->forceFill(['role' => 'admin', 'email_verified_at' => now()])->save();
$name = 'Synthetic Admin map '.$run;
Station::whereKey($f['station_id'])->update(['name' => $name]);
$provider = OcpiProvider::create(['owner_id' => $owner->id, 'name' => 'Synthetic map partner '.$run,
    'connection_key' => 'map-partner-fixture-'.$run, 'authorized' => true, 'version' => '2.2.1']);
$partnerName = '<b>Synthetic map partner '.$run.'</b>';
$record = OcpiRecord::create(['ocpi_provider_id' => $provider->id, 'module' => 'locations',
    'country_code' => 'NL', 'party_id' => 'TST', 'external_id' => 'map-'.$run,
    'payload' => ['fixture_only' => true], 'content_hash' => hash('sha256', 'map-'.$run),
    'normalized' => ['publish' => true, 'name' => $partnerName, 'country' => 'ARE',
        'latitude' => '25', 'longitude' => '55', 'evses' => []],
    'source_updated_at' => now(), 'received_at' => now()]);
echo json_encode([...$f, 'name' => $name, 'partner_name' => $partnerName, 'partner_id' => $record->id, 'provider_id' => $provider->id, 'admin_email' => $admin->email, 'customer_email' => 'canonical-customer-'.$run.'@example.test', 'fixture_only' => true], JSON_THROW_ON_ERROR);
