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
        Schema::create('copy_rule_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->char('name_key', 64);
            $table->char('settings_hash', 64);
            $table->unsignedInteger('multiplier_bps');
            $table->unsignedBigInteger('fixed_volume_micros')->nullable();
            $table->json('symbols');
            $table->json('opening_policy')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'name_key']);
            $table->index(['user_id', 'name', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('copy_rule_templates')->exists()) {
            throw new RuntimeException('Cannot remove personal rule templates while saved configurations remain.');
        }
        Schema::dropIfExists('copy_rule_templates');
    }
};
