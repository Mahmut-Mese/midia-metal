<?php

use App\Models\SiteSetting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        SiteSetting::firstOrCreate(
            ['key' => 'contact_mobile'],
            ['value' => '', 'type' => 'text', 'group' => 'general'],
        );
    }

    public function down(): void
    {
        // Retain the optional setting so rollback cannot erase an admin's saved number.
    }
};
