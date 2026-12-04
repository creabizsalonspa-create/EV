<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_configuration', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->boolean('enabled');
            $table->unsignedBigInteger('revision')->default(1);
        });

        DB::table('platform_configuration')->insert(['key' => 'language.ar', 'enabled' => false]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_configuration');
    }
};
