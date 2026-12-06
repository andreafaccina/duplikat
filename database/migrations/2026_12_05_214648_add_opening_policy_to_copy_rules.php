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
            $table->json('opening_policy')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('copy_rules')->whereNotNull('opening_policy')->exists()) {
            throw new RuntimeException('Cannot remove opening restrictions while a copy rule has a configured policy.');
        }
        Schema::table('copy_rules', fn (Blueprint $table) => $table->dropColumn('opening_policy'));
    }
};
