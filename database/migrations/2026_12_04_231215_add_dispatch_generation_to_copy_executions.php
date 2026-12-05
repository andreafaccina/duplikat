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
        Schema::table('copy_executions', function (Blueprint $table) {
            $table->unsignedInteger('dispatch_generation')->default(1);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('copy_executions')->where('dispatch_generation', '>', 1)->exists()) {
            throw new RuntimeException('Cannot remove paper dispatch generations after an execution has been recovered.');
        }
        Schema::table('copy_executions', fn (Blueprint $table) => $table->dropColumn('dispatch_generation'));
    }
};
