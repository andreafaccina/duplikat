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
        Schema::create('terminal_event_streams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('trading_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('terminal_link_id')->constrained()->restrictOnDelete();
            $table->uuid('stream_id');
            $table->string('environment', 8);
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->boolean('capture_complete')->default(true);
            $table->timestamps();
            $table->unique(['terminal_link_id', 'stream_id'], 'terminal_event_stream_identity');
        });
        Schema::create('terminal_master_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('terminal_event_stream_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('trading_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('terminal_link_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->char('event_id', 64);
            $table->string('kind', 12);
            $table->string('position_ref', 100);
            $table->unsignedBigInteger('captured_at_ms');
            $table->json('payload');
            $table->timestamp('created_at');
            $table->unique(['terminal_event_stream_id', 'sequence'], 'terminal_event_stream_sequence');
            $table->index(['user_id', 'trading_account_id', 'id'], 'terminal_event_owner_account_page');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('terminal_master_events')->exists()) {
            throw new RuntimeException('Persisted master events must be preserved; use a forward migration.');
        }
        Schema::dropIfExists('terminal_master_events');
        Schema::dropIfExists('terminal_event_streams');
    }
};
