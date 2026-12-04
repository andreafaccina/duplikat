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
        Schema::table('copy_rules', function (Blueprint $table) {
            $table->json('symbol_mappings')->nullable();
        });
        Schema::table('terminal_copies', function (Blueprint $table) {
            $table->string('target_symbol', 40)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('copy_rules')->whereNotNull('symbol_mappings')->exists()
            || DB::table('terminal_copies')->whereNotNull('target_symbol')->whereColumn('target_symbol', '!=', 'symbol')->exists()) {
            throw new RuntimeException('Cannot remove symbol mappings while alias configuration or copy bindings exist.');
        }
        Schema::table('terminal_copies', fn (Blueprint $table) => $table->dropColumn('target_symbol'));
        Schema::table('copy_rules', fn (Blueprint $table) => $table->dropColumn('symbol_mappings'));
    }
};
