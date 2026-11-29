<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operational_incident_states', function (Blueprint $table) {
            // Existing incidents must be reconfirmed by the next scan.
            $table->boolean('confirmed_open')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('operational_incident_states', function (Blueprint $table) {
            $table->dropColumn('confirmed_open');
        });
    }
};
