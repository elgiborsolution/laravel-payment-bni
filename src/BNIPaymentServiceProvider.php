<?php

namespace ESolution\BNIPayment;

use Illuminate\Support\ServiceProvider;
use Illuminate\Console\Scheduling\Schedule;

class BNIPaymentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/bni.php', 'bni');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../config/bni.php' => config_path('bni.php')], 'bni-config');

        // Migrations are publish-only (not auto-loaded). Publishing the whole directory keeps every
        // migration (including ones added in minor releases) under the tag.
        $this->publishes([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'bni-migrations');

        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                \ESolution\BNIPayment\Console\BniReconcileCommand::class
            ]);
        }

        $this->app->afterResolving(Schedule::class, function (Schedule $schedule) {
            if (config('bni.schedule.enabled', true)) {
                $cron = config('bni.schedule.cron', '*/5 * * * *');
                $schedule->command('bni:reconcile')->cron($cron)->onOneServer();
            }
        });
    }
}
