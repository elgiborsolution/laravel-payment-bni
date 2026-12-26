<?php

namespace ESolution\BNIPayment;

use ElgiborSolution\Support\Config\LegacyConfig;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class BNIPaymentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/bni.php', 'bni');
        LegacyConfig::installCommand('bni', 'bni:install');
    }

    public function boot(): void
    {
        LegacyConfig::assertAbsent('elgibor-solution/laravel-payment-bni', 'bni', [
            'routes.middleware' => ['renamed to routes.webhook_middleware', ['api']],
            'qris.path_generate_qr' => ['unused (the client always calls /qr/qr-mpm-generate), delete', '/v1.0/debit/payment-qr/qr-mpm'],
            'qris.path_query_payment' => ['unused (the client always calls /qr/qr-mpm-query), delete', '/v1.0/debit/payment-qr/qr-mpm/status'],
        ]);

        $this->publishes([__DIR__ . '/../config/bni.php' => config_path('bni.php')], 'bni-config');

        // Migrations are publish-only (not auto-loaded). Publishing the whole directory keeps every
        // migration (including ones added in minor releases) under the tag.
        $this->publishes([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'bni-migrations');

        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                \ESolution\BNIPayment\Console\BniReconcileCommand::class,
                \ESolution\BNIPayment\Console\InstallCommand::class,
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
