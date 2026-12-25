<?php

namespace WMS;

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use WMS\Console\VerifyLedger;

final class WMSServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/wms.php', 'wms');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (config('wms.routes')) {
            Route::prefix(config('wms.prefix'))
                ->middleware([...(array) config('wms.middleware'), SubstituteBindings::class])
                ->group(__DIR__.'/../routes/api.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/wms.php' => config_path('wms.php')], 'wms-config');
            $this->commands([VerifyLedger::class]);
        }
    }
}
