<?php

namespace ESolution\BNIPayment\Tests;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\BNIPayment\BNIPaymentServiceProvider;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 3.0 breaks: removed keys fail loudly, routes config shape, install command. */
class UpgradeTest extends TestCase
{
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new BNIPaymentServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    /** @return list<string> */
    private function uris(): array
    {
        return collect(Route::getRoutes()->getRoutes())->map->uri()->values()->all();
    }

    public function test_untouched_2x_published_config_is_inert(): void
    {
        config([
            'bni.routes' => ['prefix' => '', 'middleware' => ['api'], 'mock' => false],
            'bni.qris.path_generate_qr' => '/v1.0/debit/payment-qr/qr-mpm',
            'bni.qris.path_query_payment' => '/v1.0/debit/payment-qr/qr-mpm/status',
        ]);

        $this->bootProviderAgain(console: false);
        $this->assertContains('bni/va/callback', $this->uris());
    }

    public function test_customized_removed_keys_fail_except_in_maintenance_commands(): void
    {
        config([
            'bni.routes.middleware' => ['api', 'throttle:60,1'],
            'bni.qris.path_generate_qr' => '/custom',
        ]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('bni.routes.middleware: renamed to routes.webhook_middleware', $e->getMessage());
            $this->assertStringContainsString('bni.qris.path_generate_qr', $e->getMessage());
        }

        foreach (['route:cache', 'bni:reconcile', 'queue:work'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'bni:install');
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_only_this_packages_install_command_warns_on_old_config(): void
    {
        config(['bni.qris.path_generate_qr' => '/custom']);

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'bni:install'); // declared in register() via LegacyConfig::installCommand
        Log::shouldHaveReceived('warning')->once();

        foreach (['bri:install', 'passport:install', 'migrate'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }
    }

    public function test_routes_block_without_prefix_fails_route_cache(): void
    {
        config(['bni.routes' => ['mock' => false]]);

        $this->expectException(LegacyConfigException::class);
        $this->bootProviderAgain(console: true, command: 'route:cache');
    }

    public function test_prefix_and_webhook_middleware_come_from_config_and_snap_routes_keep_api(): void
    {
        config(['bni.routes.prefix' => '/hooks/', 'bni.routes.webhook_middleware' => ['api', 'throttle:bni']]);
        $this->bootProviderAgain(console: true);

        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'hooks/bni/va/callback');
        $this->assertSame('bni.va.callback', $route->getName());
        $this->assertSame(['api', 'throttle:bni'], $route->gatherMiddleware());
        $this->assertContains('api/bni/{tenantId}/snap/v1.0/qr/qr-mpm-notify', $this->uris());
    }

    public function test_disabled_routes_register_nothing(): void
    {
        $before = count(Route::getRoutes());
        config(['bni.routes' => ['enabled' => false, 'mock' => true]]);

        $this->bootProviderAgain(console: true);

        $this->assertSame($before, count(Route::getRoutes()));
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $target = config_path('bni.php');
        $migrations = fn () => glob(database_path('migrations/*bni*.php')) ?: [];
        File::delete($target);
        File::delete($migrations());

        try {
            $this->artisan('bni:install')->expectsOutputToContain('tenants:migrate')->assertSuccessful();
            $this->assertFileExists($target);
            $count = count($migrations());
            $this->assertGreaterThan(0, $count);

            file_put_contents($target, "<?php return ['edited' => true];\n");
            $this->artisan('bni:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($target));
            $this->assertCount($count, $migrations());

            $this->artisan('bni:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($target));
            $this->assertCount($count, $migrations());
        } finally {
            File::delete($target);
            File::delete($migrations());
        }
    }
}
