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
        Schema::create('billing_provider_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 80);
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
        foreach (['stripe' => 'Stripe', 'paypal' => 'PayPal', 'bancasella' => 'Banca Sella / Axerve'] as $code => $name) {
            DB::table('billing_provider_settings')->insert(['code' => $code, 'name' => $name, 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->string('paypal_plan_id')->nullable()->unique();
            $table->boolean('bancasella_enabled')->default(false);
        });
        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->string('provider', 20)->default('stripe');
            $table->string('provider_subscription_id')->nullable();
            $table->string('provider_customer_id')->nullable();
            $table->string('provider_status', 40)->nullable();
            $table->unique(['provider', 'provider_subscription_id'], 'billing_subscription_provider_id');
            $table->string('stripe_subscription_id')->nullable()->change();
            $table->string('stripe_customer_id')->nullable()->change();
            $table->string('stripe_price_id')->nullable()->change();
        });
        Schema::table('billing_checkouts', function (Blueprint $table): void {
            $table->string('provider', 20)->default('stripe');
            $table->string('provider_session_id')->nullable();
            $table->string('provider_subscription_id')->nullable();
            $table->string('provider_customer_id')->nullable();
            $table->unique(['provider', 'provider_session_id'], 'billing_checkout_provider_session');
        });
        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->string('provider', 20)->default('stripe');
            $table->string('provider_invoice_id')->nullable();
            $table->unique(['provider', 'provider_invoice_id'], 'billing_invoice_provider_id');
            $table->string('stripe_invoice_id')->nullable()->change();
        });
        Schema::table('billing_webhook_events', function (Blueprint $table): void {
            $table->string('provider', 20)->default('stripe');
            $table->string('provider_event_id')->nullable();
            $table->unique(['provider', 'provider_event_id'], 'billing_webhook_provider_event');
            $table->string('stripe_event_id')->nullable()->change();
        });
        DB::table('billing_subscriptions')->update(['provider_subscription_id' => DB::raw('stripe_subscription_id'), 'provider_customer_id' => DB::raw('stripe_customer_id'), 'provider_status' => DB::raw('status')]);
        DB::table('billing_checkouts')->update(['provider_session_id' => DB::raw('stripe_session_id'), 'provider_subscription_id' => DB::raw('stripe_subscription_id')]);
        DB::table('billing_invoices')->update(['provider_invoice_id' => DB::raw('stripe_invoice_id')]);
        DB::table('billing_webhook_events')->update(['provider_event_id' => DB::raw('stripe_event_id')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['billing_subscriptions', 'billing_checkouts', 'billing_invoices', 'billing_webhook_events'] as $table) {
            if (DB::table($table)->where('provider', '!=', 'stripe')->exists()) {
                throw new RuntimeException('Cannot remove multi-provider billing while non-Stripe records exist.');
            }
        }
        Schema::table('billing_webhook_events', function (Blueprint $table): void {
            $table->dropUnique('billing_webhook_provider_event');
            $table->dropColumn(['provider', 'provider_event_id']);
            $table->string('stripe_event_id')->nullable(false)->change();
        });
        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->dropUnique('billing_invoice_provider_id');
            $table->dropColumn(['provider', 'provider_invoice_id']);
            $table->string('stripe_invoice_id')->nullable(false)->change();
        });
        Schema::table('billing_checkouts', function (Blueprint $table): void {
            $table->dropUnique('billing_checkout_provider_session');
            $table->dropColumn(['provider', 'provider_session_id', 'provider_subscription_id', 'provider_customer_id']);
        });
        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->dropUnique('billing_subscription_provider_id');
            $table->dropColumn(['provider', 'provider_subscription_id', 'provider_customer_id', 'provider_status']);
            $table->string('stripe_subscription_id')->nullable(false)->change();
            $table->string('stripe_customer_id')->nullable(false)->change();
            $table->string('stripe_price_id')->nullable(false)->change();
        });
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->dropUnique(['paypal_plan_id']);
            $table->dropColumn(['paypal_plan_id', 'bancasella_enabled']);
        });
        Schema::dropIfExists('billing_provider_settings');
    }
};
