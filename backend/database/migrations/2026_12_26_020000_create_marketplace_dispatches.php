<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_dispatches', function (Blueprint $table) {
            // One booking and one handover per complete UK order, including
            // when a request times out or a duplicate local order arrives.
            $table->foreignId('order_id')->primary()->constrained('orders');
            $table->string('channel', 24);
            $table->string('external_ref', 128);
            $table->unique(['channel', 'external_ref']);
            $table->string('account_key', 64);
            $table->boolean('simulated');
            $table->string('state', 24)->index();
            $table->json('lines');
            $table->string('parcel_hash', 64);
            $table->string('destination_hash', 64)->nullable();
            $table->string('carrier_code', 32);
            $table->string('tracking', 96)->nullable();
            $table->string('shipment_id')->nullable();
            $table->longText('label')->nullable();
            $table->timestamp('label_expires_at')->nullable();
            $table->unsignedBigInteger('booked_by');
            $table->unsignedBigInteger('dispatched_by')->nullable();
            $table->timestamp('handed_over_at')->nullable();
            $table->string('receipt', 128)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('marketplace_dispatches')->exists()) {
            throw new RuntimeException('Keep the dispatch ledger to prevent duplicate bookings.');
        }
        Schema::dropIfExists('marketplace_dispatches');
    }
};
