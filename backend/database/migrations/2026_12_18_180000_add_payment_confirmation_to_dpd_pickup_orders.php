<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dpd_pickup_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_confirmed_by')->nullable();
            $table->timestamp('payment_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dpd_pickup_orders', fn (Blueprint $table) => $table->dropColumn(['payment_confirmed_by', 'payment_confirmed_at']));
    }
};
