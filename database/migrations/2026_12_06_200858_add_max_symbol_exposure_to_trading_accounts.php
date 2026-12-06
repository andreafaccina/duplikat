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
            $table->unsignedBigInteger('max_symbol_exposure_micros')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('trading_accounts')->whereNotNull('max_symbol_exposure_micros')->exists()) {
            throw new RuntimeException('Cannot remove symbol exposure limits while configured limits remain.');
        }
        Schema::table('trading_accounts', fn (Blueprint $table) => $table->dropColumn('max_symbol_exposure_micros'));
    }
};
