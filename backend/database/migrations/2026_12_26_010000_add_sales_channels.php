<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('order_channel', 24)->default('website');
            $table->string('order_attribution', 32)->nullable();
            $table->string('external_order_ref', 128)->nullable();
            $table->dateTime('placed_at')->nullable();
            $table->string('fulfilment_owner', 24)->default('seller');
            $table->dateTime('ship_by')->nullable();
            $table->string('tracking_acknowledgement', 32)->nullable();
            $table->string('channel_exception')->nullable();
            $table->index(['order_channel', 'placed_at']);
        });

        // One local draft per UK destination and stock item. A pending review
        // survives worker restarts and is coalesced to the latest product version.
        Schema::create('channel_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('item_id')->constrained('catalog_items');
            $table->string('channel', 24);
            $table->unsignedInteger('price_override_pence')->nullable();
            $table->unsignedBigInteger('checked_version')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->json('issues')->nullable();
            $table->timestamps();
            $table->unique(['channel', 'item_id']);
        });
        Schema::create('channel_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('item_id');
            $table->string('channel', 24);
            $table->unsignedBigInteger('revision');
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('action', 24);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamp('created_at');
            $table->unique(['item_id', 'channel', 'revision', 'action']);
        });
    }

    public function down(): void
    {
        if (DB::table('channel_events')->exists() || DB::table('channel_listings')->exists()
            || DB::table('orders')->where('order_channel', '!=', 'website')->orWhereNotNull('order_attribution')->exists()) {
            throw new RuntimeException('Sales channel history exists. Keep these additive tables when reverting the app.');
        }
        Schema::dropIfExists('channel_events');
        Schema::dropIfExists('channel_listings');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['order_channel', 'placed_at']);
            $table->dropColumn(['order_channel', 'order_attribution', 'external_order_ref', 'placed_at', 'fulfilment_owner',
                'ship_by', 'tracking_acknowledgement', 'channel_exception']);
        });
    }
};
