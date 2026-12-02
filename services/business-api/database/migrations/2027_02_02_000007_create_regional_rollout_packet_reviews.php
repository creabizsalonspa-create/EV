<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regional_rollout_packet_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('country', 2);
            $table->foreign('country')->references('country')->on('regions');
            $table->unsignedBigInteger('configuration_revision');
            $table->string('packet_hash', 64);
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('reviewer_epoch');
            $table->timestampTz('recorded_at', 6);
            $table->unique(['country', 'configuration_revision', 'packet_hash', 'reviewer_id', 'reviewer_epoch'], 'regional_packet_unique');
        });
    }

    public function down(): void
    {
        if (! app()->environment('testing') && DB::table('regional_rollout_packet_reviews')->exists()) {
            throw new RuntimeException('Preserve independent rollout packet review evidence before rollback.');
        }
        Schema::dropIfExists('regional_rollout_packet_reviews');
    }
};
