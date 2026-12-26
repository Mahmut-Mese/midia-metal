<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Zero keeps historical products on the original checkout path until enrolled.
            $table->unsignedBigInteger('inventory_version')->default(0);
        });

        Schema::create('catalog_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sku', 40)->unique();
            $table->json('selection');
            // One balance per sellable item. Null means tracking is off.
            $table->unsignedInteger('on_hand')->nullable();
            $table->unsignedInteger('safety_stock')->default(0);
            $table->unsignedInteger('held')->default(0);
            $table->unsignedInteger('amazon_allocated')->default(0);
            $table->unsignedInteger('ebay_allocated')->default(0);
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });

        Schema::create('inventory_skus', function (Blueprint $table) {
            // Reserve old SKUs as well as current ones, even after retirement.
            $table->string('sku', 40)->primary();
            $table->foreignUuid('item_id')->constrained('catalog_items');
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('item_id')->constrained('catalog_items');
            $table->string('event_key', 160);
            $table->string('reason', 32);
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->json('before');
            $table->json('after');
            $table->timestamp('created_at');
            $table->unique(['item_id', 'event_key']);
        });

        Schema::create('inventory_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('item_id')->constrained('catalog_items');
            $table->string('reference', 100);
            $table->string('intent_id')->nullable()->index();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('status', 20);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['reference', 'item_id']);
            $table->index(['status', 'expires_at']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignUuid('catalog_item_id')->nullable()->constrained('catalog_items');
            $table->string('sku', 40)->nullable();
        });
    }

    public function down(): void
    {
        // Dropping balances while products still contain their IDs would break
        // future enrolment and silently lose reservations and SKU history.
        if (DB::table('catalog_items')->exists()) {
            throw new RuntimeException('Inventory contains permanent item IDs. Restore the matching pre-enrolment database backup to roll back.');
        }
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('catalog_item_id');
            $table->dropColumn('sku');
        });
        Schema::dropIfExists('inventory_holds');
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_skus');
        Schema::dropIfExists('catalog_items');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('inventory_version');
        });
    }
};
