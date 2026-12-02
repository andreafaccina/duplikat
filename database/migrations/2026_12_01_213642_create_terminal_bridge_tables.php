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
        Schema::create('terminal_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('trading_account_id')->unique()->constrained()->restrictOnDelete();
            $t->string('platform', 8);
            $t->string('login', 40);
            $t->string('server', 80);
            $t->string('token_hash', 64)->unique();
            $t->string('status', 20)->default('waiting');
            $t->string('session_id', 100)->nullable();
            $t->unsignedBigInteger('last_sequence')->default(0);
            $t->string('last_request_hash', 64)->nullable();
            $t->text('last_response')->nullable();
            $t->timestamp('lease_expires_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
            $t->unique(['platform', 'login', 'server'], 'terminal_broker_identity');
            $t->index(['user_id', 'status']);
        });
        Schema::create('terminal_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('terminal_link_id')->unique()->constrained()->restrictOnDelete();
            $t->json('account_state');
            $t->json('symbols');
            $t->json('positions');
            $t->boolean('continuity_ok');
            $t->timestamp('observed_at');
            $t->timestamps();
        });
        Schema::create('terminal_copies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('copy_rule_id')->constrained()->restrictOnDelete();
            $t->string('source_position_ref', 80);
            $t->string('follower_ticket', 40)->nullable();
            $t->string('symbol', 40);
            $t->string('side', 4);
            $t->unsignedBigInteger('source_initial_volume_micros');
            $t->unsignedBigInteger('follower_initial_volume_micros')->default(0);
            $t->unsignedBigInteger('follower_volume_micros')->default(0);
            $t->string('status', 24)->default('observing');
            $t->timestamps();
            $t->unique(['copy_rule_id', 'source_position_ref'], 'terminal_source_copy');
            $t->index(['user_id', 'status']);
        });
        Schema::create('terminal_commands', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('terminal_link_id')->constrained()->restrictOnDelete();
            $t->foreignId('terminal_copy_id')->constrained()->restrictOnDelete();
            $t->uuid('command_id')->unique();
            $t->unsignedInteger('magic')->nullable()->unique();
            $t->string('kind', 8);
            $t->json('payload');
            $t->string('status', 24)->default('queued');
            $t->unsignedBigInteger('requested_volume_micros')->default(0);
            $t->unsignedBigInteger('before_volume_micros')->default(0);
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->string('error_code', 80)->nullable();
            $t->timestamps();
            $t->index(['terminal_link_id', 'status']);
            $t->index(['terminal_copy_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('terminal_commands');
        Schema::dropIfExists('terminal_copies');
        Schema::dropIfExists('terminal_snapshots');
        Schema::dropIfExists('terminal_links');
    }
};
