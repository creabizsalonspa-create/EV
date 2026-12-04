<?php

namespace App\Services\Ocpi;

use App\Models\OcpiProvider;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Opt-in administrative authorization gate, not a runtime protocol gate. */
final class ContractAuthorizationGate
{
    public static function required(): bool
    {
        return config('ocpi.contract_review_authorization_required') === true;
    }

    /** Called with owner and provider locked by the administrative caller. */
    public static function permits(OcpiProvider $provider, User $owner): bool
    {
        if (! self::required()) {
            return true;
        }
        $row = DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
            ->orderByDesc('revision')->first();

        return self::validReview($row, $provider, $owner, CarbonImmutable::now('UTC'));
    }

    /** In-memory evidence fingerprint for new negotiation only. A policy
     * toggle or replacement review retires an incomplete negotiation. */
    public static function negotiationAuthority(OcpiProvider $provider): ?string
    {
        if (! self::required()) {
            return null;
        }
        $owner = User::find($provider->owner_id);
        $row = DB::table('ocpi_partner_contract_reviews')->where('provider_id', $provider->id)
            ->orderByDesc('revision')->first();
        if (! $owner || ! self::validReview($row, $provider, $owner, CarbonImmutable::now('UTC'))) {
            throw new OcpiException('A current internal contract review is required for negotiation.');
        }

        return hash('sha256', json_encode([
            $provider->id, $provider->owner_id, $provider->connection_key,
            $row->revision, $row->reviewer_id, $row->reference_id,
            $row->evidence_sha256, $row->valid_until, $row->payload_hash,
        ], JSON_THROW_ON_ERROR));
    }

    /** Capture the same evidence for credential establishment/rotation.
     * Unregister is cleanup and intentionally retains existing authority. */
    public static function credentialAuthority(OcpiProvider $provider, string $action): ?string
    {
        if ($action === 'unregister') {
            return null;
        }
        try {
            return self::negotiationAuthority($provider);
        } catch (OcpiException) {
            abort(409, 'A current internal contract review is required for credential establishment or rotation.');
        }
    }

    public static function assertCredentialAuthority(OcpiProvider $provider, string $action, ?string $expected): void
    {
        abort_unless(self::credentialAuthority($provider, $action) === $expected, 409,
            'Internal contract evidence changed; credential exchange was fenced.');
    }

