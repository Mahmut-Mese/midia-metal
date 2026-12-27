<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Private, per physical item. Balances stay in catalog_items so the
        // storefront, checkout and marketplace allocations use the same lock.
        Schema::create('channel_item_profiles', function (Blueprint $table) {
            $table->foreignUuid('item_id')->primary()->constrained('catalog_items');
            $table->string('brand', 128)->nullable();
            $table->string('manufacturer', 128)->nullable();
            $table->string('gtin', 14)->nullable();
            $table->string('mpn', 128)->nullable();
            $table->string('gtin_exemption')->nullable();
            $table->unsignedInteger('unit_cost_pence')->nullable();
            $table->unsignedInteger('packaging_pence')->nullable();
            $table->unsignedInteger('shipping_cost_pence')->nullable();
            foreach (['amazon', 'ebay'] as $market) {
                $table->string($market.'_category')->nullable();
                $table->unsignedSmallInteger($market.'_fee_bps')->nullable();
                $table->string($market.'_match', 16)->default('unreviewed');
                $table->string($market.'_listing_id', 128)->nullable()->unique();
            }
            $table->timestamps();
        });

        // An offline snapshot can suggest a match, never create one.
        Schema::create('channel_candidate_offers', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 24);
            $table->string('listing_id', 128);
            $table->string('sku', 128)->nullable()->index();
            $table->string('gtin', 14)->nullable()->index();
            $table->string('title');
            $table->timestamps();
            $table->unique(['channel', 'listing_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('channel_item_profiles')->exists() || DB::table('channel_candidate_offers')->exists()
            || DB::table('catalog_items')->where('amazon_allocated', '>', 0)->orWhere('ebay_allocated', '>', 0)->exists()) {
            throw new RuntimeException('Keep channel preparation data and stock allocations when reverting the application.');
        }
        Schema::dropIfExists('channel_candidate_offers');
        Schema::dropIfExists('channel_item_profiles');
    }
};
