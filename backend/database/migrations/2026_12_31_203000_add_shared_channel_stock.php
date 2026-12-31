<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_listings', function (Blueprint $table) {
            $table->boolean('shared_stock')->default(false);
            $table->unsignedInteger('sold_since_sync')->default(0);
            $table->unsignedInteger('stock_observed')->nullable();
        });
        Schema::create('stock_sync_events', function (Blueprint $table) {
            $table->char('event_key', 64)->primary();
            $table->uuid('generation');
            $table->string('kind', 10);
            $table->string('channel', 20);
            $table->char('account', 64);
            $table->string('reference', 64);
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('due_at');
            $table->dateTime('completed_at')->nullable();
            $table->index(['kind', 'completed_at', 'due_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('channel_listings')->where('shared_stock', true)->exists()
            || DB::table('stock_sync_events')->whereNull('completed_at')->exists()) {
            throw new RuntimeException('Reconcile shared listings and pending updates before rollback.');
        }
        Schema::drop('stock_sync_events');
        Schema::table('channel_listings', fn (Blueprint $table) => $table->dropColumn(['shared_stock', 'sold_since_sync', 'stock_observed']));
    }
};
