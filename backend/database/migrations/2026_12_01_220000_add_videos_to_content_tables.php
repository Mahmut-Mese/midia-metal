<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['services', 'blog_posts', 'portfolio_projects'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('videos')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['services', 'blog_posts', 'portfolio_projects'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('videos');
            });
        }
    }
};
