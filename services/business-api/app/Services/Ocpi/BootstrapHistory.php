<?php

namespace App\Services\Ocpi;

use Illuminate\Support\Facades\DB;

/** Durable per-provider bootstrap retirement; never store the original secret. */
final class BootstrapHistory
{
    public function used(int $provider, string $digest): bool
    {
        return DB::table('ocpi_bootstrap_history')->where('provider_id', $provider)
            ->where('bootstrap_hash', $digest)->exists();
    }

    /** Preserve an existing link's last known digest before replacing it.
     * Also covers restored/imported legacy links after the migration ran. */
    public function preserve(int $provider, ?object $link): void
    {
        if ($link === null) {
            return;
        }
        abort_unless(is_string($link->bootstrap_hash)
            && preg_match('/^[a-f0-9]{64}$/D', $link->bootstrap_hash), 409,
            'Existing bootstrap receipt requires reconciliation.');
        if (! $this->used($provider, $link->bootstrap_hash)) {
            DB::table('ocpi_bootstrap_history')->insert([
                'provider_id' => $provider, 'bootstrap_hash' => $link->bootstrap_hash,
                'retired_at' => $link->updated_at ?? now(),
            ]);
        }
    }

    /** Called under the provider lock, before creating a new generation. */
    public function claim(int $provider, string $digest): void
    {
        abort_if($this->used($provider, $digest), 409, 'A fresh operator-provisioned bootstrap credential is required.');
        DB::table('ocpi_bootstrap_history')->insert([
            'provider_id' => $provider, 'bootstrap_hash' => $digest, 'retired_at' => now(),
        ]);
    }
}
