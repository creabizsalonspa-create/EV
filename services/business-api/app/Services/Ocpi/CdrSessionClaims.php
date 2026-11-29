<?php

namespace App\Services\Ocpi;

use App\Models\OcpiProvider;
use App\Models\OcpiRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Indexes immutable CDR source identity. It does not approve any financial operation. */
final class CdrSessionClaims
{
    public const BACKFILL_LIMIT = 100;

    public function __construct(private StoredSourceIntegrity $integrity) {}

    public static function metadata(mixed $sessionId, string $sourceHash): array
    {
        return [
            'cdr_session_claim_key' => self::key($sessionId),
            'cdr_session_claim_source_hash' => $sourceHash,
        ];
    }

    private static function key(mixed $sessionId): string
    {
        // Retain the conservative historical handling for missing or unusable links.
        return hash('sha256', is_string($sessionId) && $sessionId !== '' && strlen($sessionId) <= 64
            ? "linked\0".$sessionId : 'unlinked');
    }

    /** Typed, exact source projection, independently indexed on both supported databases. */
    public static function projectionExpression(string $driver): string
    {
        return match ($driver) {
            'sqlite' => "CASE WHEN json_valid(normalized) THEN CASE WHEN json_type(normalized, '$.session_id') = 'text' AND length(CAST(json_extract(normalized, '$.session_id') AS BLOB)) BETWEEN 1 AND 64 THEN json_extract(normalized, '$.session_id') END END COLLATE BINARY",
            'pgsql' => "CASE WHEN jsonb_typeof(normalized::jsonb->'session_id') = 'string' AND octet_length(normalized::jsonb->>'session_id') BETWEEN 1 AND 64 THEN normalized::jsonb->>'session_id' END COLLATE \"C\"",
            default => throw new InvalidArgumentException('Unsupported CDR claim index database.'),
        };
    }

    public function findings(OcpiRecord $cdr, string $sessionId): array
    {
        $scope = OcpiRecord::query()->where('ocpi_provider_id', $cdr->ocpi_provider_id)->whereRaw("module = 'cdrs'")
            ->where('country_code', $cdr->country_code)->where('party_id', $cdr->party_id);
        $hasUnindexed = (clone $scope)->where(fn ($query) => $query->whereNull('cdr_session_claim_key')
            ->orWhereNull('cdr_session_claim_source_hash')->orWhereColumn('cdr_session_claim_source_hash', '<>', 'content_hash'))->exists();
        if ($hasUnindexed) {
            // Keep the original bounded review until this party has complete
            // source-verified indexing, including records created before this change.
            $rows = $scope->orderByDesc('id')->limit(1001)->get();
            $findings = $rows->count() > 1000 ? ['history_exceeds_comparison_limit'] : [];
            // A failed source verification/backfill cannot become a clean
            // verdict merely because the bounded legacy history is small.
            if ($rows->count() <= 1000 && $rows->contains(fn (OcpiRecord $row) => ! $this->integrity->consistent($row))) {
                $findings[] = 'history_contains_unverified_cdr_claims';
            }
            $claims = $rows->map(fn (OcpiRecord $row) => $row->normalized);
            if ($claims->contains(fn ($claim) => self::key($claim['session_id'] ?? null) === self::key(null))) {
                $findings[] = 'history_contains_unlinked_cdrs';
            }
            if ($claims->filter(fn ($claim) => ($claim['session_id'] ?? null) === $sessionId)->count() > 1) {
                $findings[] = 'multiple_cdrs_for_session';
            }

            return $findings;
        }

        $findings = [];
        $unlinked = self::key(null);
        $claimKey = self::key($sessionId);
        $projection = self::projectionExpression($cdr->getConnection()->getDriverName());
        if ((clone $scope)->where(fn ($query) => $query->where('cdr_session_claim_key', $unlinked)
            ->orWhereRaw("($projection) IS NULL"))->exists()) {
            $findings[] = 'history_contains_unlinked_cdrs';
        }
        // Use either independent lookup: a wrong key cannot hide a matching
        // projection, and a wrong projection cannot hide a matching key.
        $candidates = (clone $scope)->where(fn ($query) => $query->where('cdr_session_claim_key', $claimKey)
            ->orWhereRaw("($projection) = ?", [$sessionId]))->orderBy('id')->limit(2)->get();
        if ($candidates->count() > 1) {
            $findings[] = 'multiple_cdrs_for_session';
        }
        if ($candidates->isEmpty() || $candidates->contains(fn (OcpiRecord $row) =>
            ! $this->integrity->consistent($row)
            || $row->cdr_session_claim_key !== $claimKey
            || ($row->normalized['session_id'] ?? null) !== $sessionId)) {
            $findings[] = 'history_contains_unverified_cdr_claims';
        }

        return $findings;
    }

