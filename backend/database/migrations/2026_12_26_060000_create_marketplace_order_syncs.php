<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_order_syncs', function (Blueprint $table) {
            $table->string('channel', 24);
            $table->string('stream', 12);
            $table->primary(['channel', 'stream']);
            $table->string('account', 64);
            $table->dateTime('completed_through')->nullable();
            $table->dateTime('window_start');
            $table->dateTime('window_end');
            $table->text('continuation')->nullable();
            $table->boolean('complete')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('marketplace_order_syncs')->exists()) {
            throw new RuntimeException('Keep the marketplace order checkpoints to avoid losing unprocessed changes.');
        }
        Schema::dropIfExists('marketplace_order_syncs');
    }
};
