<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('runtime_heartbeats', function (Blueprint $table) {
            $table->id();
            $table->string('component', 40);
            $table->string('instance', 100);
            $table->string('status', 16);
            $table->timestamp('last_seen_at');
            $table->timestamp('expires_at');
            $table->json('details')->nullable();
            $table->unique(['component', 'instance']);
            $table->index(['expires_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('runtime_heartbeats');
    }
};
