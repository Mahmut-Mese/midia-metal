<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_product_checks', function (Blueprint $table) {
            $table->foreignId('listing_id')->primary()->constrained('channel_listings')->cascadeOnDelete();
            $table->string('account', 64);
            $table->string('status', 32);
            $table->json('issues');
            $table->timestamp('checked_at');
        });
        Schema::create('google_daily_costs', function (Blueprint $table) {
            $table->string('account', 64);
            $table->date('day');
            $table->unsignedBigInteger('micros');
            $table->timestamp('checked_at');
            $table->primary(['account', 'day']);
        });
        Schema::create('google_conversion_uploads', function (Blueprint $table) {
            $table->foreignId('order_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('account', 64);
            $table->timestamp('attempted_at');
            $table->timestamp('accepted_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('google_conversion_uploads')->exists()) {
            throw new RuntimeException('Retain conversion upload history when reverting.');
        }
        Schema::dropIfExists('google_conversion_uploads');
        Schema::dropIfExists('google_daily_costs');
        Schema::dropIfExists('google_product_checks');
    }
};
