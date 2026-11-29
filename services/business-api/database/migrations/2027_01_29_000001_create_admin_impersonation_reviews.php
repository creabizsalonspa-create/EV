<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_impersonation_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('target_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('requester_epoch');
            $table->unsignedBigInteger('target_epoch');
            $table->string('requester_credential_proof', 64);
            $table->string('target_credential_proof', 64);
            $table->string('requester_factor_proof', 64);
            $table->string('target_role', 16);
            $table->string('purpose', 32);
            $table->text('reason_encrypted');
            $table->string('state', 32);
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('decided_at', 6)->nullable();
            $table->index(['requester_id', 'target_id', 'state', 'expires_at'], 'admin_imp_review_pending_idx');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('admin_impersonation_reviews')->exists()) {
            throw new RuntimeException('Retained support-access governance evidence requires a data-preserving rollback.');
        }
        Schema::dropIfExists('admin_impersonation_reviews');
    }
};
