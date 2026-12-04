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
        Schema::table('ctrader_symbols', function (Blueprint $table) {
            $table->unsignedTinyInteger('digits')->nullable();
            $table->string('base_currency', 3)->nullable();
            $table->string('quote_currency', 3)->nullable();
        });
        Schema::table('ctrader_copies', function (Blueprint $table) {
            $table->string('target_symbol', 80)->nullable();
            $table->string('source_broker_symbol_id', 40)->nullable();
            $table->string('target_broker_symbol_id', 40)->nullable();
            $table->unsignedTinyInteger('source_side')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('ctrader_copies')->whereNotNull('target_symbol')->whereColumn('target_symbol', '!=', 'symbol')->exists()
            || DB::table('copy_rules')->join('trading_accounts', 'trading_accounts.id', '=', 'copy_rules.master_account_id')
                ->where('trading_accounts.mode', 'ctrader_demo')->whereNotNull('copy_rules.symbol_mappings')->exists()) {
            throw new RuntimeException('Cannot remove cTrader symbol metadata while alias configuration or bindings exist.');
        }
        Schema::table('ctrader_copies', fn (Blueprint $table) => $table->dropColumn(['target_symbol', 'source_broker_symbol_id', 'target_broker_symbol_id', 'source_side']));
        Schema::table('ctrader_symbols', fn (Blueprint $table) => $table->dropColumn(['digits', 'base_currency', 'quote_currency']));
    }
};
