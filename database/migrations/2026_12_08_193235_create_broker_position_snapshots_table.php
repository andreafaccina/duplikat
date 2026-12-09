<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('broker_position_snapshots', function (Blueprint $table) {
            $table->foreignId('trading_account_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('ctrader_connection_id')->constrained()->cascadeOnDelete();
            $table->json('positions');
            $table->timestamp('observed_at', 3);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('broker_position_snapshots');
    }
};
