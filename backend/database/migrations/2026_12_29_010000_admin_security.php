<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_users', function (Blueprint $table) {
            // Never infer access or password age from the old admin flag or updated_at.
            $table->string('job_role', 24)->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->text('mfa_secret')->nullable();
            $table->unsignedBigInteger('mfa_last_step')->nullable();
            $table->text('mfa_recovery_hashes')->nullable();
            $table->string('mfa_activation_hash', 64)->nullable();
            $table->timestamp('mfa_activation_expires_at')->nullable();
            $table->string('challenge_hash', 64)->nullable()->unique();
            $table->timestamp('challenge_expires_at')->nullable();
            $table->unsignedTinyInteger('challenge_failures')->default(0);
        });
        Schema::create('admin_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_password_reset_tokens');
        Schema::table('admin_users', function (Blueprint $table) {
            $table->dropUnique(['challenge_hash']);
            $table->dropColumn(['job_role', 'password_changed_at', 'mfa_secret', 'mfa_last_step',
                'mfa_recovery_hashes', 'mfa_activation_hash', 'mfa_activation_expires_at',
                'challenge_hash', 'challenge_expires_at', 'challenge_failures']);
        });
    }
};
