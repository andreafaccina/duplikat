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
                $table->index(['user_id', 'status', 'created_at'], $name.'_monitoring_state');
            });
        }
        Schema::table('terminal_commands', function (Blueprint $table) {
            $table->index(['user_id', 'confirmed_at_ms', 'id'], 'terminal_commands_monitoring_latency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['copy_executions', 'terminal_commands', 'ctrader_commands'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex($name.'_monitoring_state');
            });
        }
        Schema::table('terminal_commands', function (Blueprint $table) {
            $table->dropIndex('terminal_commands_monitoring_latency');
        });
    }
};
