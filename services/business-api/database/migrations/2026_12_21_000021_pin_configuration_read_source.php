<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charger_configuration_reads', function (Blueprint $table) {
            $table->unsignedInteger('source_station_id')->nullable();
            $table->char('source_authority_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('charger_configuration_reads')->whereNotNull('source_station_id')
            ->orWhereNotNull('source_authority_fingerprint')->exists()) {
            throw new RuntimeException('Preserve configuration read source provenance before rollback.');
        }

        Schema::table('charger_configuration_reads', fn (Blueprint $table) =>
            $table->dropColumn(['source_station_id', 'source_authority_fingerprint']));
    }
};
