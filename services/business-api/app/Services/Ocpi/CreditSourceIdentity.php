<?php

namespace App\Services\Ocpi;

use App\Models\OcpiRecord;
use Throwable;

/** Shared source identity comparison, not permission to issue a credit or refund. */
final class CreditSourceIdentity
{
    public function matches(OcpiRecord $credit, OcpiRecord $original): bool
    {
        try {
            $integrity = app(StoredSourceIntegrity::class);
            if ($credit->module !== 'cdrs' || $original->module !== 'cdrs'
                || $credit->id === $original->id || $credit->ocpi_provider_id !== $original->ocpi_provider_id
                || $credit->country_code !== $original->country_code || $credit->party_id !== $original->party_id
                || ! $integrity->consistent($credit) || ! $integrity->consistent($original)) {
                return false;
            }
            $left = $credit->normalized;
            $right = $original->normalized;
            if (($left['credit'] ?? false) !== true || ($right['credit'] ?? false) !== false
                || ($left['credit_reference_id'] ?? null) !== $original->external_id) {
                return false;
            }
            foreach (['session_id', 'currency', 'location_id', 'evse_uid', 'connector_id'] as $field) {
                $value = $left[$field] ?? null;
                if (! is_string($value) || $value === '' || $value !== ($right[$field] ?? null)) {
                    return false;
                }
            }
            $normalizer = app(RecordNormalizer::class);
            $creditRaw = $credit->payload;
            $originalRaw = $original->payload;
            foreach (['cdr_token', 'authorization_reference'] as $field) {
                if ($normalizer->hash([$field => $creditRaw[$field] ?? null])
                    !== $normalizer->hash([$field => $originalRaw[$field] ?? null])) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
