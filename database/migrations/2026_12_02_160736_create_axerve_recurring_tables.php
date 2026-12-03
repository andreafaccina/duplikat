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
            $table->timestamp('axerve_consent_at')->nullable();
            $table->string('axerve_consent_version', 60)->nullable();
            $table->timestamp('axerve_agreement_expires_at')->nullable();
        });
        Schema::create('billing_mandates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_subscription_id')->unique()->constrained()->restrictOnDelete();
            $table->string('first_payment_id', 40)->unique();
            $table->string('shop_login', 80);
            $table->text('token');
            $table->string('status', 30)->default('active');
            $table->unsignedInteger('amount_cents');
            $table->string('currency', 3);
            $table->unsignedTinyInteger('anchor_day');
            $table->unsignedTinyInteger('frequency_days')->default(28);
            $table->timestamp('consent_at');
            $table->string('consent_version', 60);
            $table->timestamp('agreement_expires_at');
            $table->timestamp('next_charge_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_charge_at']);
        });
        Schema::create('billing_renewals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_subscription_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_mandate_id')->constrained()->restrictOnDelete();
            $table->string('period_key', 7);
            $table->uuid('request_key')->unique();
            $table->string('provider_payment_id', 40)->nullable()->unique();
            $table->unsignedInteger('amount_cents');
            $table->string('currency', 3);
            $table->string('status', 30)->default('submitting');
            $table->timestamp('due_at');
            $table->timestamp('period_end');
            $table->timestamp('charge_started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamps();
            $table->unique(['billing_subscription_id', 'period_key']);
            $table->index(['status', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_renewals');
        Schema::dropIfExists('billing_mandates');
        Schema::table('billing_checkouts', function (Blueprint $table): void {
            $table->dropColumn(['axerve_consent_at', 'axerve_consent_version', 'axerve_agreement_expires_at']);
        });
    }
};
