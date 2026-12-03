<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        config(['queue.connections.database.connection' => config('database.default'), 'queue.connections.database.after_commit' => false]);
        RateLimiter::for('login', fn (Request $r) => [Limit::perMinute(10)->by($r->ip()), Limit::perMinute(5)->by(hash('sha256', strtolower((string) $r->input('email'))))]);
        RateLimiter::for('registration', fn (Request $r) => Limit::perHour(10)->by($r->ip()));
        RateLimiter::for('ctrader-sync', fn (Request $r) => Limit::perMinute(2)->by((string) $r->user()->id));
        RateLimiter::for('terminal-ingress', fn (Request $r) => Limit::perMinute(600)->by(hash('sha256', (string) $r->bearerToken())));
        RateLimiter::for('terminal-control', fn (Request $r) => Limit::perMinute(600)->by(hash('sha256', (string) $r->bearerToken())));
        RateLimiter::for('trading-api', fn (Request $r) => Limit::perMinute(180)->by((string) $r->user()->id));
        RateLimiter::for('billing-checkout', fn (Request $r) => Limit::perMinute(10)->by((string) $r->user()->id));
        RateLimiter::for('billing-webhooks', fn (Request $r) => Limit::perMinute(6000)->by($r->ip()));
    }
}
