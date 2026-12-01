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
        Schema::create('ctrader_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('status', 24)->default('disconnected');
            $table->string('last_error', 80)->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->uuid('lease_owner')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'lease_expires_at']);
        });
        Schema::table('trading_accounts', function (Blueprint $table) {
            $table->foreignId('ctrader_connection_id')->nullable()->constrained('ctrader_connections')->restrictOnDelete();
            $table->string('broker_account_id', 40)->nullable();
            $table->string('account_type', 24)->nullable();
            $table->unique(['platform', 'mode', 'broker_account_id'], 'ctrader_broker_account_identity');
        });
        Schema::create('ctrader_symbols', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trading_account_id')->constrained()->restrictOnDelete();
            $table->string('broker_symbol_id', 40);
            $table->string('name', 80);
            $table->unsignedBigInteger('lot_size');
            $table->unsignedBigInteger('min_volume');
            $table->unsignedBigInteger('max_volume');
            $table->unsignedBigInteger('step_volume');
            $table->boolean('enabled')->default(true);
            $table->timestamp('details_at');
            $table->timestamps();
            $table->unique(['trading_account_id', 'name']);
            $table->unique(['trading_account_id', 'broker_symbol_id'], 'ctrader_symbol_identity');
        });
        Schema::create('ctrader_copies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('copy_rule_id')->constrained()->restrictOnDelete();
            $table->string('master_position_id', 40);
            $table->string('follower_position_id', 40)->nullable();
            $table->string('symbol', 80);
            $table->unsignedBigInteger('master_initial_volume');
            $table->unsignedBigInteger('follower_initial_volume')->default(0);
            $table->unsignedBigInteger('follower_volume')->default(0);
            $table->string('status', 24)->default('observing');
            $table->timestamps();
            $table->unique(['copy_rule_id', 'master_position_id'], 'ctrader_master_position_identity');
            $table->index(['user_id', 'status']);
        });
        Schema::create('ctrader_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('ctrader_connection_id')->constrained()->restrictOnDelete();
            $table->foreignId('ctrader_copy_id')->constrained()->restrictOnDelete();
            $table->uuid('command_id')->unique();
            $table->string('kind', 16);
            $table->json('payload');
            $table->string('status', 24)->default('prepared');
            $table->unsignedBigInteger('requested_volume')->default(0);
            $table->unsignedBigInteger('before_volume')->default(0);
            $table->string('broker_position_id', 40)->nullable();
            $table->string('broker_order_id', 40)->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
            $table->index(['ctrader_copy_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ctrader_commands');
        Schema::dropIfExists('ctrader_copies');
        Schema::dropIfExists('ctrader_symbols');
        Schema::table('trading_accounts', function (Blueprint $table) {
            $table->dropUnique('ctrader_broker_account_identity');
            $table->dropConstrainedForeignId('ctrader_connection_id');
            $table->dropColumn(['broker_account_id', 'account_type']);
        });
        Schema::dropIfExists('ctrader_connections');
    }
};
