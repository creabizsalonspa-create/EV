<?php

use App\Http\Controllers\ChargerDiagnosticsController;
use App\Models\Charging\SessionLink;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Services\Charging\ChargerSourceRegistration;
use App\Services\Charging\CsmsPreflight;
use App\Services\Charging\DirectSourceAuthority;
use App\Services\Charging\DirectSourceRegistrationEpoch;
use App\Services\Charging\FaultMonitor;
use App\Services\Charging\FaultReminderEscalator;
use App\Services\Charging\RiderServiceCredential;
use App\Services\Charging\RiderSourceProvisioner;
use App\Services\Charging\SessionBridge;
use App\Services\Charging\SourceConsumer;
use App\Services\CsmsDispatcher;
use App\Services\Notifications\EmailNotices;
use App\Services\Ocpi\CatalogQualityHistory;
use App\Services\Ocpi\CatalogQualitySampler;
use App\Services\Ocpi\ScheduledSync;
use App\Services\Operations\IncidentAlertRouting;
use App\Services\Operations\OperationalHealth;
use App\Services\Operations\OperationalIncidents;
use App\Services\Operations\OperationalWatchdog;
use App\Services\Privacy\AccountDataExport;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('platform:role {email} {role} {--ticket=}', function () {
    $role = $this->argument('role');
    if (! in_array($role, ['customer', 'vendor', 'admin'], true)) {
        $this->error('Invalid role');

        return 1;
    }
    // Optional operator ticket is a correlation reference, not verified
    // operator identity. Privileged shell logs remain the actor evidence.
    $ticket = $this->option('ticket');
    if ($ticket !== null && ($ticket === '' || strlen($ticket) > 100
        || ! preg_match('/^[A-Za-z0-9._:-]+$/D', $ticket))) {
        $this->error('Ticket reference must be 1-100 letters, numbers, dot, underscore, colon or dash.');

        return 1;
    }
    $changed = DB::transaction(function () use ($role, $ticket) {
        $account = User::where('email', $this->argument('email'))
            ->lockForUpdate()->firstOrFail();
        if ($account->role === $role) {
            return false;
        }
        // Operator CLI is the only intended role-elevation path. Before
        // granting Admin rights, establish mailbox ownership under the same
        // row lock; rejected promotions must not revoke sessions or audit a
        // successful privilege change.
        if ($role === 'admin' && ! $account->hasVerifiedEmail()) {
            return 'unverified';
        }

        $before = $account->role;
        $account->role = $role;
        $account->save(); // Preserve browser epoch + bearer revocation events.
        DB::table('operator_role_changes')->insert([
            'target_user_id' => $account->id,
            'previous_role' => $before,
            'assigned_role' => $role,
            'source' => 'platform:role',
            'ticket_reference' => $ticket,
            'created_at' => now(),
        ]);

        return true;
    }, 3); // Retry only database-confirmed rolled-back concurrency conflicts.
    if ($changed === 'unverified') {
        $this->error('Verify the account email address before granting Admin access.');

        return 1;
    }
    $this->info($changed
        ? 'Role changed and recorded; existing sessions require sign-in.'
        : 'Role unchanged; no new privilege change recorded.');
})->purpose('Operator-only audited role provisioning; no public elevation endpoint');

Artisan::command('csms:dispatch {id}', function () {
    $c = app(CsmsDispatcher::class)->dispatch((int) $this->argument('id'));
    $this->info('Command state: '.$c->status);

    return $c->status === 'submitted' ? 0 : 1;
})->purpose('Dispatch one simulator-only outbox command; never auto-retry uncertain outcomes');

// Privileged operator-only CA revocation. The immutable local deny record
// survives config rollback and affects future certificate admission checks.
Artisan::command('csms:revoke-certificate-authority {fingerprint} {--ticket=} {--confirm}', function () {
    $fingerprint = $this->argument('fingerprint');
    $ticket = $this->option('ticket');
    if (! is_string($fingerprint) || ! preg_match('/^[a-f0-9]{64}$/D', $fingerprint)
        || ! is_string($ticket) || ! preg_match('/^[A-Za-z0-9._:-]{1,100}$/D', $ticket)
        || ! $this->option('confirm')) {
        $this->error('Exact SHA-256 fingerprint, operator ticket and explicit --confirm required.');

        return 1;
    }
    $changed = DB::table('charger_ca_revocations')->insertOrIgnore([
        'fingerprint' => $fingerprint, 'ticket_reference' => $ticket, 'revoked_at' => now(),
    ]);
    $this->info($changed ? 'Local certificate authority deny record retained.' : 'Certificate authority already denied; original record retained.');

    return 0;
})->purpose('Irreversible local CA deny record; no external CA or charger commands');

