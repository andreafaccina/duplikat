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
        Schema::table('ctrader_commands', function (Blueprint $table) {
            $table->unsignedBigInteger('queued_at_ms')->nullable();
            $table->unsignedBigInteger('dispatched_at_ms')->nullable();
            $table->unsignedBigInteger('confirmed_at_ms')->nullable();
            $table->index(['user_id', 'confirmed_at_ms', 'id'], 'ctrader_commands_confirmation_samples');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ctrader_commands', function (Blueprint $table) {
            $table->dropIndex('ctrader_commands_confirmation_samples');
            $table->dropColumn(['queued_at_ms', 'dispatched_at_ms', 'confirmed_at_ms']);
        });
    }
};
