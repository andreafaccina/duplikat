<?php

namespace App\Services\Billing;

use App\Models\BillingProviderSetting;

class ProviderRegistry
{
    public function __construct(private StripeClient $stripe, private PayPalClient $paypal, private AxerveClient $axerve) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return BillingProviderSetting::orderBy('id')->get()->map(fn (BillingProviderSetting $setting): array => $this->describe($setting))->all();
    }

    /** @return array<string, mixed> */
    public function get(string $code): array
    {
        return $this->describe(BillingProviderSetting::where('code', $code)->firstOrFail());
    }

    /** @return array<string, mixed> */
    private function describe(BillingProviderSetting $setting): array
    {
        $configured = match ($setting->code) {
            'stripe' => $this->stripe->configured(),
            'paypal' => $this->paypal->configured(),
            'bancasella' => $this->axerve->configured(),
            default => false,
        };
        $mode = match ($setting->code) {
            'stripe' => config('billing.stripe.mode', 'test'),
            'paypal' => config('paypal.mode', 'sandbox'),
            'bancasella' => config('axerve.mode', 'sandbox'),
            default => 'unavailable',
        };

        return ['code' => $setting->code, 'name' => $setting->name, 'enabled' => $setting->enabled, 'configured' => $configured,
            'available' => $setting->enabled && $configured, 'mode' => $mode,
            'capabilities' => ['subscriptions' => true, 'portal' => $setting->code === 'stripe', 'cancel' => $setting->code !== 'stripe']];
    }
}