// Execute before replacing a compromised rider client secret. Never accept
// the secret on the command line or emit its fingerprint in console output.
Artisan::command('csms:retire-rider-service-credential {--ticket=} {--confirm}', function () {
    $ticket = $this->option('ticket');
    $fingerprint = RiderServiceCredential::retirementFingerprint((string) config('csms.rider_client_secret'));
    if ($fingerprint === null || ! is_string($ticket)
        || ! preg_match('/^[A-Za-z0-9._:-]{1,100}$/D', $ticket) || ! $this->option('confirm')) {
        $this->error('Configured rider secret, operator ticket and explicit --confirm required.');

        return 1;
    }
    $changed = DB::table('rider_service_credential_retirements')->insertOrIgnore([
        'fingerprint' => $fingerprint, 'ticket_reference' => $ticket, 'retired_at' => now(),
    ]);
    $this->info($changed ? 'Current rider service secret retired.' : 'Original retirement record retained.');

    return 0;
})->purpose('Permanently deny the configured rider secret locally; never contacts a charger');

Artisan::command('csms:provision-direct-source-authority {--ticket=}', function () {
    $ticket = $this->option('ticket');
    if (! is_string($ticket) || ! preg_match('/^[A-Za-z0-9._:-]{1,100}$/D', $ticket)) {
        $this->error('A valid operator ticket reference is required.');

        return 1;
    }
    try {
        $changed = app(DirectSourceAuthority::class)->provision($ticket);
    } catch (Throwable) {
        $this->error('Direct source authority not provisioned. Review configuration and immutable history.');

        return 1;
    }
    $this->info($changed ? 'Direct source authority epoch recorded.' : 'Direct source authority unchanged.');

    return 0;
})->purpose('Operator-only local source authority provisioning; never contacts a charger');

Artisan::command('csms:reconcile-direct-registration {registration} {--receipt=} {--ticket=}', function () {
    $registration = $this->argument('registration');
    $receipt = $this->option('receipt');
    $ticket = $this->option('ticket');
    if (! is_string($registration) || ! preg_match('/^[1-9][0-9]{0,15}$/D', $registration)
        || (int) $registration > 9007199254740991 || ! is_string($receipt) || ! is_string($ticket)) {
        $this->error('An exact registration, receipt hash and operator ticket are required.');

        return 1;
    }
    try {
        $changed = app(DirectSourceRegistrationEpoch::class)->reconcile((int) $registration, $receipt, $ticket);
    } catch (Throwable) {
        $this->error('Registration not reconciled. Review immutable source evidence.');

        return 1;
    }
    $this->info($changed ? 'Registration reconciliation recorded.' : 'Registration reconciliation unchanged.');

    return 0;
})->purpose('Record reviewed direct registration for current authority; no upstream or charger action');

Artisan::command('csms:preflight', function () {
    // Offline read-only diagnostics. This does not connect to a charger,
    // refresh an authorization token, or send a remote command.
    $report = app(CsmsPreflight::class)->report();
    $this->line(json_encode($report, JSON_THROW_ON_ERROR));

    return $report['software_configuration_ready'] ? 0 : 1;
})->purpose('Offline charging schema/configuration gate; never hardware or production acceptance');

Artisan::command('platform:charging-fixture {customer} {station}', function () {
    abort_unless(app()->environment(['local', 'testing']), 403, 'Test fixture creation is development-only.');
    $u = User::findOrFail((int) $this->argument('customer'));
    $s = Station::findOrFail((int) $this->argument('station'));
    abort_unless($u->role === 'customer' && $s->source === 'simulator', 409);
    $slot = now()->utc()->startOfHour()->addMinutes(now()->utc()->minute >= 30 ? 30 : 0);
    $r = Reservation::firstOrCreate(['user_id' => $u->id, 'idempotency_key' => 'protocol-fixture:'.$s->id.':'.$slot->timestamp], ['station_id' => $s->id, 'starts_at' => $slot, 'status' => 'confirmed']);
    $this->line(json_encode(['reservation_id' => $r->id, 'fixture_only' => true]));
})->purpose('Create a current-slot synthetic reservation for local protocol QA, never production');

