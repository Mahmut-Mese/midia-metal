<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->char('bank_transfer_attempt_hash', 64)->nullable()->unique();
            $table->char('bank_transfer_request_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['bank_transfer_attempt_hash']);
            $table->dropColumn(['bank_transfer_attempt_hash', 'bank_transfer_request_hash']);
        });
    }
};
