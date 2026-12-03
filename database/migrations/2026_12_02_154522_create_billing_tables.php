<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_admin')->default(false);
            $table->string('stripe_customer_id')->nullable()->unique();
        });
        Schema::create('billing_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('name', 100);
            $table->string('currency', 3)->default('eur');
            $table->unsignedInteger('monthly_price_cents');
            $table->unsignedInteger('max_copy_pairs');
            $table->unsignedInteger('monthly_trade_limit')->nullable();
            $table->boolean('active')->default(true);
            $table->string('stripe_price_id')->nullable()->unique();
            $table->timestamps();
        });
        Schema::create('billing_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_plan_id')->constrained('billing_plans')->restrictOnDelete();
            $table->string('stripe_subscription_id')->unique();
            $table->string('stripe_customer_id');
            $table->string('stripe_price_id');
            $table->string('status', 30);
            $table->json('plan_snapshot');
            $table->timestamp('paid_until')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->unsignedBigInteger('last_event_created')->nullable();
            $table->unsignedInteger('sync_version')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'status', 'paid_until']);
        });
        Schema::create('billing_checkouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_plan_id')->constrained('billing_plans')->restrictOnDelete();
            $table->uuid('checkout_key')->unique();
            $table->uuid('request_key');
            $table->json('plan_snapshot');
            $table->string('stripe_session_id')->nullable()->unique();
            $table->string('stripe_subscription_id')->nullable();
            $table->text('url')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('status', 30)->default('creating');
            $table->string('error_code')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'request_key']);
        });
        Schema::create('billing_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_subscription_id')->nullable()->constrained('billing_subscriptions')->restrictOnDelete();
            $table->string('stripe_invoice_id')->unique();
            $table->unsignedBigInteger('amount_paid');
            $table->string('currency', 3);
            $table->string('status', 30);
            $table->timestamp('paid_at')->nullable();
            $table->text('hosted_invoice_url')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });
        Schema::create('billing_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('stripe_event_id')->unique();
            $table->string('type', 100);
            $table->string('payload_hash', 64);
            $table->string('status', 20)->default('received');
            $table->unsignedBigInteger('stripe_created');
            $table->timestamps();
        });
        Schema::create('billing_usage_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('period_start');
            $table->unsignedInteger('reserved_count')->default(0);
            $table->unsignedInteger('consumed_count')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'period_start']);
        });
        Schema::create('billing_usages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reference', 100);
            $table->date('period_start');
            $table->string('status', 20)->default('reserved');
            $table->timestamps();
            $table->unique(['user_id', 'reference']);
            $table->index(['user_id', 'period_start', 'status']);
        });
        DB::table('billing_plans')->insert([
            'code' => 'free', 'name' => 'Free', 'currency' => 'eur', 'monthly_price_cents' => 0,
            'max_copy_pairs' => 1, 'monthly_trade_limit' => 60, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        foreach (['billing_usages', 'billing_usage_periods', 'billing_webhook_events', 'billing_invoices', 'billing_checkouts', 'billing_subscriptions', 'billing_plans'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['stripe_customer_id']);
            $table->dropColumn(['is_admin', 'stripe_customer_id']);
        });
    }
};
