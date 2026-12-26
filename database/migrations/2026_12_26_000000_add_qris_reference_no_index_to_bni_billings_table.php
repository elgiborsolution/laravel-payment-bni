<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // QRIS notify and payment queries look bills up by qris_reference_no.
        if (! Schema::hasIndex('bni_billings', ['qris_reference_no'])) {
            Schema::table('bni_billings', function (Blueprint $table) {
                $table->index('qris_reference_no');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('bni_billings', ['qris_reference_no'])) {
            Schema::table('bni_billings', function (Blueprint $table) {
                $table->dropIndex(['qris_reference_no']);
            });
        }
    }
};