Artisan::command('csms:consume {--once} {--link=} {--interval=2}', function () {
    app(SessionBridge::class)->enabled();
    if (strlen((string) config('csms.graphql_secret')) < 32 || strlen((string) config('csms.event_secret')) < 32) {
        $this->error('Configure authenticated source and inbox keys before starting.');

        return 1;
    }
    $interval = filter_var($this->option('interval'), FILTER_VALIDATE_INT);
    $id = $this->option('link');
    if ($interval === false || $interval < 1 || $interval > 60 || ($id !== null && (ctype_digit($id) === false || (int) $id < 1))) {
        $this->error('Use interval 1..60 and a positive link ID.');

        return 1;
    }
    $lock = fopen(storage_path('framework/csms-consumer.lock'), 'c');
    if ($lock === false || flock($lock, LOCK_EX | LOCK_NB) === false) {
        $this->error('A local source consumer already owns the lock.');

        return 1;
    }
    try {
        do {
            $failed = 0;
            // A terminal signed inbox event can commit before its HTTP ACK
            // reaches this observer. In that case ended_at is durable but the
            // source meter cursor still lags last_sequence. The worker must
            // reread and replay the SAME authenticated source event identity
            // to converge the cursor; otherwise it would abandon that link.
            $links = SessionLink::whereNull('closed_without_dispatch_at')
                ->where(function ($q) {
                    $q->whereNull('ended_at')
                        ->orWhereColumn('source_meter_cursor', '<', 'last_sequence');
                })->when($id, fn ($q) => $q->whereKey((int) $id));
            foreach ($links->lazyById(100) as $link) {
                try {
                    $count = app(SourceConsumer::class)->consume($link);
                    if ($count) {
                        $this->line(json_encode(['link_id' => $link->id, 'events' => $count, 'evidence' => 'SIMULATED_CSMS']));
                    }
                } catch (Throwable $e) {
                    $failed++;
                    // Never log credentials, source payloads or transport bodies.
                    $this->error('Source link '.$link->id.' requires retry/reconciliation ('.$e::class.').');
                }
            }
            if ($this->option('once')) {
                return $failed ? 1 : 0;
            }
            sleep($interval);
        } while (true);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
})->purpose('Continuously forward authenticated simulator observations; never dispatch commands');

Artisan::command('csms:monitor-faults {--limit=25} {--after=0} {--binding=} {--before=}', function () {
    if (app()->environment('production') || (bool) config('csms.session_bridge_enabled') === false) {
        $this->error('Only the configured local simulator source monitor is enabled.');

        return 1;
    }
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $after = filter_var($this->option('after'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $bindingId = $this->option('binding');
    $before = $this->option('before');
    if ($limit === false || $after === false || ($bindingId !== null && (ctype_digit($bindingId) === false || (int) $bindingId < 1)) || ($before !== null && ($bindingId === null || ctype_digit($before) === false || (int) $before < 1 || (int) $before > 2147483647))) {
        $this->error('Use limit1–100, after>=0, and a positive binding for bounded before-cursor catch-up.');

        return 1;
    }
    $bindings = DB::table('csms_bindings')->whereNotNull('vendor_charger_id')->where('id', '>', $after)->when($bindingId, fn ($q) => $q->where('id', (int) $bindingId))->orderBy('id')->limit($limit)->get();
    $failed = 0;
    foreach ($bindings as $binding) {
        try {
            $charger = VendorCharger::findOrFail($binding->vendor_charger_id);
            $company = VendorCompany::findOrFail($charger->company_id);
            $owner = User::findOrFail($company->owner_id);
            $request = Request::create('/internal/fault-monitor', 'POST', $before === null ? [] : ['before' => (int) $before]);
            $request->setUserResolver(fn () => $owner);
            $result = app(ChargerDiagnosticsController::class)->inspect($request, $company, $charger, app(FaultMonitor::class))->getData(true);
            $this->line(json_encode(['binding_id' => $binding->id, 'alerts_created' => $result['alerts_created'], 'next_before' => $result['next_before'], 'commands_sent' => false, 'evidence' => 'SIMULATED_SOURCE']));
        } catch (Throwable $e) {
            $failed++;
            $guard = collect($e->getTrace())->first(fn ($frame) => str_ends_with($frame['file'] ?? '', '/ChargerDiagnosticsController.php'));
            $this->error('Binding '.$binding->id.' requires source/access reconciliation ('.$e::class.' guard '.($guard['line'] ?? 0).').');
        }
    }

    return $failed ? 1 : 0;
})->purpose('Bounded durable simulator fault observation; no hardware or capacity commands');

Artisan::command('notifications:remind-faults {--limit=50} {--after=} {--older-than=15}', function () {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $afterOption = $this->option('after');
    $after = $afterOption === null || $afterOption === ''
        ? -1
        : filter_var($afterOption, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]);
    $age = filter_var($this->option('older-than'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 5, 'max_range' => 1440]]);
    if ($limit === false || $after === false || $age === false) {
        $this->error('Use limit 1..100, optional after >=0 and older-than 5..1440 minutes.');

        return 1;
    }
    try {
        $result = app(FaultReminderEscalator::class)->scan($limit, $after, $age);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));
    } catch (Throwable $error) {
        // Do not expose private alert records, secrets or raw source messages.
        $this->error('Simulator fault reminder scan failed ('.$error::class.').');

        return 1;
    }

    return 0;
})->purpose('Bounded, owner-only, simulator in-app fault reminders; never hardware/external delivery');

