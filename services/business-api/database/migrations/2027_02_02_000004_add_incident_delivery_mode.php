<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_incident_alert_preferences', function (Blueprint $table) {
            $table->string('delivery_mode', 20)->default('all_open');
        });
    }

    public function down(): void
    {
        Schema::table('operational_incident_alert_preferences', function (Blueprint $table) {
            $table->dropColumn('delivery_mode');
        });
    }
};
