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
        Schema::create('financial_deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('trading_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('copy_rule_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source', 12);
            $table->string('external_id', 100);
            $table->unsignedBigInteger('occurred_at_ms');
            $table->unsignedBigInteger('source_revision')->nullable();
            $table->string('kind', 16);
            $table->string('basis', 20);
            $table->string('position_ref', 100)->nullable();
            $table->string('order_ref', 100)->nullable();
            $table->string('symbol', 40)->nullable();
            $table->string('side', 4)->nullable();
            $table->string('volume', 40)->nullable();
            $table->string('volume_unit', 16)->nullable();
            $table->string('price', 40)->nullable();
            $table->string('currency', 12);
            foreach (['gross_profit', 'commission', 'swap', 'fee', 'cashflow'] as $name) {
                $table->string($name, 40);
            }
            $table->boolean('costs_complete');
            $table->boolean('conflicted')->default(false);
            $table->string('content_hash', 64);
            $table->timestamps();
            $table->unique(['trading_account_id', 'source', 'external_id'], 'financial_deal_identity');
            $table->index(['user_id', 'occurred_at_ms', 'id'], 'financial_user_time');
            $table->index(['trading_account_id', 'occurred_at_ms', 'id'], 'financial_account_time');
            $table->index(['user_id', 'currency', 'occurred_at_ms', 'id'], 'financial_currency_time');
        });
        Schema::create('financial_deal_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('financial_deal_id')->constrained()->restrictOnDelete();
            $table->string('content_hash', 64);
            $table->json('previous_data');
            $table->timestamp('recorded_at');
            $table->unique(['financial_deal_id', 'content_hash'], 'financial_revision_identity');
        });
        Schema::create('financial_sync_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('trading_account_id')->constrained()->restrictOnDelete();
            $table->string('source', 12);
            $table->unsignedBigInteger('from_ms');
            $table->unsignedBigInteger('to_ms');
            $table->unsignedBigInteger('evidence_version');
            $table->boolean('complete');
            $table->string('reason', 64);
            $table->timestamps();
            $table->unique(['trading_account_id', 'source', 'from_ms', 'to_ms'], 'financial_window_identity');
            $table->index(['user_id', 'trading_account_id', 'from_ms'], 'financial_window_lookup');
        });
        Schema::create('financial_equity_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('trading_account_id')->constrained()->restrictOnDelete();
            $table->string('source', 12);
            $table->unsignedBigInteger('observed_at_ms');
            $table->string('currency', 12);
            foreach (['balance', 'equity', 'unrealized_pnl'] as $name) {
                $table->string($name, 40);
            }
            $table->timestamp('created_at');
            $table->unique(['trading_account_id', 'observed_at_ms'], 'financial_equity_identity');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('financial_deals')->exists() || DB::table('financial_sync_windows')->exists() || DB::table('financial_equity_snapshots')->exists()) {
            throw new RuntimeException('Financial history must be preserved; use a forward migration.');
        }
        Schema::dropIfExists('financial_equity_snapshots');
        Schema::dropIfExists('financial_sync_windows');
        Schema::dropIfExists('financial_deal_revisions');
        Schema::dropIfExists('financial_deals');
    }
};