    /** Apply the same latest-review predicate before SQL pagination. */
    public static function constrainPublic(Builder $providers): Builder
    {
        if (! self::required()) {
            return $providers;
        }
        $at = CarbonImmutable::now('UTC');
        $driver = $providers->getModel()->getConnection()->getDriverName();

        // Encrypted audit notes cannot be authenticated by a SQL regex.
        // Stream only latest, structurally eligible reviews and admit intact
        // provider identities before location pagination. Never emit notes
        // or count a rejected provider's locations in public totals.
        $candidates = DB::table('ocpi_partner_contract_reviews as candidate')
            ->join('ocpi_providers as provider', 'provider.id', '=', 'candidate.provider_id')
            ->join('users as owner', 'owner.id', '=', 'provider.owner_id')
            ->where('provider.authorized', true)
            ->where('owner.role', 'vendor')->where('owner.account_status', 'active')
            ->whereColumn('candidate.owner_id', 'provider.owner_id')
            ->whereColumn('candidate.connection_key', 'provider.connection_key')
            ->where('candidate.decision', 'review')
            ->whereBetween('candidate.valid_until', [$at->toDateString(), $at->addYears(3)->toDateString()])
            ->whereNotExists(function ($newer) {
                $newer->selectRaw('1')->from('ocpi_partner_contract_reviews as newer')
                    ->whereColumn('newer.provider_id', 'candidate.provider_id')
                    ->whereColumn('newer.revision', '>', 'candidate.revision');
            })
            ->select('candidate.*');
        // Bind the final SQL selection to the exact verified review, not
        // merely its provider. A concurrent replacement or same-row edit
        // must not inherit the preceding review's application-level proof.
        $fields = ['id', 'provider_id', 'owner_id', 'reviewer_id', 'connection_key',
            'revision', 'decision', 'reference_id', 'evidence_sha256', 'valid_until',
            'payload_hash', 'reason_ciphertext'];
        $eligible = [];
        foreach ($candidates->lazyById(250, 'candidate.id', 'id') as $candidate) {
            if (self::intactReviewPayload($candidate)) {
                $snapshot = [];
                foreach ($fields as $field) {
                    $snapshot[$field] = (string) $candidate->{$field};
                }
                $eligible[] = $snapshot;
            }
        }
        if ($eligible === [] || ! in_array($driver, ['sqlite', 'pgsql'], true)) {
            return $providers->whereRaw('1 = 0');
        }
        // One bound JSON parameter avoids a variable-count limit or a deep
        // OR expression for large provider sets. No decrypted note is sent.
        $snapshots = json_encode($eligible, JSON_THROW_ON_ERROR);

        return $providers->whereExists(function ($review) use ($at, $driver, $fields, $snapshots) {
            $review->selectRaw('1')->from('ocpi_partner_contract_reviews as review')
                ->whereColumn('review.provider_id', 'ocpi_providers.id')
                ->whereColumn('review.owner_id', 'ocpi_providers.owner_id')
                ->whereColumn('review.connection_key', 'ocpi_providers.connection_key')
                ->where('review.decision', 'review')
                ->whereBetween('review.valid_until', [$at->toDateString(), $at->addYears(3)->toDateString()])
                ->whereNotExists(function ($newer) {
                    $newer->selectRaw('1')->from('ocpi_partner_contract_reviews as newer')
                        ->whereColumn('newer.provider_id', 'review.provider_id')
                        ->whereColumn('newer.revision', '>', 'review.revision');
                });
            $predicates = array_map(static fn ($field) => 'CAST(review.'.$field.' AS TEXT) = '.
                ($driver === 'pgsql' ? "(verified.value->>'".$field."')" : "json_extract(verified.value, '$.".$field."')"), $fields);
            $verifiedRows = $driver === 'pgsql'
                ? 'jsonb_array_elements(CAST(? AS jsonb)) AS verified(value)'
                : 'json_each(?) AS verified';
            $review->whereRaw('EXISTS (SELECT 1 FROM '.$verifiedRows.' WHERE '.implode(' AND ', $predicates).')', [$snapshots]);
            if ($driver === 'pgsql') {
                $review->whereRaw('review.reference_id ~ ?', ['^[A-Za-z0-9][A-Za-z0-9_.-]{5,119}$'])
                    ->whereRaw('review.evidence_sha256 ~ ?', ['^[a-f0-9]{64}$']);
            } elseif ($driver === 'sqlite') {
                $review->whereRaw("date(review.valid_until, '+0 days') = review.valid_until")
                    ->whereRaw("length(review.reference_id) BETWEEN 6 AND 120 AND substr(review.reference_id, 1, 1) GLOB '[A-Za-z0-9]' AND review.reference_id NOT GLOB '*[^A-Za-z0-9_.-]*'")
                    ->whereRaw("length(review.evidence_sha256) = 64 AND review.evidence_sha256 NOT GLOB '*[^a-f0-9]*'");
            } else {
                $review->whereRaw('1 = 0');
            }
        });
    }

    public static function validReview(?object $row, OcpiProvider $provider, User $owner, CarbonImmutable $at): bool
    {
        if (! $row || (int) $provider->owner_id !== (int) $owner->id
            || (int) $row->owner_id !== (int) $owner->id
            || $owner->role !== 'vendor' || $owner->account_status !== 'active'
            || $row->connection_key !== $provider->connection_key || $row->decision !== 'review'
            || ! is_string($row->reference_id) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{5,119}$/D', $row->reference_id)
            || ! is_string($row->evidence_sha256) || ! preg_match('/^[a-f0-9]{64}$/D', $row->evidence_sha256)) {
            return false;
        }
        $date = $row->valid_until;

        return is_string($date)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $date >= $at->toDateString()
            && $date <= $at->addYears(3)->toDateString()
            && self::intactReviewPayload($row);
    }

    /** The append-only decision digest binds the recorded review fields and
     * original encrypted note. A syntactically valid replacement is not an
     * approved review. The public discovery filter and new operational grants
     * both require this application-level integrity check. */
    public static function intactReviewPayload(object $row): bool
    {
        if ((int) $row->revision < 1 || ! is_string($row->payload_hash)
            || ! preg_match('/^[a-f0-9]{64}$/D', $row->payload_hash)) {
            return false;
        }
        try {
            $reason = Crypt::decryptString($row->reason_ciphertext);
            $expected = hash('sha256', json_encode([
                $row->decision, $row->reference_id, $row->evidence_sha256,
                $row->valid_until, (int) $row->revision - 1, $reason,
            ], JSON_THROW_ON_ERROR));

            return hash_equals($row->payload_hash, $expected);
        } catch (\Throwable) {
            return false;
        }
    }
}
