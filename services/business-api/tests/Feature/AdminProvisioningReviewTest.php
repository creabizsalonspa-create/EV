<?php

namespace Tests\Feature;

use App\Models\Station;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorConnector;
use App\Models\VendorOps\VendorSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AdminProvisioningReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_provisioning_review_does_not_mistake_foreign_site_or_empty_inventory_for_readiness(): void
    {
        Http::preventStrayRequests();
        $owner = User::factory()->create(['role' => 'vendor']);
        $foreign = User::factory()->create(['role' => 'vendor']);
        $admin = User::factory()->create(['role' => 'admin']);
        $station = Station::create([
            'vendor_id' => $owner->id, 'name' => 'Synthetic provisioning', 'country' => 'AE',
            'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55,
            'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50,
        ]);
        $url = '/api/admin/operations/provisioning/'.$station->id;
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($owner)->getJson($url)->assertForbidden();
        $this->actingAs($admin)->getJson($url)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('state', 'association_review_required')
            ->assertJsonPath('owned_site_count', 0)
            ->assertJsonPath('production_provisioning_verified', false);
        $company = VendorCompany::create([
            'owner_id' => $foreign->id, 'legal_name' => 'Synthetic foreign company', 'country' => 'AE',
            'trade_license_number' => 'PRIVATE-LICENSE', 'license_expires_on' => now()->addYear(), 'status' => 'approved',
        ]);
        $site = VendorSite::create([
            'company_id' => $company->id, 'station_id' => $station->id, 'name' => 'Synthetic site',
            'country' => 'AE', 'timezone' => 'Asia/Dubai', 'address' => 'PRIVATE-ADDRESS',
            'latitude' => 25, 'longitude' => 55,
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('owned_site_count', 0)
            ->assertJsonPath('charger_count', 0)->assertDontSee('PRIVATE');
        DB::table('vendor_companies')->where('id', $company->id)->update(['owner_id' => $owner->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('state', 'incomplete')
            ->assertJsonPath('owned_site_count', 1)->assertJsonPath('consistent_mapping_count', 0)
            ->assertJsonPath('physical_connectivity_verified', false)
            ->assertJsonPath('commands_sent', false)->assertJsonPath('external_requests_sent', false);
        $this->assertDatabaseHas('vendor_sites', ['id' => $site->id, 'station_id' => $station->id]);
        $this->assertDatabaseCount('charger_commands', 0);
        Http::assertNothingSent();
    }

    public function test_populated_inventory_uses_one_snapshot_and_rejects_country_and_charger_association_drift(): void
    {
        Http::preventStrayRequests();
        $owner = User::factory()->create(['role' => 'vendor']);
        $foreign = User::factory()->create(['role' => 'vendor']);
        $admin = User::factory()->create(['role' => 'admin']);
        $station = Station::create([
            'vendor_id' => $owner->id, 'name' => 'Synthetic mapped inventory', 'country' => 'AE',
            'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55,
            'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50,
        ]);
        $company = VendorCompany::create([
            'owner_id' => $owner->id, 'legal_name' => 'Synthetic owner', 'country' => 'AE',
            'trade_license_number' => 'PRIVATE-OWNER', 'license_expires_on' => now()->addYear(), 'status' => 'approved',
        ]);
        $other = VendorCompany::create([
            'owner_id' => $foreign->id, 'legal_name' => 'Synthetic other', 'country' => 'AE',
            'trade_license_number' => 'PRIVATE-OTHER', 'license_expires_on' => now()->addYear(), 'status' => 'approved',
        ]);
        $site = VendorSite::create([
            'company_id' => $company->id, 'station_id' => $station->id, 'name' => 'Synthetic mapped site',
            'country' => 'AE', 'timezone' => 'Asia/Dubai', 'address' => 'PRIVATE-ADDRESS',
            'latitude' => 25, 'longitude' => 55,
        ]);
        $charger = VendorCharger::create([
            'company_id' => $company->id, 'site_id' => $site->id, 'asset_reference' => 'PRIVATE-ASSET',
            'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'simulator',
        ]);
        $connector = VendorConnector::create([
            'charger_id' => $charger->id, 'connector_number' => 1, 'connector_type' => 'CCS2', 'max_power_kw' => 50,
        ]);
        $base = '/api/vendor-ops/companies/'.$company->id.'/chargers/'.$charger->id;
        $evse = $this->actingAs($owner)->postJson($base.'/evses', [
            'number' => 1, 'mode' => 'application', 'source_evse_number' => 0,
        ])->assertCreated()->json('id');
        $this->postJson($base.'/evses/'.$evse.'/connectors/'.$connector->id.'/mapping', [])
            ->assertCreated();
        $url = '/api/admin/operations/provisioning/'.$station->id;
        $this->actingAs($admin);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->getJson($url)->assertOk()->assertJsonPath('state', 'inventory_mapped')
                ->assertJsonPath('owned_site_count', 1)->assertJsonPath('charger_count', 1)
                ->assertJsonPath('connector_count', 1)->assertJsonPath('consistent_mapping_count', 1)
                ->assertJsonPath('inconsistent_site_count', 0)->assertJsonPath('inconsistent_charger_count', 0)
                ->assertJsonPath('production_provisioning_verified', false)->assertDontSee('PRIVATE');
            $inventoryQueries = collect(DB::getQueryLog())->filter(fn ($entry) => str_contains($entry['query'], 'vendor_sites') || str_contains($entry['query'], 'charging_connector_mappings'));
            $this->assertCount(1, $inventoryQueries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $otherStation = Station::create([
            'vendor_id' => $foreign->id, 'name' => 'Synthetic foreign station', 'country' => 'AE',
            'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'latitude' => 25, 'longitude' => 55,
            'source' => 'simulator', 'connector_type' => 'CCS2', 'power_kw' => 50,
        ]);
        DB::table('charging_connector_mappings')->where('connector_id', $connector->id)
            ->update(['station_id' => $otherStation->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('state', 'association_review_required')
            ->assertJsonPath('foreign_station_mapping_count', 1)
            ->assertJsonPath('inconsistent_station_mapping_count', 0)
            ->assertJsonPath('unmapped_connector_count', 1)
            ->assertJsonPath('consistent_mapping_count', 0);
        DB::table('charging_connector_mappings')->where('connector_id', $connector->id)
            ->update(['station_id' => $station->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('state', 'inventory_mapped')
            ->assertJsonPath('foreign_station_mapping_count', 0);

        DB::table('vendor_sites')->where('id', $site->id)->update(['country' => 'US']);
        $this->getJson($url)->assertOk()->assertJsonPath('state', 'association_review_required')
            ->assertJsonPath('inconsistent_site_count', 1)->assertJsonPath('consistent_mapping_count', 0);
        DB::table('vendor_sites')->where('id', $site->id)->update(['country' => 'AE']);
        DB::table('vendor_chargers')->where('id', $charger->id)->update(['company_id' => $other->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('state', 'association_review_required')
            ->assertJsonPath('inconsistent_charger_count', 1)->assertJsonPath('consistent_mapping_count', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        Http::assertNothingSent();
    }
}