    /**
     * Caller holds the provider lock used by ingress and backfill.
     * Complete index: inspect at most two independent identity candidates.
     * Legacy history: preserve the bounded full-source comparison.
     * Null means incomplete/ambiguous evidence, never permission to bill.
     */
    public function roamingCandidates(OcpiRecord $session, int $floor): ?Collection
    {
        $sessionId = $session->external_id;
        $scope = OcpiRecord::query()->where('ocpi_provider_id', $session->ocpi_provider_id)
            ->whereRaw("module = 'cdrs'")->where('country_code', $session->country_code)
            ->where('party_id', $session->party_id);
        $hasUnindexed = (clone $scope)->where(fn ($query) => $query->whereNull('cdr_session_claim_key')
            ->orWhereNull('cdr_session_claim_source_hash')->orWhereColumn('cdr_session_claim_source_hash', '<>', 'content_hash'))->exists();
        if ($hasUnindexed) {
            $rows = (clone $scope)->where('id', '>', $floor)->orderByDesc('id')->limit(1001)->get();

            return $rows->count() > 1000 ? null : $rows;
        }
        $projection = self::projectionExpression($session->getConnection()->getDriverName());
        $key = self::key($sessionId);
        $rows = (clone $scope)->where(fn ($query) => $query->where('cdr_session_claim_key', $key)
            ->orWhereRaw("($projection) = ?", [$sessionId]))->orderBy('id')->limit(2)->get();
        if ($rows->count() > 1) {
            return null;
        }
        $candidate = $rows->first();
        if ($candidate !== null && ($candidate->id <= $floor || ! $this->integrity->consistent($candidate)
            || $candidate->cdr_session_claim_key !== $key
            || ($candidate->normalized['session_id'] ?? null) !== $sessionId)) {
            return null;
        }

        return $rows;
    }

    public function backfill(int $providerId, int $after, int $limit): array
    {
        if ($providerId < 1 || $after < 0 || $limit < 1 || $limit > self::BACKFILL_LIMIT) {
            throw new InvalidArgumentException('Invalid bounded CDR claim indexing scope.');
        }

        return DB::transaction(function () use ($providerId, $after, $limit) {
            OcpiProvider::whereKey($providerId)->lockForUpdate()->firstOrFail(['id']);
            $rows = OcpiRecord::where('ocpi_provider_id', $providerId)->where('module', 'cdrs')
                ->where('id', '>', $after)->orderBy('id')->limit($limit + 1)->lockForUpdate()->get();
            $report = ['indexed' => 0, 'unchanged' => 0, 'requires_review' => 0, 'next_after_id' => null];
            foreach ($rows->take($limit) as $row) {
                if (! $this->integrity->consistent($row)) {
                    if ($row->cdr_session_claim_key !== null || $row->cdr_session_claim_source_hash !== null) {
                        DB::table('ocpi_records')->where('id', $row->id)->update([
                            'cdr_session_claim_key' => null, 'cdr_session_claim_source_hash' => null,
                        ]);
                    }
                    $report['requires_review']++;

                    continue;
                }
                $metadata = self::metadata($row->normalized['session_id'] ?? null, $row->content_hash);
                if ($metadata === $row->only(array_keys($metadata))) {
                    $report['unchanged']++;

                    continue;
                }
                // Update index metadata only. Preserve immutable source bytes,
                // normalized payload, receipts and the original update time.
                DB::table('ocpi_records')->where('id', $row->id)->update($metadata);
                $report['indexed']++;
            }
            if ($rows->count() > $limit) {
                $report['next_after_id'] = $rows[$limit - 1]->id;
            }

            return $report;
        }, 3);
    }
}
