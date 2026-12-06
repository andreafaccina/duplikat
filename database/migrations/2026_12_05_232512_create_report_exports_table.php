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
        Schema::create('report_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('request_key');
            $table->char('payload_hash', 64);
            $table->string('source', 16);
            $table->json('filters');
            $table->unsignedBigInteger('watermark')->default(0);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('generation')->default(1);
            $table->uuid('run_token')->nullable();
            $table->string('disk', 64);
            $table->string('file_key', 100);
            $table->unsignedInteger('rows')->default(0);
            $table->unsignedBigInteger('bytes')->default(0);
            $table->string('error_code', 40)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('last_cleanup_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'request_key']);
            $table->index(['user_id', 'id']);
            $table->index(['user_id', 'status', 'expires_at']);
            $table->index(['status', 'lease_expires_at']);
            $table->index(['expires_at', 'id']);
            $table->index(['last_cleanup_at', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('report_exports')->exists()) {
            throw new RuntimeException('Cannot remove the export ledger while export requests and private file references remain.');
        }
        Schema::dropIfExists('report_exports');
    }
};
