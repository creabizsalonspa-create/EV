<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ocpi_bootstrap_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('ocpi_providers')->restrictOnDelete();
            $table->string('bootstrap_hash', 64);
            $table->timestamp('retired_at');
            $table->unique(['provider_id', 'bootstrap_hash']);
        });
        // Only the latest historical digest is recoverable on old schemas.
        // Do not reconstruct or claim evidence for earlier erased secrets.
        DB::table('ocpi_credential_links')->orderBy('id')->chunkById(250, function ($links) {
            foreach ($links as $link) {
                DB::table('ocpi_bootstrap_history')->insert([
                    'provider_id' => $link->provider_id, 'bootstrap_hash' => $link->bootstrap_hash,
                    'retired_at' => $link->updated_at ?? now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        if (! app()->environment('testing') && DB::table('ocpi_bootstrap_history')->exists()) {
            throw new RuntimeException('Preserve retired OCPI bootstrap evidence before an audited downgrade.');
        }
        Schema::dropIfExists('ocpi_bootstrap_history');
    }
};
