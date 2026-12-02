<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regional_configuration_history', function (Blueprint $table) {
            $table->string('country', 2);
            $table->foreign('country')->references('country')->on('regions');
            $table->unsignedBigInteger('configuration_revision');
            $table->string('currency', 3);
            $table->unsignedTinyInteger('minor_units');
            $table->string('timezone', 100);
            $table->unsignedSmallInteger('tax_bps')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('recorded_at', 6);
            $table->primary(['country', 'configuration_revision']);
        });
    }

    public function down(): void
    {
        if (! app()->environment('testing') && DB::table('regional_configuration_history')->exists()) {
            throw new RuntimeException('Preserve regional configuration history before rollback.');
        }
        Schema::dropIfExists('regional_configuration_history');
    }
};
