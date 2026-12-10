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
        Schema::create('billing_plan_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_subscription_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_plan_id')->constrained()->restrictOnDelete();
            $table->uuid('change_key')->unique();
            $table->uuid('request_key')->nullable();
            $table->string('provider', 20);
            $table->string('status', 30)->default('quoted');
            $table->json('previous_snapshot');
            $table->json('target_snapshot');
            $table->unsignedInteger('subscription_version');
            $table->bigInteger('quoted_total_cents')->default(0);
            $table->unsignedBigInteger('amount_due_cents')->default(0);
            $table->string('provider_item_id')->nullable();
            $table->string('provider_invoice_id')->nullable();
            $table->text('approval_url')->nullable();
            $table->timestamp('proration_at')->nullable();
            $table->timestamp('effective_at');
            $table->timestamp('expires_at');
            $table->timestamp('consent_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'request_key']);
            $table->index(['user_id', 'status', 'id']);
        });
        Schema::create('billing_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('administrator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('billing_invoice_id')->constrained()->restrictOnDelete();
            $table->uuid('request_key');
            $table->uuid('refund_key')->unique();
            $table->string('provider', 20);
            $table->string('status', 30)->default('submitting');
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency', 3);
            $table->string('reason', 300);
            $table->string('provider_refund_id')->nullable();
            $table->string('provider_payment_id')->nullable();
            $table->unsignedBigInteger('provider_refunded_before')->nullable();
            $table->json('provider_proof')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamps();
            $table->unique(['administrator_id', 'request_key']);
            $table->unique(['provider', 'provider_refund_id']);
            $table->index(['billing_invoice_id', 'status']);
        });
        Schema::create('billing_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_invoice_id')->unique()->constrained()->restrictOnDelete();
            $table->string('provider', 20);
            $table->string('provider_reference');
            $table->unsignedBigInteger('amount_cents');
            $table->string('currency', 3);
            $table->timestamp('paid_at');
            $table->string('delivery_status', 20)->default('queued');
            $table->timestamp('delivery_started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_receipts');
        Schema::dropIfExists('billing_refunds');
        Schema::dropIfExists('billing_plan_changes');
    }
};
