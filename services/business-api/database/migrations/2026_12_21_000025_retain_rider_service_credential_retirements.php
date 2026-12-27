<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Unsupported immutable rider credential retirement database.');
        }
        Schema::create('rider_service_credential_retirements', function (Blueprint $table) {
            $table->char('fingerprint', 64)->primary();
            $table->string('ticket_reference', 100);
            $table->dateTime('retired_at', 6);
        });
        if ($driver === 'sqlite') {
            // SQLite REPLACE can bypass DELETE triggers when recursive_triggers is off.
            DB::unprepared('CREATE TRIGGER rider_secret_retirement_retain_original BEFORE INSERT ON rider_service_credential_retirements WHEN EXISTS (SELECT 1 FROM rider_service_credential_retirements WHERE fingerprint = NEW.fingerprint) BEGIN SELECT RAISE(IGNORE); END');
            DB::unprepared("CREATE TRIGGER rider_secret_retirement_no_update BEFORE UPDATE ON rider_service_credential_retirements BEGIN SELECT RAISE(ABORT, 'Immutable rider retirement'); END");
            DB::unprepared("CREATE TRIGGER rider_secret_retirement_no_delete BEFORE DELETE ON rider_service_credential_retirements BEGIN SELECT RAISE(ABORT, 'Immutable rider retirement'); END");
        } else {
            DB::unprepared("CREATE OR REPLACE FUNCTION prevent_rider_secret_retirement_mutation() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Immutable rider retirement'; END; $$");
            DB::unprepared('CREATE TRIGGER rider_secret_retirement_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON rider_service_credential_retirements FOR EACH STATEMENT EXECUTE FUNCTION prevent_rider_secret_retirement_mutation()');
        }
    }

    public function down(): void
    {
        if (DB::table('rider_service_credential_retirements')->exists()) {
            throw new RuntimeException('Preserve rider service credential retirement history before rollback.');
        }
        Schema::dropIfExists('rider_service_credential_retirements');
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION prevent_rider_secret_retirement_mutation()');
        }
    }
};
