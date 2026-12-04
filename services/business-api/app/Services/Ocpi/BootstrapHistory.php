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

    /** Called under the provider lock, before creating a new generation. */
    public function claim(int $provider, string $digest): void
    {
        abort_if($this->used($provider, $digest), 409, 'A fresh operator-provisioned bootstrap credential is required.');
        DB::table('ocpi_bootstrap_history')->insert([
            'provider_id' => $provider, 'bootstrap_hash' => $digest, 'retired_at' => now(),
        ]);
    }
}
