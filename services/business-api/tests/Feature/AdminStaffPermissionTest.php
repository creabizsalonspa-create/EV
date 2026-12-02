<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorCompanyStaff;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminStaffPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $status = 'active'): array
    {
        $owner = User::factory()->create(['role' => 'vendor']);
        $staff = User::factory()->create(['role' => 'vendor']);
        $admin = User::factory()->create(['role' => 'admin']);
        $company = VendorCompany::create([
            'owner_id' => $owner->id,
            'legal_name' => 'Private operator '.$owner->id,
            'country' => 'AE',
            'status' => 'approved',
            'license_expires_on' => now()->addYear()->toDateString(),
            'trade_license_number' => 'PRIVATE-TRADE-LICENSE',
        ]);
        $member = VendorCompanyStaff::create([
            'company_id' => $company->id,
            'user_id' => $staff->id,
            'status' => $status,
            'permissions' => ['company.read', 'inventory.read'],
            'invitation_version' => 1,
            'accepted_at' => $status === 'active' ? now() : null,
        ]);

        return [$admin, $owner, $staff, $company, $member];
    }

    private function payload(int $version = 1, string $reason = 'Verified emergency staff access investigation'): array
    {
        return ['expected_version' => $version, 'reason' => $reason];
    }

    public function test_admin_can_restrict_an_active_grant_without_regranting_or_exposing_private_history(): void
    {
        [$admin, $owner, $staff, $company, $member] = $this->fixture();
        $url = '/api/admin/permission-grants/'.$member->id.'/restrict';
        $payload = $this->payload() + ['permissions' => ['company.read']];

        $this->actingAs($owner)->postJson($url, $payload)->assertForbidden();
        $this->actingAs($admin)->postJson($url, $this->payload() + ['permissions' => ['inventory.write']])->assertUnprocessable();
        $this->postJson($url, $this->payload() + ['permissions' => ['company.read', 'company.read']])->assertUnprocessable();
        $this->postJson($url, $this->payload() + ['permissions' => ['company.read', 'inventory.read']])->assertUnprocessable();

        $this->postJson($url, $payload)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('id', $member->id)
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('invitation_version', 2)
            ->assertJsonPath('permissions', ['company.read'])
            ->assertJsonMissingPath('reason');
        $this->assertSame(['company.read'], $member->fresh()->permissions);
        $this->assertEquals($member->accepted_at, $member->fresh()->accepted_at);
        $this->postJson($url, $payload)->assertConflict();
        $record = DB::table('admin_permission_revocations')->where('membership_id', $member->id)->sole();
        $this->assertSame('restricted', $record->action);
        $this->assertSame($payload['reason'], Crypt::decryptString($record->reason_encrypted));
        $this->assertDatabaseHas('audit_events', ['action' => 'admin.permission.restricted', 'subject' => (string) $member->id]);
        $history = '/api/admin/permission-grants/'.$member->id.'/revocations';
        $this->getJson($history)->assertOk()->assertJsonPath('data.0.action', 'restricted');
        $this->actingAs($staff)->getJson($history)->assertForbidden();
    }

    public function test_admin_cannot_restrict_held_or_invited_grants(): void
    {
        [$admin, $owner, $staff, $company, $member] = $this->fixture('invited');
        $url = '/api/admin/permission-grants/'.$member->id.'/restrict';
        $payload = $this->payload() + ['permissions' => ['company.read']];
        $this->actingAs($admin)->postJson($url, $payload)->assertConflict();
        $member->forceFill(['status' => 'active', 'admin_revoked_at' => now()])->save();
        $this->postJson($url, $payload)->assertConflict();
        $this->assertDatabaseCount('admin_permission_revocations', 0);
    }

    public function test_only_active_administrators_can_list_or_revoke_staff_grants(): void
    {
        [$admin, $owner, $staff, $company, $member] = $this->fixture();
        $url = '/api/admin/permission-grants/'.$member->id.'/revoke';

        $this->getJson('/api/admin/permission-grants')->assertUnauthorized();
        $this->postJson($url, $this->payload())->assertUnauthorized();
        $this->actingAs($staff)->getJson('/api/admin/permission-grants')->assertForbidden();
        $this->postJson($url, $this->payload())->assertForbidden();

        $this->actingAs($admin)->getJson('/api/admin/permission-grants')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.permissions.0', 'company.read')
            ->assertHeader('Cache-Control', 'no-store, private');

        $admin->forceFill(['account_status' => 'suspended'])->save();
        $this->actingAs($admin->fresh())->postJson($url, $this->payload())->assertForbidden();
        $this->assertDatabaseCount('admin_permission_revocations', 0);
    }

    public function test_revocation_is_immediate_version_bound_private_and_audited(): void
    {
        [$admin, $owner, $staff, $company, $member] = $this->fixture();
        $companyUrl = '/api/vendor-ops/companies/'.$company->id;
        $this->actingAs($staff)->getJson($companyUrl)->assertOk();

        $staffTokenId = $staff->createToken('mobile', ['platform'], now()->addDay())->accessToken->id;
        $adminUrl = '/api/admin/permission-grants/'.$member->id.'/revoke';
        $this->actingAs($admin)->postJson($adminUrl, $this->payload())
            ->assertOk()->assertJsonPath('id', $member->id)
            ->assertJsonPath('status', 'revoked')
            ->assertJsonPath('invitation_version', 2)
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertDatabaseHas('vendor_company_staff', [
            'id' => $member->id, 'status' => 'revoked', 'invitation_version' => 2,
            'admin_revoked_at' => $member->fresh()->admin_revoked_at,
        ]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $staffTokenId]);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $admin->id,
            'action' => 'admin.permission.revoked',
            'subject' => (string) $member->id,
        ]);
        $stored = DB::table('admin_permission_revocations')->first();
        $this->assertNotNull($stored);
        $this->assertSame(1, $stored->replaced_version);
        $this->assertStringNotContainsString('Verified emergency', $stored->reason_encrypted);

        $history = $this->getJson('/api/admin/permission-grants/'.$member->id.'/revocations')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.reason', 'Verified emergency staff access investigation')
            ->assertJsonPath('data.0.action', 'revoked');
        $this->assertStringContainsString('no-store', $history->headers->get('Cache-Control'));

        $this->actingAs($staff)->getJson($companyUrl)->assertNotFound();
        $this->actingAs($owner)->getJson($companyUrl)->assertOk();
    }

    public function test_invited_membership_can_be_revoked_before_acceptance(): void
    {
        [$admin, , , , $membership] = $this->fixture('invited');
        $this->actingAs($admin)
            ->postJson('/api/admin/permission-grants/'.$membership->id.'/revoke', $this->payload())
            ->assertOk()->assertJsonPath('status', 'revoked');
        $this->assertDatabaseCount('admin_permission_revocations', 1);
    }

    public function test_stale_versions_duplicate_actions_and_short_reasons_cannot_revoke(): void
    {
        [$admin, , , , $membership] = $this->fixture();
        $url = '/api/admin/permission-grants/'.$membership->id.'/revoke';
        $this->withoutMiddleware(TrimStrings::class);
        $this->actingAs($admin)->postJson($url, $this->payload(1, 'short'))->assertUnprocessable();
        $this->postJson($url, $this->payload(1, '        short        '))
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($url, $this->payload(2))->assertStatus(409);
        $this->assertDatabaseCount('admin_permission_revocations', 0);
        $this->postJson($url, $this->payload())->assertOk();
        $this->postJson($url, $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('admin_permission_revocations', 1);
    }

    public function test_grants_are_bounded_filterable_and_do_not_serialize_company_secrets(): void
    {
        [$admin, , $staff, $company, $first] = $this->fixture();
        for ($i = 0; $i < 28; $i++) {
            $user = User::factory()->create(['role' => 'vendor']);
            VendorCompanyStaff::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'status' => 'active',
                'permissions' => ['company.read'],
                'invitation_version' => 1,
            ]);
        }

        $this->actingAs($admin)->getJson('/api/admin/permission-grants?status=active')
            ->assertOk()->assertJsonPath('total', 29)->assertJsonCount(25, 'data');
        $response = $this->getJson('/api/admin/permission-grants?page=2&company_id='.$company->id)
            ->assertOk()->assertJsonPath('total', 29)->assertJsonCount(4, 'data');
        $this->assertStringNotContainsString('PRIVATE-TRADE-LICENSE', $response->getContent());
        $response->assertJsonMissingPath('data.0.company.trade_license_number')
            ->assertJsonMissingPath('data.0.user.password');

        $this->getJson('/api/admin/permission-grants?status=bad')->assertUnprocessable();
        $this->getJson('/api/admin/permission-grants?company_id=-1')->assertUnprocessable();
        $this->getJson('/api/admin/permission-grants?page=100001')->assertUnprocessable();
    }

    public function test_staff_filter_intersects_company_status_and_hold_and_rejects_unsafe_ids(): void
    {
        [$admin, , $staff, $company, $member] = $this->fixture();
        [, , $otherStaff, $otherCompany, $otherMember] = $this->fixture();
        $this->actingAs($admin)->postJson('/api/admin/permission-grants/'.$member->id.'/revoke', $this->payload())->assertOk();
        $url = '/api/admin/permission-grants';
        $this->getJson($url.'?hold=held&status=revoked&user_id='.$staff->id.'&company_id='.$company->id)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $member->id)
            ->assertJsonPath('filters.user_id', $staff->id);
        $this->getJson($url.'?hold=held&user_id='.$otherStaff->id)->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.'?hold=unheld&user_id='.$otherStaff->id.'&company_id='.$otherCompany->id)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $otherMember->id);
        $this->getJson($url.'?hold=unheld&user_id='.$staff->id)->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.'?hold=held&user_id='.$staff->id.'&company_id='.$otherCompany->id)
            ->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.'?user_id=0')->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->getJson($url.'?user_id=9007199254740992')->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->getJson($url.'?company_id=9007199254740992')->assertUnprocessable()->assertJsonValidationErrors('company_id');
        $this->assertDatabaseCount('admin_permission_revocations', 1);
    }

    public function test_owner_cannot_reinvite_during_admin_hold_and_release_requires_fresh_consent(): void
    {
        [$admin, $owner, $staff, $company, $member] = $this->fixture();
        $revoke = '/api/admin/permission-grants/'.$member->id.'/revoke';
        $release = '/api/admin/permission-grants/'.$member->id.'/release';
        $invite = '/api/vendor-ops/companies/'.$company->id.'/staff';
        $this->actingAs($admin)->postJson($revoke, $this->payload())->assertOk()
            ->assertJsonPath('admin_emergency_hold', true);

        // Existing owner/invite API cannot sidestep an Admin emergency hold.
        $invitePayload = ['email' => $staff->email, 'permissions' => ['company.read']];
        $this->actingAs($owner)->postJson($invite, $invitePayload)->assertStatus(409);
        $this->assertDatabaseHas('vendor_company_staff', [
            'id' => $member->id, 'status' => 'revoked', 'invitation_version' => 2,
        ]);
        $this->actingAs($staff)->postJson(
            '/api/vendor-ops/staff-invitations/'.$member->id.'/accept',
            ['expected_version' => 2]
        )->assertStatus(409);

        $this->postJson($release, $this->payload(2))->assertForbidden();
        $this->actingAs($admin)->postJson($release, $this->payload(1))
            ->assertStatus(409);
        $this->postJson($release, $this->payload(2, 'Admin completed independent evidence review'))
            ->assertOk()
            ->assertJsonPath('status', 'revoked')
            ->assertJsonPath('admin_emergency_hold', false)
            ->assertJsonPath('requires_fresh_invitation', true)
            ->assertJsonPath('invitation_version', 3);
        $this->getJson('/api/admin/permission-grants?status=revoked')
            ->assertOk()->assertJsonPath('data.0.admin_emergency_hold', false);

        // Release does not silently restore prior privileges or token scopes.
        $this->actingAs($staff)->getJson('/api/vendor-ops/companies/'.$company->id)
            ->assertNotFound();
        $this->actingAs($owner)->postJson($invite, $invitePayload)->assertAccepted();
        $this->assertDatabaseHas('vendor_company_staff', [
            'id' => $member->id, 'status' => 'invited', 'invitation_version' => 4,
        ]);
        $this->actingAs($staff)->postJson(
            '/api/vendor-ops/staff-invitations/'.$member->id.'/accept',
            ['expected_version' => 3]
        )->assertStatus(409);
        $this->postJson(
            '/api/vendor-ops/staff-invitations/'.$member->id.'/accept',
            ['expected_version' => 4]
        )->assertOk();
        $this->getJson('/api/vendor-ops/companies/'.$company->id)->assertOk();
        $this->actingAs($admin)->getJson(
            '/api/admin/permission-grants/'.$member->id.'/revocations'
        )->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.action', 'released')
            ->assertJsonPath('data.1.action', 'revoked');
    }

    public function test_admin_can_lock_owner_revoked_membership_before_reinvitation(): void
    {
        [$admin, $owner, $staff, $company, $member] = $this->fixture();
        $this->actingAs($owner)->deleteJson(
            '/api/vendor-ops/companies/'.$company->id.'/staff/'.$member->id
        )->assertNoContent();
        $this->assertDatabaseHas('vendor_company_staff', [
            'id' => $member->id, 'status' => 'revoked', 'invitation_version' => 2,
        ]);

        $this->actingAs($admin)->postJson(
            '/api/admin/permission-grants/'.$member->id.'/revoke',
            $this->payload(1)
        )->assertStatus(409);
        $this->postJson('/api/admin/permission-grants/'.$member->id.'/revoke',
            $this->payload(2, 'Independent urgent incident review of revoked staff'))
            ->assertOk()->assertJsonPath('status', 'revoked')
            ->assertJsonPath('invitation_version', 3)
            ->assertJsonPath('admin_emergency_hold', true);
        $this->actingAs($owner)->postJson(
            '/api/vendor-ops/companies/'.$company->id.'/staff',
            ['email' => $staff->email, 'permissions' => ['company.read']]
        )->assertStatus(409);
        $this->actingAs($admin)->getJson(
            '/api/admin/permission-grants/'.$member->id.'/revocations'
        )->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.action', 'revoked')
            ->assertJsonPath('data.0.replaced_version', 2);
    }

    public function test_release_is_version_bound_and_non_admin_cannot_erase_security_hold(): void
    {
        [$admin, $owner, , , $member] = $this->fixture('invited');
        $release = '/api/admin/permission-grants/'.$member->id.'/release';
        $this->actingAs($admin)->postJson($release, $this->payload())->assertStatus(409);
        $this->postJson('/api/admin/permission-grants/'.$member->id.'/revoke',
            $this->payload())->assertOk();
        $this->withoutMiddleware(TrimStrings::class);
        $this->postJson($release, $this->payload(2, 'short'))->assertUnprocessable();
        $this->postJson($release, $this->payload(2, '        short        '))
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->actingAs($owner)->postJson($release, $this->payload(2))->assertForbidden();
        $this->actingAs($admin)->postJson($release, $this->payload(2))->assertOk();
        $this->postJson($release, $this->payload(3))->assertStatus(409);
        $this->assertDatabaseCount('admin_permission_revocations', 2);
        $this->assertDatabaseHas('audit_events', [
            'action' => 'admin.permission.hold_released',
            'subject' => (string) $member->id,
        ]);
    }

    public function test_emergency_hold_is_checked_at_each_company_access_even_if_status_is_inconsistent(): void
    {
        [$admin, $owner, $staff, $company, $member] = $this->fixture();
        $this->actingAs($admin)->postJson(
            '/api/admin/permission-grants/'.$member->id.'/revoke',
            $this->payload()
        )->assertOk();

        // Simulate a separate stale writer or erroneous legacy SQL update:
        // the Admin hold must override an accidentally reactivated status.
        DB::table('vendor_company_staff')->where('id', $member->id)
            ->update(['status' => 'active']);
        $this->actingAs($staff)->getJson(
            '/api/vendor-ops/companies/'.$company->id
        )->assertNotFound();
        $this->getJson('/api/vendor-ops/companies')
            ->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($owner)->getJson(
            '/api/vendor-ops/companies/'.$company->id
        )->assertOk();
        $this->assertNotNull($member->fresh()->admin_revoked_at);
    }

    public function test_admin_release_cannot_restore_access_on_inconsistent_held_membership(): void
    {
        [$admin, , $staff, $company, $member] = $this->fixture();
        $this->actingAs($admin)->postJson(
            '/api/admin/permission-grants/'.$member->id.'/revoke',
            $this->payload()
        )->assertOk();

        // Emulate a stale legacy SQL update during the administrative hold.
        DB::table('vendor_company_staff')->where('id', $member->id)
            ->update(['status' => 'active']);
        $this->actingAs($staff)->getJson(
            '/api/vendor-ops/companies/'.$company->id
        )->assertNotFound();

        $this->actingAs($admin)->postJson(
            '/api/admin/permission-grants/'.$member->id.'/release',
            $this->payload(2, 'Independent Admin review completed without automatic grant')
        )->assertOk()->assertJsonPath('status', 'revoked')
            ->assertJsonPath('requires_fresh_invitation', true);
        $this->assertDatabaseHas('vendor_company_staff', [
            'id' => $member->id, 'status' => 'revoked',
            'invitation_version' => 3, 'admin_revoked_at' => null,
        ]);
        $this->actingAs($staff)->getJson(
            '/api/vendor-ops/companies/'.$company->id
        )->assertNotFound();
    }

    public function test_revocation_history_is_private_to_admin(): void
    {
        [$admin, , $staff, , $membership] = $this->fixture();
        $history = '/api/admin/permission-grants/'.$membership->id.'/revocations';
        $this->actingAs($staff)->getJson($history)->assertForbidden();
        $this->actingAs($admin)->getJson($history)->assertOk()
            ->assertJsonPath('total', 0);
    }

    public function test_private_staff_revocation_history_rejects_invalid_pagination_without_audit(): void
    {
        [$admin, , , , $membership] = $this->fixture();
        $this->actingAs($admin, 'web');
        $base = '/api/admin/permission-grants/'.$membership->id.'/revocations';

        foreach (['0', '-1', 'not-a-page', '1.5', '100001', '2'] as $invalid) {
            $this->getJson($base.'?page='.$invalid)->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('audit_events')
            ->where('action', 'admin.private_history.staff_viewed')->count());

        $this->getJson($base.'?page=1')
            ->assertOk()->assertJsonPath('total', 0)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(1, DB::table('audit_events')
            ->where('action', 'admin.private_history.staff_viewed')->count());
    }

    public function test_hold_filter_intersects_company_and_status_even_for_legacy_active_rows(): void
    {
        [$admin, , , $company, $held] = $this->fixture();
        [, , , , $unheld] = $this->fixture();
        [, , , , $foreignHold] = $this->fixture('revoked');

        $held->update(['admin_revoked_at' => now()]);
        $foreignHold->update(['admin_revoked_at' => now()]);

        $url = '/api/admin/permission-grants';
        $this->actingAs($admin)->getJson($url.'?company_id='.$company->id.'&status=active&hold=held')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('filters.company_id', $company->id)
            ->assertJsonPath('filters.status', 'active')
            ->assertJsonPath('filters.hold', 'held')
            ->assertJsonPath('data.0.id', $held->id)
            ->assertJsonPath('data.0.admin_emergency_hold', true);
        $this->getJson($url.'?hold=unheld')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $unheld->id);
        $this->getJson($url.'?hold=unexpected')->assertUnprocessable()->assertJsonValidationErrors('hold');
    }

    public function test_private_hold_history_page_is_bound_to_membership(): void
    {
        [$admin, , , , $membership] = $this->fixture();
        [, , , , $foreign] = $this->fixture();

        foreach (range(1, 26) as $version) {
            DB::table('admin_permission_revocations')->insert([
                'membership_id' => $membership->id,
                'actor_user_id' => $admin->id,
                'replaced_version' => $version,
                'action' => $version % 2 === 0 ? 'released' : 'revoked',
                'reason_encrypted' => Crypt::encryptString('Private evidence '.$version),
                'created_at' => now(),
            ]);
        }
        DB::table('admin_permission_revocations')->insert([
            'membership_id' => $foreign->id,
            'actor_user_id' => $admin->id,
            'replaced_version' => 1,
            'action' => 'revoked',
            'reason_encrypted' => Crypt::encryptString('Only visible on the foreign grant'),
            'created_at' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/permission-grants/'.$membership->id.'/revocations?page=2')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('membership_id', $membership->id)
            ->assertJsonPath('current_page', 2)->assertJsonPath('total', 26)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.reason', 'Private evidence 1');
    }

    public function test_admin_staff_holds_and_releases_revalidate_fresh_identity_under_lock(): void
    {
        [$admin, , , , $membership] = $this->fixture();
        $revoke = '/api/admin/permission-grants/'.$membership->id.'/revoke';
        $release = '/api/admin/permission-grants/'.$membership->id.'/release';
        $this->actingAs($admin, 'web');

        DB::table('users')->where('id', $admin->id)->update(['role' => 'customer']);
        $this->postJson($revoke, $this->payload())->assertForbidden();

        DB::table('users')->where('id', $admin->id)->update([
            'role' => 'admin',
            'auth_epoch' => 1,
        ]);
        $this->postJson($revoke, $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('admin_permission_revocations', 0);
        $this->assertDatabaseHas('vendor_company_staff', [
            'id' => $membership->id, 'status' => 'active', 'invitation_version' => 1,
        ]);

        DB::table('users')->where('id', $admin->id)->update(['auth_epoch' => 0]);
        $this->postJson($revoke, $this->payload())->assertOk();

        DB::table('users')->where('id', $admin->id)->update(['auth_epoch' => 1]);
        $this->postJson($release, $this->payload(2))->assertStatus(409);
        $this->assertDatabaseCount('admin_permission_revocations', 1);
        $this->assertNotNull($membership->fresh()->admin_revoked_at);
        $this->assertDatabaseHas('vendor_company_staff', [
            'id' => $membership->id, 'status' => 'revoked', 'invitation_version' => 2,
        ]);
    }

    public function test_private_grants_and_hold_history_recheck_current_admin(): void
    {
        [$admin, , , , $membership] = $this->fixture();
        $this->actingAs($admin, 'web');
        DB::table('users')->where('id', $admin->id)
            ->update(['account_status' => 'suspended']);

        $this->getJson('/api/admin/permission-grants')->assertForbidden();
        $this->getJson('/api/admin/permission-grants/'.$membership->id.'/revocations')
            ->assertForbidden();

        DB::table('users')->where('id', $admin->id)
            ->update(['account_status' => 'active', 'auth_epoch' => 1]);
        $this->getJson('/api/admin/permission-grants')->assertStatus(409);
        $this->getJson('/api/admin/permission-grants/'.$membership->id.'/revocations')
            ->assertStatus(409);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_malformed_grants_cannot_authorize_company_reads_or_appear_in_staff_picker(): void
    {
        [$admin, $owner, $staff, $company, $membership] = $this->fixture();
        $url = '/api/vendor-ops/companies/'.$company->id;
        foreach ([
            '{"0":"company.read"}',
            '["company.read","company.read"]',
            '["company.read","PRIVATE-UNRECOGNIZED"]',
            '["company.read",1]',
            '["company.read",null]',
            '"company.read"',
            '[]',
        ] as $malformed) {
            DB::table('vendor_company_staff')->where('id', $membership->id)->update(['permissions' => $malformed]);
            $this->actingAs($staff)->getJson($url)->assertNotFound();
            $this->getJson('/api/vendor-ops/companies')->assertOk()->assertJsonPath('total', 0);
            $this->actingAs($owner)->getJson($url)->assertOk();
            $this->actingAs($admin)->getJson('/api/admin/permission-grants')->assertOk()
                ->assertJsonPath('data.0.permissions_integrity', $malformed === '[]')
                ->assertJsonCount(0, 'data.0.permissions')->assertDontSee('PRIVATE-UNRECOGNIZED');
        }

        DB::table('vendor_company_staff')->where('id', $membership->id)->update([
            'permissions' => '{"0":"company.read"}', 'status' => 'invited',
        ]);
        $this->actingAs($staff)->getJson('/api/vendor-ops/staff-invitations')->assertOk()->assertJsonPath('total', 0);
        $this->postJson('/api/vendor-ops/staff-invitations/'.$membership->id.'/accept', ['expected_version' => 1])
            ->assertConflict();
        $this->assertDatabaseHas('vendor_company_staff', ['id' => $membership->id, 'status' => 'invited', 'invitation_version' => 1]);

        // Repair the corrupt invitation using the existing owner workflow;
        // even identical-looking object contents require fresh staff consent.
        $this->actingAs($owner)->patchJson($url.'/staff/'.$membership->id.'/permissions', [
            'expected_version' => 1, 'permissions' => ['company.read'],
        ])->assertOk()->assertJsonPath('invitation_version', 2)->assertJsonPath('requires_acceptance', true);
        $this->actingAs($staff)->getJson($url)->assertNotFound();
        $this->getJson('/api/vendor-ops/staff-invitations')->assertOk()->assertJsonPath('total', 1);
        $this->postJson('/api/vendor-ops/staff-invitations/'.$membership->id.'/accept', ['expected_version' => 2])->assertOk();
        $this->getJson($url)->assertOk();
        $this->getJson('/api/vendor-ops/companies')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_staff_workflow_rechecks_current_account_authority_before_disclosure_or_mutation(): void
    {
        [, $owner, $staff, $company, $membership] = $this->fixture('invited');
        $url = '/api/vendor-ops/companies/'.$company->id;
        $grant = $url.'/staff/'.$membership->id;
        $invite = '/api/vendor-ops/staff-invitations/'.$membership->id.'/accept';
        $this->actingAs($owner, 'web');
        DB::table('users')->where('id', $owner->id)->increment('auth_epoch');

        $this->getJson('/api/vendor-ops/companies')->assertConflict();
        $this->getJson($url)->assertConflict();
        $this->getJson($url.'/staff')->assertConflict();
        $this->postJson($url.'/staff', [
            'email' => 'unknown@example.test', 'permissions' => ['company.read'],
        ])->assertConflict();
        $this->patchJson($grant.'/permissions', [
            'expected_version' => 1, 'permissions' => ['charging.read'],
        ])->assertConflict();
        $this->deleteJson($grant)->assertConflict();

        $this->actingAs($staff, 'web');
        DB::table('users')->where('id', $staff->id)->increment('auth_epoch');
        $this->getJson('/api/vendor-ops/staff-invitations')->assertConflict();
        $this->postJson($invite, ['expected_version' => 1])->assertConflict();
        $this->assertDatabaseHas('vendor_company_staff', [
            'id' => $membership->id, 'status' => 'invited', 'invitation_version' => 1,
        ]);
        $this->assertDatabaseCount('audit_events', 0);

        $this->actingAs($staff->fresh(), 'web');
        $this->getJson('/api/vendor-ops/staff-invitations')
            ->assertOk()->assertJsonPath('total', 1)->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($invite, ['expected_version' => 1])->assertOk();
        $this->getJson($url)->assertOk();
        $this->actingAs($owner->fresh(), 'web')->getJson($url.'/staff')
            ->assertOk()->assertJsonPath('data.0.permissions_integrity', true)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_new_staff_invites_are_bound_to_exact_mailbox_and_reissue_requires_new_consent(): void
    {
        [, $owner, $staff, $company, $legacy] = $this->fixture();
        $legacy->delete();
        $url = '/api/vendor-ops/companies/'.$company->id.'/staff';
        $payload = ['email' => $staff->email, 'permissions' => ['company.read']];
        $this->actingAs($owner)->postJson($url, $payload)->assertAccepted();
        $member = VendorCompanyStaff::where('company_id', $company->id)->where('user_id', $staff->id)->sole();
        $this->assertNotNull($member->invited_email_digest);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.0.invited_email_digest');
        $this->postJson($url, $payload)->assertAccepted();
        $this->assertSame(1, $member->fresh()->invitation_version);
        $accept = '/api/vendor-ops/staff-invitations/'.$member->id.'/accept';
        $this->actingAs($staff)->getJson('/api/vendor-ops/staff-invitations')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonMissingPath('data.0.invited_email_digest');
        $staff->forceFill(['email' => 'staff-new-mailbox@example.test', 'email_verified_at' => now()])->save();
        $this->actingAs($staff->fresh())->getJson('/api/vendor-ops/staff-invitations')->assertOk()->assertJsonPath('total', 0);
        $this->postJson($accept, ['expected_version' => 1])->assertConflict();
        $this->assertSame('invited', $member->fresh()->status);
        $this->actingAs($owner)->postJson($url, $payload)->assertAccepted();
        $this->assertSame(1, $member->fresh()->invitation_version);
        $this->postJson($url, ['email' => $staff->email, 'permissions' => ['company.read']])->assertAccepted();
        $this->assertSame(2, $member->fresh()->invitation_version);
        $this->actingAs($staff->fresh())->postJson($accept, ['expected_version' => 1])->assertConflict();
        $this->postJson($accept, ['expected_version' => 2])->assertOk()->assertJsonMissingPath('invited_email_digest');
        $this->getJson('/api/vendor-ops/companies/'.$company->id)->assertOk();
        $this->assertSame(2, DB::table('audit_events')->where('action', 'vendor_ops.staff.invited')->count());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'vendor_ops.staff.accepted')->count());
    }

    public function test_owner_staff_directory_redacts_invalid_permissions_without_preventing_repair(): void
    {
        [, $owner, , $company, $membership] = $this->fixture();
        $url = '/api/vendor-ops/companies/'.$company->id.'/staff';
        DB::table('vendor_company_staff')->where('id', $membership->id)->update([
            'permissions' => '["company.read","PRIVATE-INVALID-SCOPE"]',
        ]);
        $this->actingAs($owner)->getJson($url)->assertOk()
            ->assertJsonPath('data.0.permissions_integrity', false)
            ->assertJsonCount(0, 'data.0.permissions')->assertDontSee('PRIVATE-INVALID-SCOPE');
        $this->getJson($url.'?page=100001')->assertUnprocessable();
        $this->patchJson($url.'/'.$membership->id.'/permissions', [
            'expected_version' => 1, 'permissions' => ['company.read'],
        ])->assertOk()->assertJsonPath('requires_acceptance', true);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.permissions_integrity', true)
            ->assertJsonPath('data.0.status', 'invited');
    }

    public function test_delegation_review_distinguishes_stored_scopes_from_current_account_evidence(): void
    {
        [$admin, , $staff, , $membership] = $this->fixture();
        $url = '/api/admin/permission-grants';
        $this->actingAs($admin)->getJson($url)->assertOk()
            ->assertJsonPath('data.0.delegation_review', 'stored_scopes_present')
            ->assertJsonPath('data.0.permissions_integrity', true)
            ->assertJsonPath('data.0.user.email_verified', true);

        $staff->forceFill(['email_verified_at' => null])->save();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.delegation_review', 'email_unverified')
            ->assertJsonPath('data.0.user.email_verified', false);
        $staff->forceFill(['account_status' => 'suspended'])->save();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.delegation_review', 'inactive_account');
        $staff->forceFill(['account_status' => 'active', 'email_verified_at' => now()])->save();

        $membership->update(['permissions' => ['company.read', 'PRIVATE-MALFORMED-SCOPE']]);
        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.delegation_review', 'not_evaluable')
            ->assertJsonPath('data.0.permissions_integrity', false)
            ->assertJsonCount(0, 'data.0.permissions');
        $this->assertStringNotContainsString('PRIVATE-MALFORMED-SCOPE', $response->getContent());

        // Invalid legacy evidence must not obstruct placing an emergency hold.
        $this->postJson($url.'/'.$membership->id.'/revoke', $this->payload())->assertOk();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.delegation_review', 'held')
            ->assertJsonPath('data.0.permissions_integrity', false);
        $this->assertDatabaseCount('admin_permission_revocations', 1);
    }
}
