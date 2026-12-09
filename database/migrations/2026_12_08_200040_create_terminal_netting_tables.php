<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terminal_netting_ledgers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('terminal_link_id')->constrained()->restrictOnDelete();
            $table->foreignId('copy_rule_id')->constrained()->restrictOnDelete();
            $table->string('symbol', 40);
            $table->unsignedInteger('magic')->nullable()->unique();
            $table->string('status', 24)->default('active');
            $table->json('state');
            $table->timestamps();
            $table->unique(['terminal_link_id', 'symbol']);
        });
        Schema::create('terminal_netting_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('terminal_netting_ledger_id')->constrained()->restrictOnDelete();
            $table->foreignId('terminal_copy_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('initial_volume_micros')->default(0);
            $table->unsignedBigInteger('volume_micros')->default(0);
            $table->timestamps();
        });
        Schema::create('terminal_netting_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('terminal_link_id')->constrained()->restrictOnDelete();
            $table->foreignId('terminal_netting_ledger_id')->constrained()->restrictOnDelete();
            $table->foreignId('terminal_copy_id')->constrained()->restrictOnDelete();
            $table->uuid('command_id')->unique();
            $table->string('kind', 8);
            $table->string('status', 24)->default('queued');
            $table->json('payload');
            $table->unsignedBigInteger('requested_volume_micros')->default(0);
            $table->unsignedBigInteger('confirmed_volume_micros')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamps();
            $table->index(['terminal_link_id', 'status']);
            $table->index(['terminal_netting_ledger_id', 'status'], 'netting_commands_ledger_status');
            $table->index(['user_id', 'created_at', 'id'], 'terminal_netting_commands_report_period');
        });
        Schema::table('terminal_snapshots', fn (Blueprint $table) => $table->json('netting_proof')->nullable());
    }

    public function down(): void
    {
        if (DB::table('terminal_netting_allocations')->where('volume_micros', '>', 0)->exists()
            || DB::table('terminal_netting_commands')->whereIn('status', ['queued', 'dispatched', 'unknown'])->exists()
            || DB::table('terminal_netting_ledgers')->where('state->volume_micros', '>', 0)->exists()) {
            throw new RuntimeException('Close netting allocations and resolve uncertain commands before removing ownership records.');
        }
        Schema::table('terminal_snapshots', fn (Blueprint $table) => $table->dropColumn('netting_proof'));
        Schema::dropIfExists('terminal_netting_commands');
        Schema::dropIfExists('terminal_netting_allocations');
        Schema::dropIfExists('terminal_netting_ledgers');
    }
};
