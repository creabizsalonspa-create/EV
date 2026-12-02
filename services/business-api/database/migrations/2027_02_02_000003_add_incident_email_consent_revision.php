<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_email_preferences', function (Blueprint $table) {
            // Existing generic-email consents never authorize incident activity.
            $table->unsignedInteger('incident_consent_revision')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notification_email_preferences', function (Blueprint $table) {
            $table->dropColumn('incident_consent_revision');
        });
    }
};
