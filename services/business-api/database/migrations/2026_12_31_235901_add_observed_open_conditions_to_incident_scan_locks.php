<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_incident_scan_locks', function (Blueprint $table) {
            $table->text('observed_open_conditions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('operational_incident_scan_locks', function (Blueprint $table) {
            $table->dropColumn('observed_open_conditions');
        });
    }
};
