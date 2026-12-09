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
        Schema::table('ctrader_symbols', function (Blueprint $table): void {
            $table->string('base_currency', 16)->nullable()->change();
            $table->string('quote_currency', 16)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('ctrader_symbols')->whereRaw('length(base_currency) > 3 OR length(quote_currency) > 3')->exists()) {
            throw new RuntimeException('Cannot shorten asset identifiers while non-currency assets are configured.');
        }
        Schema::table('ctrader_symbols', function (Blueprint $table): void {
            $table->string('base_currency', 3)->nullable()->change();
            $table->string('quote_currency', 3)->nullable()->change();
        });
    }
};