Schedule::call(fn () => app(ChargerSourceRegistration::class)->recoverInterruptedAttempts())
    ->name('charger-source-registration-inspection')->everyFiveMinutes()->withoutOverlapping();
Schedule::call(fn () => app(RiderSourceProvisioner::class)->recoverInterruptedInspections())
    ->name('rider-source-interrupted-inspections')->everyMinute()->withoutOverlapping();
Schedule::command('csms:expire-diagnostic-files --limit=100')->everyTenMinutes()->withoutOverlapping();
if (app()->environment(['local', 'testing'])) {
    Schedule::command('notifications:remind-faults --limit=50 --older-than=15')
        ->everyTenMinutes()->withoutOverlapping();
}

Artisan::command('accounts:expire-phone-challenges', function () {
    $ids = DB::table('account_phone_challenges')->where('expires_at', '<=', now())
        ->whereNotNull('phone_ciphertext')->orderBy('expires_at')->limit(1000)->pluck('id');
    $count = DB::table('account_phone_challenges')->whereIn('id', $ids)->where('expires_at', '<=', now())
        ->update(['phone_ciphertext' => null, 'provider_sid' => null, 'status' => 'expired', 'updated_at' => now()]);
    $this->info('Expired verification payloads removed: '.$count);
})->purpose('Remove bounded expired encrypted phone challenge payloads; retain replay tombstones');
Schedule::command('accounts:expire-phone-challenges')->everyTenMinutes()->withoutOverlapping();

Artisan::command('accounts:expire-second-factor-setup', function () {
    $ids = DB::table('account_second_factors')->whereNotNull('pending_secret')->where('pending_until', '<=', now())
        ->orderBy('pending_until')->limit(1000)->pluck('user_id');
    $count = DB::table('account_second_factors')->whereIn('user_id', $ids)->where('pending_until', '<=', now())
        ->update(['pending_secret' => null, 'pending_until' => null, 'pending_epoch' => null, 'updated_at' => now()]);
    $this->info('Expired authenticator setups removed: '.$count);
})->purpose('Remove bounded expired encrypted authenticator enrollment payloads');
Schedule::command('accounts:expire-second-factor-setup')->everyTenMinutes()->withoutOverlapping();

// Remove expired encrypted account copies; retain only their review/audit receipt.
Schedule::call(fn () => app(AccountDataExport::class)->purge())->name('privacy-access-copies-expire')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('notifications:handoff-email {--max=100}', function () {
    $maximum = $this->option('max');
    if (! preg_match('/^[1-9][0-9]{0,2}$/D', (string) $maximum) || (int) $maximum > 100) {
        $this->error('Select one to 100 account digests.');

        return 1;
    }
    try {
        $result = app(EmailNotices::class)->run((int) $maximum);
        $this->info(json_encode($result, JSON_THROW_ON_ERROR));
    } catch (Throwable) {
        $this->error('Email handoff requires operator review. No claimed send is automatically retried.');

        return 1;
    }
})->purpose('Bounded, opt-in generic email digests; transport handoff does not prove delivery');
Schedule::command('notifications:handoff-email')->everyMinute()->withoutOverlapping();

