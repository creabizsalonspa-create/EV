<?php

namespace Tests;

use App\Services\Configuration\PlatformLanguages;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function enableArabicFixture(): void
    {
        DB::table('platform_settings')->where('name', PlatformLanguages::ARABIC_SETTING)->update(['enabled' => true]);
    }
}
