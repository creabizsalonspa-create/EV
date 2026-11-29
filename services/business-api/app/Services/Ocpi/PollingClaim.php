<?php

namespace App\Services\Ocpi;

use DateTimeImmutable;
use DateTimeInterface;

/** A scheduled GET lease is bound to one durable claim and its original clock. */
final class PollingClaim
{
    public const LEASE_SECONDS = 1800;

    public static function live(mixed $claimed, DateTimeInterface $now): bool
    {
        $start = StoredSourceTimestamp::parse($claimed);
        $cutoff = DateTimeImmutable::createFromInterface($now)->modify('-'.self::LEASE_SECONDS.' seconds');

        return $start !== null && $start <= $now && $start > $cutoff;
    }

    public static function current(object $original, object $plan, ?object $run, string $id, DateTimeInterface $now): bool
    {
        return $run !== null
            && ($plan->active_run ?? null) === $id && ($run->id ?? null) === $id
            && (string) ($run->plan_id ?? '') === (string) $plan->id
            && (string) ($run->plan_revision ?? '') === (string) $original->revision
            && ($run->state ?? null) === 'claimed'
            && ($run->completed_at ?? null) === null
            && ($run->counts ?? null) === null
            && ($run->result_code ?? null) === null
            && self::live($original->claimed_at ?? null, $now)
            && is_string($original->claimed_at)
            && StoredSourceTimestamp::matches($plan->claimed_at ?? null, $original->claimed_at)
            && StoredSourceTimestamp::matches($run->started_at ?? null, $original->claimed_at);
    }
}
