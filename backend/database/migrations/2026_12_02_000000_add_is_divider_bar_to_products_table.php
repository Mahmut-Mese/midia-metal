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
            $table->boolean('is_divider_bar')->default(false)->after('shipping_class');
        });

        // Exact reviewed catalogue identity; product names are editable and not a routing rule.
        DB::table('products')->whereIn('slug', ['divide-bar-srBX'])->update(['is_divider_bar' => true]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('is_divider_bar');
        });
    }
};
