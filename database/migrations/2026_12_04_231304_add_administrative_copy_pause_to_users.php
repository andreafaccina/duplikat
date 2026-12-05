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
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('admin_copy_paused')->default(false);
            $table->unsignedInteger('admin_copy_pause_version')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('users')->where('admin_copy_paused', true)->orWhere('admin_copy_pause_version', '>', 0)->exists()) {
            throw new RuntimeException('Cannot remove administrative copy pause history or active holds.');
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['admin_copy_paused', 'admin_copy_pause_version']);
        });
    }
};
