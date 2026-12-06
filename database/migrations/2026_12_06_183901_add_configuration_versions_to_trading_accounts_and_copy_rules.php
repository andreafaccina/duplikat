<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['trading_accounts', 'copy_rules'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedInteger('config_version')->default(0);
            });
        }
    }

    public function down(): void
    {
        foreach (['trading_accounts', 'copy_rules'] as $name) {
            if (DB::table($name)->where('config_version', '>', 0)->exists()) {
                throw new RuntimeException('Le versioni di configurazione sono già in uso e non possono essere rimosse.');
            }
        }

        foreach (['trading_accounts', 'copy_rules'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('config_version');
            });
        }
    }
};
