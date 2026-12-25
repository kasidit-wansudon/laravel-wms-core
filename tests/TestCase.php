<?php

namespace WMS\Tests;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Orchestra\Testbench\TestCase as Testbench;
use WMS\WMSServiceProvider;

abstract class TestCase extends Testbench
{
    protected function getPackageProviders($app): array
    {
        return [WMSServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        self::database($app);
    }

    /**
     * Without DB_CONNECTION the tests use a SQLite file. It is a file and not a database in memory
     * because the race tests open it from several processes.
     */
    public static function database($app): void
    {
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);

        if (! getenv('DB_CONNECTION')) {
            $file = getenv('WMS_TEST_FILE') ?: sys_get_temp_dir().'/wms-test-'.getmypid().'.sqlite';
            touch($file);
            putenv("WMS_TEST_FILE={$file}");

            $app['config']->set('database.default', 'sqlite');
            $app['config']->set('database.connections.sqlite', [
                'driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true,
                'busy_timeout' => 20000, 'journal_mode' => 'WAL', 'transaction_mode' => 'IMMEDIATE',
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Really committed data: transactions around a test would hide it from other processes.
        if ($file = getenv('WMS_TEST_FILE')) {
            // migrate:fresh of Laravel 11 empties the file and forgets the write-ahead log next to it.
            array_map(unlink(...), glob("{$file}*"));
            touch($file);
        }
        Artisan::call('migrate:fresh');
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    /** @param  list<string>  $abilities */
    protected function loginWith(array $abilities): void
    {
        foreach (['wms.view', 'wms.operate'] as $ability) {
            Gate::define($ability, fn () => in_array($ability, $abilities, true));
        }

        $this->actingAs((new User)->forceFill(['id' => 7]));
    }
}
