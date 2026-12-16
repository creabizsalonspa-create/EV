<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charger_reset_operations', function (Blueprint $table) {
            $table->unsignedInteger('source_station_id')->nullable();
        });
        // Existing attempts cannot inherit a current station as historical proof.
    }

    public function down(): void
    {
        if (DB::table('charger_reset_operations')->whereNotNull('source_station_id')->exists()) {
            throw new RuntimeException('Preserve reset source station provenance before rollback.');
        }

        Schema::table('charger_reset_operations', fn (Blueprint $table) => $table->dropColumn('source_station_id'));
    }
};
