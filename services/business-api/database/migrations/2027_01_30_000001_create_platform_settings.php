<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('name')->primary();
            $table->boolean('enabled');
            $table->unsignedBigInteger('revision');
        });

        DB::table('platform_settings')->insert([
            'name' => 'language.arabic',
            'enabled' => false,
            'revision' => 1,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
