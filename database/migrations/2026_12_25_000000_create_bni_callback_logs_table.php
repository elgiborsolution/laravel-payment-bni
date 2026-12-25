<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bni_callback_logs', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 16);
            $table->string('external_id', 191)->unique()->comment('Provider reference, e.g. va:{trx_id}:{payment_ntb}');
            $table->string('outcome', 32)->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bni_callback_logs');
    }
};
