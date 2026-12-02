<?php

namespace App\Services\VendorOps;

use App\Models\User;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorCompanyStaff;
use App\Security\AdminTransactionAuthority;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class VendorAccess
{
    public const PERMISSIONS = ['company.read', 'inventory.read', 'inventory.write', 'charging.read'];

    /**
     * Decode the original JSON rather than Eloquent's associative cast:
     * numeric-key JSON objects, scalars and unknown/duplicate scopes must
     * not become an apparently valid delegated permission set.
     */
    public static function storedPermissions(VendorCompanyStaff $membership): ?array
    {
        $raw = $membership->getRawOriginal('permissions');
        if (! is_string($raw) || strlen($raw) > 4096) {
            return null;
        }
        try {
            $scopes = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($scopes) || count($scopes) > count(self::PERMISSIONS)) {
            return null;
        }
        $seen = [];
        foreach ($scopes as $scope) {
            if (! is_string($scope) || ! in_array($scope, self::PERMISSIONS, true) || isset($seen[$scope])) {
                return null;
            }
            $seen[$scope] = true;
        }

        return $scopes;
    }

    public static function invitationMailbox(User $recipient): string
    {
        return hash_hmac('sha256', 'vendor-staff-invitation:'.$recipient->id.':'.$recipient->email, (string) config('app.key'));
    }

    public static function invitationMatchesMailbox(VendorCompanyStaff $grant, User $recipient): bool
    {
        // Pre-migration grants retain their account-based acceptance path.
        // New invitations cannot follow an account into a different mailbox.
        return $grant->invited_email_digest === null
            || hash_equals($grant->invited_email_digest, self::invitationMailbox($recipient));
    }

    /** Caller must keep this account lock through the staff operation. */
    public static function currentStaffActor(User $snapshot): User
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Staff authority requires an active transaction.');
        }
        if ($snapshot->role === 'admin') {
            return AdminTransactionAuthority::requireCurrent($snapshot);
        }
        abort_unless($snapshot->account_status === 'active' && in_array($snapshot->role, ['customer', 'vendor'], true), 403);
        $actor = User::whereKey($snapshot->id)->lockForUpdate()->firstOrFail();
        abort_unless($actor->account_status === 'active', 403);
        abort_unless($actor->role === $snapshot->role
            && (int) $actor->auth_epoch === (int) $snapshot->auth_epoch
            && hash_equals((string) $actor->password, (string) $snapshot->password),
            409, 'Account authority changed; sign in again.');

        return $actor;
    }

    /** Restrict the staff company picker before pagination, on both supported databases. */
    public static function whereValidNonemptyPermissions(Builder $query): Builder
    {
        $column = 'vendor_company_staff.permissions';
        $driver = $query->getConnection()->getDriverName();
        $slots = implode(', ', array_fill(0, count(self::PERMISSIONS), '?'));
        $sql = match ($driver) {
            'pgsql' => "jsonb_typeof({$column}::jsonb) = 'array' "
                ."AND octet_length({$column}::text) <= 4096 "
                .'AND (SELECT COUNT(*) BETWEEN 1 AND 4 AND COUNT(*) = COUNT(DISTINCT p.value) '
                ."AND COUNT(*) = COUNT(CASE WHEN jsonb_typeof(p.value) = 'string' AND p.value #>> '{}' IN ({$slots}) THEN 1 END) "
                ."FROM jsonb_array_elements(CASE WHEN jsonb_typeof({$column}::jsonb) = 'array' "
                ."THEN {$column}::jsonb ELSE '[]'::jsonb END) AS p(value))",
            'sqlite' => "CASE WHEN json_valid({$column}) THEN "
                ."json_type({$column}) = 'array' AND length(CAST({$column} AS BLOB)) <= 4096 "
                .'AND (SELECT COUNT(*) BETWEEN 1 AND 4 AND COUNT(*) = COUNT(DISTINCT p.value) '
                ."AND COUNT(*) = COUNT(CASE WHEN p.type = 'text' AND p.value IN ({$slots}) THEN 1 END) "
                ."FROM json_each({$column}) AS p) ELSE 0 END",
            default => throw new \LogicException('Unsupported delegated permission database.'),
        };

        return $query->whereRaw('('.$sql.')', self::PERMISSIONS);
    }

    /** UI hints only; mutation handlers still enforce current permissions. */
    public function capabilities(User $actor, VendorCompany $company): array
    {
        $owner = $company->owner_id === $actor->id;
        $reviewer = $actor->role === 'admin';
        // An invitation addressed to an unverified mailbox is not proof
        // that the account holder owns that address. Never expose delegated
        // capabilities until the invited account verifies its email.
        $permissions = $owner || $reviewer
            ? self::PERMISSIONS
            : ($actor->hasVerifiedEmail()
                ? (VendorCompanyStaff::where('company_id', $company->id)
                    ->where('user_id', $actor->id)->where('status', 'active')
                    ->whereNull('admin_revoked_at')->first())
                : []);

        if ($permissions instanceof VendorCompanyStaff) {
            $permissions = self::storedPermissions($permissions) ?? [];
        }
        $permissions ??= [];

        return ['owner' => $owner, 'reviewer' => $reviewer, 'company_read' => in_array('company.read', $permissions, true),
            'inventory_read' => in_array('inventory.read', $permissions, true), 'inventory_write' => in_array('inventory.write', $permissions, true),
            'charging_read' => in_array('charging.read', $permissions, true),
            'private_evidence' => $owner || $reviewer, 'inventory_operational' => $company->status === 'approved' && $this->licenseValid($company)];
    }

    public function require(User $actor, VendorCompany $company, string $permission = 'company.read'): void
    {
        if ($actor->role === 'admin' || $company->owner_id === $actor->id) {
            return;
        }
        abort_unless($actor->hasVerifiedEmail(), 404);
        $membership = VendorCompanyStaff::where('company_id', $company->id)->where('user_id', $actor->id)->where('status', 'active')->whereNull('admin_revoked_at')->lockForUpdate()->first();
        abort_unless($membership && in_array($permission, self::storedPermissions($membership) ?? [], true), 404);
    }

    public function owner(User $actor, VendorCompany $company): void
    {
        abort_unless($company->owner_id === $actor->id, 404);
    }

    public function operational(VendorCompany $company): void
    {
        abort_unless($company->status === 'approved', 409, 'Company is not approved for inventory operations.');
        abort_unless($this->licenseValid($company), 409, 'Company license has expired.');
    }

    public function licenseValid(VendorCompany $company, ?string $timezone = null): bool
    {
        $timezone ??= DB::table('regions')->where('country', $company->country)->value('timezone');
        // Invalid/blank timezone configuration must never silently fall
        // back to the PHP server timezone and authorize charger operations.
        // Align this authority check with the Admin KYC unknown-date queue.
        if (! is_string($timezone)
            || ($timezone !== 'UTC' && ! str_contains($timezone, '/'))
            || ! in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)
            || ! $company->license_expires_on) {
            return false;
        }

        // A license expires at the end of its configured country-local
        // calendar day. Invalid historical dates remain ineligible.
        try {
            return CarbonImmutable::createFromFormat(
                '!Y-m-d', $company->license_expires_on->format('Y-m-d'), $timezone
            )->endOfDay()->isFuture();
        } catch (\Throwable) {
            return false;
        }
    }

    public function audit(User $actor, string $action, int $subject): void
    {
        DB::table('audit_events')->insert(['actor_id' => $actor->id, 'action' => 'vendor_ops.'.$action, 'subject' => (string) $subject, 'created_at' => now()]);
    }
}
