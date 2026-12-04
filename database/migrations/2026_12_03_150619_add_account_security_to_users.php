<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('auth_version')->default(0);
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->unsignedBigInteger('two_factor_last_step')->nullable();
            $table->json('two_factor_recovery_codes')->nullable();
            $table->text('two_factor_pending_secret')->nullable();
            $table->string('two_factor_pending_nonce', 64)->nullable();
            $table->timestamp('two_factor_pending_expires_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['auth_version', 'two_factor_secret', 'two_factor_confirmed_at', 'two_factor_last_step',
                'two_factor_recovery_codes', 'two_factor_pending_secret', 'two_factor_pending_nonce', 'two_factor_pending_expires_at']);
        });
    }
};
