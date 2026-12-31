<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_edit_drafts', function (Blueprint $table) {
            $table->foreignId('product_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('inventory_version');
            $table->uuid('token');
            $table->json('fields');
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        if (DB::table('product_edit_drafts')->exists()) {
            throw new RuntimeException('Keep saved product edits when rolling back.');
        }

        Schema::dropIfExists('product_edit_drafts');
    }
};
