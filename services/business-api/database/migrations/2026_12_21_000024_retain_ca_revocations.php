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
            throw new RuntimeException('Unsupported immutable CA revocation database.');
        }
        Schema::create('charger_ca_revocations', function (Blueprint $table) {
            $table->char('fingerprint', 64)->primary();
            $table->string('ticket_reference', 100);
            $table->dateTime('revoked_at', 6);
        });
        if ($driver === 'sqlite') {
            // SQLite REPLACE can bypass DELETE triggers when recursive_triggers is off.
            DB::unprepared('CREATE TRIGGER charger_ca_revocations_retain_original BEFORE INSERT ON charger_ca_revocations WHEN EXISTS (SELECT 1 FROM charger_ca_revocations WHERE fingerprint = NEW.fingerprint) BEGIN SELECT RAISE(IGNORE); END');
            DB::unprepared("CREATE TRIGGER charger_ca_revocations_no_update BEFORE UPDATE ON charger_ca_revocations BEGIN SELECT RAISE(ABORT, 'Immutable CA revocation'); END");
            DB::unprepared("CREATE TRIGGER charger_ca_revocations_no_delete BEFORE DELETE ON charger_ca_revocations BEGIN SELECT RAISE(ABORT, 'Immutable CA revocation'); END");
        } else {
            DB::unprepared("CREATE OR REPLACE FUNCTION prevent_charger_ca_revocation_mutation() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Immutable CA revocation'; END; $$");
            DB::unprepared('CREATE TRIGGER charger_ca_revocations_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON charger_ca_revocations FOR EACH STATEMENT EXECUTE FUNCTION prevent_charger_ca_revocation_mutation()');
        }
    }

    public function down(): void
    {
        if (DB::table('charger_ca_revocations')->exists()) {
            throw new RuntimeException('Preserve immutable CA revocation history before rollback.');
        }
        Schema::dropIfExists('charger_ca_revocations');
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION prevent_charger_ca_revocation_mutation()');
        }
    }
};
