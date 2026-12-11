<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dpd_pickups', function (Blueprint $table) {
            $table->id();
            $table->string('status', 32)->index();
            $table->date('collection_date')->nullable()->index();
            $table->string('collection_code')->nullable();
            $table->string('reference')->nullable();
            $table->json('contact')->nullable();
            $table->unsignedInteger('parcel_count')->default(0);
            $table->decimal('weight_kg', 12, 3)->default(0);
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dpd_pickups');
    }
};
