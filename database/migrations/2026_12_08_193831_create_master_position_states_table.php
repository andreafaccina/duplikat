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
        Schema::create('master_position_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trading_account_id')->constrained()->cascadeOnDelete();
            $table->string('position_ref', 80);
            $table->json('state');
            $table->boolean('active')->default(true);
            $table->unique(['trading_account_id', 'position_ref']);
            $table->index(['trading_account_id', 'active']);
        });
        Schema::table('terminal_snapshots', function (Blueprint $table) {
            $table->json('source_positions')->nullable();
        });
        Schema::table('ctrader_copies', function (Blueprint $table) {
            $table->string('master_position_id', 80)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('master_position_states')->exists()) {
            throw new RuntimeException('Cannot discard persisted master slice identities.');
        }
        if (DB::table('ctrader_copies')->whereRaw('LENGTH(master_position_id) > 40')->exists()) {
            throw new RuntimeException('Cannot shorten persisted cross-platform position references.');
        }
        Schema::table('ctrader_copies', function (Blueprint $table) {
            $table->string('master_position_id', 40)->change();
        });
        Schema::table('terminal_snapshots', function (Blueprint $table) {
            $table->dropColumn('source_positions');
        });
        Schema::dropIfExists('master_position_states');
    }
};
