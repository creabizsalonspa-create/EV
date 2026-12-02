<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charger_source_registrations', function (Blueprint $table) {
            $table->unsignedInteger('mutation_station_id')->nullable();
            $table->char('mutation_receipt_hash', 64)->nullable();
            $table->char('mutation_authority_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('charger_source_registrations')->whereNotNull('mutation_station_id')
            ->orWhereNotNull('mutation_receipt_hash')->orWhereNotNull('mutation_authority_fingerprint')->exists()) {
            throw new RuntimeException('Preserve acknowledged registration mutation evidence before rollback.');
        }

        Schema::table('charger_source_registrations', fn (Blueprint $table) =>
            $table->dropColumn(['mutation_station_id', 'mutation_receipt_hash', 'mutation_authority_fingerprint']));
    }
};
