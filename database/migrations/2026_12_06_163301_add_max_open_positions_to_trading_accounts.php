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
            $table->unsignedSmallInteger('max_open_positions')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('trading_accounts')->whereNotNull('max_open_positions')->exists()) {
            throw new RuntimeException('Cannot remove a configured open-position admission limit.');
        }
        Schema::table('trading_accounts', fn (Blueprint $table) => $table->dropColumn('max_open_positions'));
    }
};
