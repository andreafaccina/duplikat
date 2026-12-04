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
        foreach (['copy_executions', 'terminal_commands', 'ctrader_commands'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->index(['user_id', 'created_at', 'id'], $name.'_report_period');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['copy_executions', 'terminal_commands', 'ctrader_commands'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropIndex($name.'_report_period'));
        }
    }
};
