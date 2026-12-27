<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charger_firmware_operations', function (Blueprint $table) {
            $table->unsignedInteger('source_station_id')->nullable();
        });
        // Never infer a historical dispatch target from the current binding.
    }

    public function down(): void
    {
        if (DB::table('charger_firmware_operations')->whereNotNull('source_station_id')->exists()) {
            throw new RuntimeException('Preserve firmware source station provenance before rollback.');
        }

        Schema::table('charger_firmware_operations', fn (Blueprint $table) => $table->dropColumn('source_station_id'));
    }
};
