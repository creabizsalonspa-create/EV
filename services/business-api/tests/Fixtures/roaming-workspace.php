<?php

use App\Models\OcpiProvider;
use App\Models\User;
use App\Services\Ocpi\RecordSynchronizer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// Loopback browser QA only. Synthetic records, never a partner connection.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('local', 'testing') || config('database.default') !== 'sqlite') {
    throw new RuntimeException('Synthetic roaming fixture requires local SQLite.');
}
[$script, $action, $run] = $argv;
if (! preg_match('/^[a-f0-9]{8}$/', $run)) {
    throw new RuntimeException('Invalid fixture identity.');
}
foreach (['owner', 'other', 'admin', 'customer'] as $name) {
    $email = "roaming-$name-$run@example.test";
    if ($action === 'clean') {
        $user = User::where('email', $email)->first();
        if (! $user) {
            continue;
        }
        $ids = OcpiProvider::where('owner_id', $user->id)->pluck('id');
        DB::table('ocpi_catalog_quality_history')->whereIn('provider_id', $ids)->delete();
        DB::table('ocpi_record_receipts')->whereIn('provider_id', $ids)->delete();
        DB::table('ocpi_records')->whereIn('ocpi_provider_id', $ids)->delete();
        OcpiProvider::whereIn('id', $ids)->delete();
        $user->delete();

        continue;
    }
    if ($action !== 'seed' || count($argv) !== 4) {
        throw new RuntimeException('Invalid fixture action.');
    }
    $user = User::create(['name' => "Synthetic $name", 'email' => $email, 'password' => Hash::make($argv[3]), 'role' => in_array($name, ['admin', 'customer'], true) ? $name : 'vendor']);
    $user->role = in_array($name, ['admin', 'customer'], true) ? $name : 'vendor';
    $user->save();
    if (in_array($name, ['admin', 'customer'], true)) {
        continue;
    }
    $p = OcpiProvider::create(['owner_id' => $user->id, 'name' => "Synthetic $name $run", 'connection_key' => "fixture-$name-$run", 'authorized' => true, 'version' => '2.2.1']);
    $records = [];
    for ($i = 0; $i < ($name === 'owner' ? 26 : 1); $i++) {
        $records[] = ['country_code' => 'AE', 'party_id' => 'TST', 'id' => "$run-$i", 'publish' => $name === 'owner', 'name' => "Fixture $run $i <img src=x onerror=alert(1)>", 'address' => 'Synthetic address', 'city' => 'Test city', 'country' => 'ARE', 'coordinates' => ['latitude' => '25.2', 'longitude' => '55.3'], 'last_updated' => now()->subMinute()->toISOString(), 'evses' => [['uid' => "evse-$i", 'status' => 'AVAILABLE', 'connectors' => [['id' => '1', 'standard' => 'IEC_62196_T2_COMBO']]]]];
    }
    app(RecordSynchronizer::class)->ingest($p, 'locations', $records);
    if ($name === 'owner') {
        $common = ['country_code' => 'AE', 'party_id' => 'TST', 'last_updated' => now()->subMinute()->toISOString(), 'start_date_time' => now()->subHours(2)->toISOString(), 'end_date_time' => now()->subHour()->toISOString(), 'currency' => 'AED'];
        $sessionToken = ['country_code' => 'AE', 'party_id' => 'EMS', 'uid' => 'PRIVATE-CDR-DRIVER-TOKEN', 'type' => 'APP_USER', 'contract_id' => 'PRIVATE-CDR-CONTRACT'];
        foreach (['consistent', 'mismatch'] as $kind) {
            $sessionId = $run.'-'.$kind;
            app(RecordSynchronizer::class)->ingest($p, 'sessions', [$common + ['id' => $sessionId, 'status' => 'COMPLETED', 'kwh' => '12.34', 'location_id' => $run.'-0', 'evse_uid' => 'evse-0', 'connector_id' => '1', 'total_cost' => ['excl_vat' => '12.34'], 'cdr_token' => $sessionToken]]);
            app(RecordSynchronizer::class)->ingest($p, 'cdrs', [$common + ['id' => 'cdr-'.$sessionId, 'session_id' => $sessionId, 'total_energy' => $kind === 'consistent' ? '12.3400' : '13', 'total_time' => '1', 'total_cost' => ['excl_vat' => '12.340'], 'cdr_location' => ['id' => $run.'-0', 'evse_uid' => 'evse-0', 'connector_id' => '1'], 'cdr_token' => $kind === 'consistent' ? $sessionToken : array_replace($sessionToken, ['party_id' => 'ALT'])]]);
        }
    }
}
