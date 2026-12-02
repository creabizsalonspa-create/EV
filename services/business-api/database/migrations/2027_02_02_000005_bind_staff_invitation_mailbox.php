<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_company_staff', function (Blueprint $table) {
            // Legacy invitations have no recorded mailbox proof. Preserve
            // historical grants; new and explicitly reissued invites are bound.
            $table->string('invited_email_digest', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_company_staff', function (Blueprint $table) {
            $table->dropColumn('invited_email_digest');
        });
    }
};
