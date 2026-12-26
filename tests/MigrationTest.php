<?php

namespace ESolution\BNIPayment\Tests;

use ESolution\BNIPayment\Exceptions\BniApiException;
use ESolution\BNIPayment\Exceptions\BniConfigException;
use ESolution\BNIPayment\Exceptions\BniException;
use ESolution\BNIPayment\Services\BniSnapAuth;
use Illuminate\Support\Facades\Schema;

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
