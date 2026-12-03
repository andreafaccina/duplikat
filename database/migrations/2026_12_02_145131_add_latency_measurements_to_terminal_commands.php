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
        Schema::table('terminal_commands', function (Blueprint $table) {
            $table->unsignedBigInteger('queued_at_ms')->nullable();
            $table->unsignedBigInteger('dispatched_at_ms')->nullable();
            $table->unsignedBigInteger('receipt_at_ms')->nullable();
            $table->unsignedBigInteger('confirmed_at_ms')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('terminal_commands', function (Blueprint $table) {
            $table->dropColumn(['queued_at_ms', 'dispatched_at_ms', 'receipt_at_ms', 'confirmed_at_ms']);
        });
    }
};
