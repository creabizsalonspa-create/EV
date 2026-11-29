<?php

namespace App\Services\Ocpi;

/** Canonical internal review request identity; not a legal signature. */
final class ContractReviewPayload
{
    public static function digest(string $decision, ?string $reference, ?string $evidence, ?string $until, int $previousRevision, string $reason): string
    {
        return hash('sha256', json_encode([
            $decision, $reference, $evidence, $until, $previousRevision, $reason,
        ], JSON_THROW_ON_ERROR));
    }

    /** Verify the recorded payload after the caller decrypts its audit note. */
    public static function matches(object $row, string $reason): bool
    {
        if (! in_array($row->decision ?? null, ['review', 'revoke'], true)
            || ! isset($row->revision) || ! is_numeric($row->revision)
            || (string) (int) $row->revision !== (string) $row->revision
            || (int) $row->revision < 1 || (int) $row->revision > 2147483647
            || ! is_string($row->payload_hash ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $row->payload_hash) !== 1) {
            return false;
        }
        foreach (['reference_id', 'evidence_sha256', 'valid_until'] as $field) {
            if (($row->$field ?? null) !== null && ! is_string($row->$field)) {
                return false;
            }
        }

        return hash_equals($row->payload_hash, self::digest(
            $row->decision, $row->reference_id ?? null, $row->evidence_sha256 ?? null,
            $row->valid_until ?? null, (int) $row->revision - 1, $reason
        ));
    }
}
