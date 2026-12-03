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
        Schema::table('billing_checkouts', function (Blueprint $table): void {
            $table->unsignedInteger('axerve_sync_version')->default(0);
        });
        Schema::table('billing_renewals', function (Blueprint $table): void {
            $table->unsignedInteger('sync_version')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('billing_renewals', function (Blueprint $table): void {
            $table->dropColumn('sync_version');
        });
        Schema::table('billing_checkouts', function (Blueprint $table): void {
            $table->dropColumn('axerve_sync_version');
        });
    }
};
