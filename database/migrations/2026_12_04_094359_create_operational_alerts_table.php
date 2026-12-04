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
        Schema::create('operational_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('fingerprint', 191);
            $table->string('code', 80);
            $table->string('source', 20);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('severity', 10);
            $table->unsignedInteger('issue_count');
            $table->string('status', 12)->default('pending');
            $table->unsignedInteger('generation')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('email_queued_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'fingerprint']);
            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'id']);
            $table->index(['user_id', 'activated_at', 'id'], 'operational_alerts_recent');
            $table->index(['user_id', 'read_at', 'activated_at'], 'operational_alerts_unread');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('operational_email_enabled')->default(false);
            $table->string('operational_email_min_severity', 10)->default('critical');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('operational_alerts');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['operational_email_enabled', 'operational_email_min_severity']);
        });
    }
};
