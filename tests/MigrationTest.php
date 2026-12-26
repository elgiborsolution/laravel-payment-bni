<?php

namespace ESolution\BNIPayment\Tests;

use ESolution\BNIPayment\Exceptions\BniApiException;
use ESolution\BNIPayment\Exceptions\BniConfigException;
use ESolution\BNIPayment\Exceptions\BniException;
use ESolution\BNIPayment\Services\BniSnapAuth;
use ESolution\BNIPayment\BNIPaymentServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class MigrationTest extends TestCase
{
    public function test_qris_reference_no_is_indexed(): void
    {
        $this->assertTrue(Schema::hasIndex('bni_billings', ['qris_reference_no']));
    }

    public function test_index_migration_rolls_back_and_reruns(): void
    {
        $migration = require __DIR__ . '/../database/migrations/2026_12_26_000000_add_qris_reference_no_index_to_bni_billings_table.php';

        $migration->down();
        $this->assertFalse(Schema::hasIndex('bni_billings', ['qris_reference_no']));
        $migration->up();
        $migration->up(); // guarded: safe to re-run
        $this->assertTrue(Schema::hasIndex('bni_billings', ['qris_reference_no']));
    }

    public function test_migrations_tag_publishes_every_package_migration(): void
    {
        $paths = ServiceProvider::pathsToPublish(BNIPaymentServiceProvider::class, 'bni-migrations');

        $published = [];
        foreach (array_keys($paths) as $from) {
            $published = array_merge($published, is_dir($from) ? glob(rtrim($from, '/') . '/*.php') : [$from]);
        }
        $published = array_map('realpath', $published);

        foreach (glob(__DIR__ . '/../database/migrations/*.php') as $file) {
            $this->assertContains(realpath($file), $published, basename($file) . ' is not publishable via bni-migrations');
        }
    }

    public function test_exceptions_share_a_package_base(): void
    {
        $this->assertInstanceOf(BniException::class, new BniApiException('x'));
        $this->assertInstanceOf(BniException::class, new BniConfigException('x'));
    }

    public function test_missing_private_key_throws_config_exception(): void
    {
        config(['bni.snap.private_key_path' => '/nonexistent/key.pem']);

        $this->expectException(BniConfigException::class);
        $this->expectExceptionMessage('private key tidak ditemukan');
        BniSnapAuth::getAccessToken(true);
    }
}
