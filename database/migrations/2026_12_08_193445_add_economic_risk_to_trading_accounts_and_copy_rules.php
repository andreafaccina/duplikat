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
        Schema::table('trading_accounts', function (Blueprint $table) {
            $table->json('risk_limits')->nullable();
            $table->json('economic_snapshot')->nullable();
        });
        Schema::table('copy_rules', function (Blueprint $table) {
            $table->json('risk_policy')->nullable();
        });
        Schema::table('copy_rule_templates', function (Blueprint $table) {
            $table->json('risk_policy')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('trading_accounts')->whereNotNull('risk_limits')->exists()
            || DB::table('copy_rules')->whereNotNull('risk_policy')->exists()
            || DB::table('copy_rule_templates')->whereNotNull('risk_policy')->exists()) {
            throw new RuntimeException('Cannot remove configured economic risk controls.');
        }
        Schema::table('copy_rule_templates', function (Blueprint $table) {
            $table->dropColumn('risk_policy');
        });
        Schema::table('copy_rules', function (Blueprint $table) {
            $table->dropColumn('risk_policy');
        });
        Schema::table('trading_accounts', function (Blueprint $table) {
            $table->dropColumn(['risk_limits', 'economic_snapshot']);
        });
    }
};
