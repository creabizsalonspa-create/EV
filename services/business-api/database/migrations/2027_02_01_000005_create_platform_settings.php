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
            $table->string('key', 80)->primary();
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamp('updated_at')->nullable();
        });
        DB::table('platform_settings')->insert([
            'key' => 'arabic_enabled', 'enabled' => false, 'revision' => 1, 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
