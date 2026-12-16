<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charger_diagnostic_logs', function (Blueprint $table) {
            $table->string('dispatch_failure_stage', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('charger_diagnostic_logs', function (Blueprint $table) {
            $table->dropColumn('dispatch_failure_stage');
        });
    }
};
