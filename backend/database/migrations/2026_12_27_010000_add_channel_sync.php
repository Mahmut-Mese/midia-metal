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
            $table->unsignedInteger('planned_units')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('approved_account', 64)->nullable();
            $table->string('remote_listing_id', 128)->nullable();
            $table->string('sync_state', 24)->nullable();
            $table->string('sync_issue')->nullable();
            $table->unsignedInteger('sent_price')->nullable();
            $table->unsignedInteger('sent_quantity')->nullable();
            $table->unique(['channel', 'remote_listing_id']);
        });
        Schema::table('channel_candidate_offers', function (Blueprint $table) {
            $table->boolean('live')->default(false);
            $table->boolean('manageable')->default(false);
            $table->unsignedInteger('price_pence')->nullable();
            $table->unsignedInteger('quantity')->nullable();
        });
        Schema::create('seller_snapshots', function (Blueprint $table) {
            $table->string('channel', 24)->primary();
            $table->string('account', 64);
            $table->timestamp('checked_at');
        });
        Schema::create('google_clicks', function (Blueprint $table) {
            $table->foreignId('order_id')->primary()->constrained()->cascadeOnDelete();
            $table->text('gclid');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('channel_listings')->whereNotNull('approved_at')->orWhereNotNull('planned_units')
            ->orWhereNotNull('sync_state')->exists() || DB::table('google_clicks')->exists()
            || DB::table('seller_snapshots')->exists()) {
            throw new RuntimeException('Retain channel approvals, plans and sync records when reverting.');
        }
        Schema::dropIfExists('google_clicks');
        Schema::dropIfExists('seller_snapshots');
        Schema::table('channel_candidate_offers', function (Blueprint $table) {
            $table->dropColumn(['live', 'manageable', 'price_pence', 'quantity']);
        });
        Schema::table('channel_listings', function (Blueprint $table) {
            $table->dropUnique(['channel', 'remote_listing_id']);
            $table->dropColumn(['planned_units', 'approved_at', 'approved_account', 'remote_listing_id',
                'sync_state', 'sync_issue', 'sent_price', 'sent_quantity']);
        });
    }
};
