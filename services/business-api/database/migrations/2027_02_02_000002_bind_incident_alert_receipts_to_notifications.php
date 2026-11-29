<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_incident_alert_receipts', function (Blueprint $table) {
            $table->unsignedBigInteger('notification_id')->nullable()->unique();
            $table->unsignedBigInteger('consent_epoch')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('operational_incident_alert_receipts', function (Blueprint $table) {
            $table->dropUnique(['notification_id']);
            $table->dropColumn(['notification_id', 'consent_epoch']);
        });
    }
};
