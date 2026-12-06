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
            $table->unsignedBigInteger('fixed_volume_micros')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('copy_rules')->whereNotNull('fixed_volume_micros')->exists()) {
            throw new RuntimeException('Cannot remove fixed sizing while a copy rule has a configured fixed volume.');
        }
        Schema::table('copy_rules', fn (Blueprint $table) => $table->dropColumn('fixed_volume_micros'));
    }
};
