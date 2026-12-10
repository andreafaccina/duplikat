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
        Schema::table('ctrader_connections', function (Blueprint $table): void {
            $table->string('environment', 4)->default('demo');
            $table->string('maintenance_state', 16)->nullable()->index();
            $table->uuid('maintenance_id')->nullable();
            $table->timestamp('maintenance_requested_at')->nullable();
            $table->timestamp('maintenance_completed_at')->nullable();
            $table->string('maintenance_error', 64)->nullable();
            $table->unique(['user_id', 'environment'], 'ctrader_user_environment');
        });
        Schema::table('ctrader_connections', fn (Blueprint $table) => $table->dropUnique(['user_id']));
        Schema::create('ctrader_financial_cursors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trading_account_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('ctrader_connection_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('from_ms');
            $table->unsignedBigInteger('to_ms');
            $table->string('stage', 16)->default('deals');
            $table->json('windows');
            $table->json('context')->nullable();
            $table->boolean('complete')->default(true);
            $table->string('reason', 64)->default('complete');
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('rescan_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('ctrader_financial_cursors')->exists() || DB::table('ctrader_connections')->where('environment', 'live')->exists()) {
            throw new RuntimeException('Preserve financial synchronization cursors with a forward migration.');
        }
        Schema::dropIfExists('ctrader_financial_cursors');
        Schema::table('ctrader_connections', fn (Blueprint $table) => $table->unique('user_id'));
        Schema::table('ctrader_connections', fn (Blueprint $table) => $table->dropUnique('ctrader_user_environment'));
        Schema::table('ctrader_connections', fn (Blueprint $table) => $table->dropColumn(['environment', 'maintenance_state', 'maintenance_id', 'maintenance_requested_at', 'maintenance_completed_at', 'maintenance_error']));
    }
};
