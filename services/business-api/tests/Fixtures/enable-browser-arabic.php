<?php

use App\Services\Configuration\PlatformLanguages;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (($argv[1] ?? null) !== '--synthetic-ci-browser' || ! $app->environment('local')
    || DB::connection()->getDriverName() !== 'sqlite'
    || realpath(DB::connection()->getDatabaseName()) !== realpath(database_path('database.sqlite'))
    || DB::table('users')->exists()) {
    fwrite(STDERR, "The Arabic browser fixture requires a fresh local SQLite test database.\n");
    exit(1);
}

DB::table('platform_settings')->where('name', PlatformLanguages::ARABIC_SETTING)->update(['enabled' => true]);
