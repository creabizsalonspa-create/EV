<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charging_repair_events', function (Blueprint $table) {
            $table->text('closure_evidence')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('charging_repair_events')->whereNotNull('closure_evidence')->exists()) {
            throw new RuntimeException('Preserve source-bound repair closure history with a forward migration.');
        }
        Schema::table('charging_repair_events', function (Blueprint $table) {
            $table->dropColumn('closure_evidence');
        });
    }
};
