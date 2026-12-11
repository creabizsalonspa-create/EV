<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ocpi_cpo_received_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('ocpi_providers')->cascadeOnDelete();
            $table->string('source_key', 64);
            $table->string('identity_key', 64);
            $table->string('source_updated_at', 27);
            $table->string('payload_hash', 64);
            $table->text('ciphertext');
            $table->unique(['provider_id', 'source_key', 'identity_key'], 'ocpi_cpo_received_token_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ocpi_cpo_received_tokens');
    }
};
