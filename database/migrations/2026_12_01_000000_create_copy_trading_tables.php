<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->boolean('copy_paused')->default(false));
        Schema::create('trading_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('name', 80);
            $t->string('platform', 20);
            $t->string('broker', 80);
            $t->string('login', 80);
            $t->string('currency', 3)->default('EUR');
            $t->string('status', 20)->default('active');
            $t->string('mode', 20)->default('paper');
            $t->unsignedBigInteger('lot_step_micros')->default(10000);
            $t->unsignedBigInteger('min_lot_micros')->default(10000);
            $t->unsignedBigInteger('max_order_micros')->default(1000000);
            $t->unsignedBigInteger('max_exposure_micros')->default(5000000);
            $t->timestamps();
            $t->unique(['user_id', 'platform', 'broker', 'login'], 'account_identity');
            $t->index(['user_id', 'id']);
        });
        Schema::create('copy_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('master_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $t->foreignId('follower_account_id')->unique()->constrained('trading_accounts')->restrictOnDelete();
            $t->unsignedInteger('multiplier_bps')->default(10000);
            $t->json('symbols');
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->index(['user_id', 'master_account_id']);
        });
        Schema::create('trade_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('master_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $t->uuid('event_id');
            $t->string('payload_hash', 64);
            $t->string('position_ref', 64);
            $t->string('kind', 10);
            $t->string('symbol', 20);
            $t->string('side', 4);
            $t->unsignedBigInteger('volume_micros');
            $t->timestamps();
            $t->unique(['user_id', 'event_id']);
            $t->unique(['master_account_id', 'position_ref', 'kind'], 'master_position_event');
        });
        Schema::create('copy_executions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('trade_event_id')->constrained()->restrictOnDelete();
            $t->foreignId('copy_rule_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('pending');
            $t->string('reason', 100)->nullable();
            $t->unsignedBigInteger('volume_micros')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
            $t->unique(['trade_event_id', 'copy_rule_id']);
            $t->index(['user_id', 'id']);
        });
        Schema::create('paper_positions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('copy_rule_id')->constrained()->restrictOnDelete();
            $t->foreignId('follower_account_id')->constrained('trading_accounts')->restrictOnDelete();
            $t->string('position_ref', 64);
            $t->string('symbol', 20);
            $t->string('side', 4);
            $t->unsignedBigInteger('volume_micros');
            $t->string('status', 10)->default('open');
            $t->timestamps();
            $t->unique(['copy_rule_id', 'position_ref']);
            $t->index(['follower_account_id', 'status']);
        });
        Schema::create('audit_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('action', 50);
            $t->json('context');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['audit_entries', 'paper_positions', 'copy_executions', 'trade_events', 'copy_rules', 'trading_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('copy_paused'));
    }
};