// Opt-in, read-only UTC-hour freshness observation over already stored OCPI
// locations. Bounded and idempotent; never contacts a partner or charger.
Artisan::command('ocpi:sample-source-quality {--limit=25}', function () {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 50]]);
    if ($limit === false) {
        $this->error('Choose a sample limit from 1 to 50.');

        return 1;
    }
    try {
        $result = app(CatalogQualitySampler::class)->run($limit);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return ($result['failed'] ?? 0) > 0 ? 1 : 0;
    } catch (Throwable) {
        $this->error('Partner source quality sampling requires operator review.');

        return 1;
    }
})->purpose('Observe bounded stored OCPI location age, never live source/charging availability');
Schedule::command('ocpi:sample-source-quality --limit=25')->everyMinute()->withoutOverlapping(30);

// Explicitly enabled cache-only coverage sampler. The source cache lasts
// five minutes, so hourly scheduling could miss all approved observations.
// The capture service stores at most one sample per UTC hour and scope.
Schedule::command('discovery:licensed-coverage-history --capture')
    ->everyMinute()->withoutOverlapping(5)
    ->when(fn () => config('discovery.ocm_coverage_sampling_enabled') === true
        && config('discovery.ocm_coverage_enabled') === true
        && config('discovery.ocm_enabled') === true
        && config('discovery.ocm_terms_accepted') === true);

// Source-only quality samples must not live indefinitely when a provider
// stops synchronizing: remove already-expired history without any remote I/O.
Artisan::command('ocpi:expire-source-quality-snapshots {--limit=500}', function () {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('Choose a cleanup limit from 1 to 1000.');

        return 1;
    }
    try {
        $result = app(CatalogQualityHistory::class)->purgeExpired($limit);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));
    } catch (Throwable) {
        $this->error('Stored OCPI quality-history cleanup requires operator review.');

        return 1;
    }

    return 0;
})->purpose('Delete bounded expired stored-quality timestamps without contacting any OCPI partner');
Schedule::command('ocpi:expire-source-quality-snapshots --limit=500')
    ->hourly()->withoutOverlapping(30);

Artisan::command('ocpi:poll-approved', function () {
    try {
        $this->info(json_encode(app(ScheduledSync::class)->run(), JSON_THROW_ON_ERROR));
    } catch (Throwable) {
        $this->error('Partner polling requires operator review.');

        return 1;
    }
})->purpose('One bounded opt-in partner module pull through canonical OCPI ingress');
Schedule::command('ocpi:poll-approved')->everyMinute()->withoutOverlapping(30);
Artisan::command('platform:health-heartbeat', function () {
    $recorded = app(OperationalHealth::class)->record('scheduler');
    $this->info($recorded ? 'Scheduler observation recorded.' : 'Scheduler observation not recorded.');

    return 0;
})->purpose('Record a scheduler process observation, not successful task execution');
Schedule::command('platform:health-heartbeat')->everyMinute()->withoutOverlapping();

Artisan::command('operations:scan-incidents', function () {
    try {
        $result = app(OperationalIncidents::class)->scan(app(OperationalHealth::class));
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return 0;
    } catch (Throwable) {
        $this->error('Operational incident scan failed; existing incident states remain unchanged.');

        return 1;
    }
})->purpose('Record idempotent read-only operational incident transitions; no retries or external actions');
Schedule::command('operations:scan-incidents')->everyMinute()->withoutOverlapping();

Artisan::command('operations:route-incident-alerts', function () {
    try {
        $this->line(json_encode(app(IncidentAlertRouting::class)->run(), JSON_THROW_ON_ERROR));

        return 0;
    } catch (Throwable) {
        $this->error('Local incident alert routing requires operator review.');

        return 1;
    }
})->purpose('Route bounded local incident inbox notices to current opted-in Admin accounts');
Schedule::command('operations:route-incident-alerts')->everyMinute()->withoutOverlapping();

Artisan::command('operations:watchdog-check', function () {
    // Must be launched by a separately supervised host/external monitor.
    // Never record a heartbeat from the probe: doing so would mask an outage.
    $result = app(OperationalWatchdog::class)->check(app(OperationalHealth::class), app(OperationalIncidents::class));
    $this->line(json_encode($result, JSON_THROW_ON_ERROR));

    return $result['status'] === 'observed_normal' ? 0 : 1;
})->purpose('Strict external watchdog probe; process observations only, no jobs/retries/alerts');
