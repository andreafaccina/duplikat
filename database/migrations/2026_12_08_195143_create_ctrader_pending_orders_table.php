<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ctrader_pending_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('copy_rule_id')->constrained()->restrictOnDelete();
            $table->foreignId('ctrader_copy_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('place_command_id')->unique()->constrained('ctrader_commands')->restrictOnDelete();
            $table->foreignId('follower_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $table->string('source_order_id', 40);
            $table->string('target_order_id', 40)->nullable();
            $table->json('source_order');
            $table->json('target_order')->nullable();
            $table->string('status', 24)->default('unresolved');
            $table->string('last_error', 80)->nullable();
            $table->timestamps();
            $table->unique(['copy_rule_id', 'source_order_id'], 'ctrader_pending_source_identity');
            $table->unique(['follower_account_id', 'target_order_id'], 'ctrader_pending_target_identity');
            $table->index(['user_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('ctrader_pending_orders')->exists()) {
            throw new RuntimeException('Cannot remove durable pending-order identities or unresolved broker outcomes.');
        }
        Schema::dropIfExists('ctrader_pending_orders');
    }
};
