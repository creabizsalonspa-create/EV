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
        $charger = VendorCharger::create([
            'company_id' => $company->id, 'site_id' => $site->id, 'asset_reference' => 'SYNTHETIC-ASSET',
            'manufacturer' => 'Synthetic', 'model' => 'Fixture', 'source' => 'simulator',
        ]);
        $connector = VendorConnector::create([
            'charger_id' => $charger->id, 'connector_number' => 1, 'connector_type' => 'CCS2', 'max_power_kw' => 50,
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('state', 'incomplete')
            ->assertJsonPath('unmapped_connector_count', 1);
        $evse = DB::table('charging_evses')->insertGetId([
            'charger_id' => $charger->id, 'number' => 1, 'mode' => 'simulator',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('charging_connector_mappings')->insert([
            'station_id' => $station->id, 'evse_id' => $evse, 'connector_id' => $connector->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('state', 'inventory_mapped')
            ->assertJsonPath('consistent_mapping_count', 1)->assertJsonPath('unmapped_connector_count', 0)
            ->assertJsonPath('production_provisioning_verified', false)
            ->assertDontSee('SYNTHETIC-ASSET');
        $this->assertDatabaseHas('vendor_sites', ['id' => $site->id, 'station_id' => $station->id]);
        $this->assertDatabaseCount('charger_commands', 0);
        Http::assertNothingSent();
    }
}
