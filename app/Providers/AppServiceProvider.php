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
        RateLimiter::for('login', fn (Request $r) => [Limit::perMinute(10)->by($r->ip()), Limit::perMinute(5)->by(hash('sha256', strtolower(trim((string) $r->input('email')))))]);
        RateLimiter::for('registration', fn (Request $r) => Limit::perHour(10)->by($r->ip()));
        RateLimiter::for('ctrader-sync', fn (Request $r) => Limit::perMinute(2)->by((string) $r->user()->id));
        RateLimiter::for('terminal-ingress', fn (Request $r) => Limit::perMinute(600)->by(hash('sha256', (string) $r->bearerToken())));
        RateLimiter::for('terminal-financial', fn (Request $r) => Limit::perMinute(30)->by(hash('sha256', (string) $r->bearerToken())));
        RateLimiter::for('economic-report', fn (Request $r) => Limit::perMinute(30)->by((string) $r->user()->id));
        RateLimiter::for('terminal-control', fn (Request $r) => Limit::perMinute(600)->by(hash('sha256', (string) $r->bearerToken())));
        RateLimiter::for('trading-api', fn (Request $r) => Limit::perMinute(180)->by((string) $r->user()->id));
        RateLimiter::for('billing-checkout', fn (Request $r) => Limit::perMinute(10)->by((string) $r->user()->id));
        RateLimiter::for('billing-lifecycle', fn (Request $r) => Limit::perMinute(10)->by((string) $r->user()->id));
        RateLimiter::for('execution-report-export', fn (Request $r) => Limit::perMinute(5)->by((string) $r->user()->id));
        RateLimiter::for('report-export-create', fn (Request $r) => Limit::perHour(5)->by((string) $r->user()->id));
        RateLimiter::for('report-export-control', fn (Request $r) => Limit::perMinute(10)->by((string) $r->user()->id));
        RateLimiter::for('rule-template-create', fn (Request $r) => Limit::perHour(30)->by((string) $r->user()->id));
        RateLimiter::for('rule-template-control', fn (Request $r) => Limit::perMinute(30)->by((string) $r->user()->id));
        RateLimiter::for('rule-volume-preview', fn (Request $r) => Limit::perMinute(30)->by((string) $r->user()->id));
        RateLimiter::for('paper-recovery', fn (Request $r) => Limit::perMinute(5)->by((string) $r->user()->id));
        RateLimiter::for('admin-support', fn (Request $r) => Limit::perMinute(10)->by((string) $r->user()->id));
        RateLimiter::for('billing-webhooks', fn (Request $r) => Limit::perMinute(6000)->by($r->ip()));
        RateLimiter::for('password-recovery', fn (Request $r) => [Limit::perMinute(10)->by($r->ip()), Limit::perMinute(5)->by(hash('sha256', strtolower(trim((string) $r->input('email')))))]);
        RateLimiter::for('two-factor-challenge', fn (Request $r) => [Limit::perMinute(15)->by('ip:'.$r->ip()), Limit::perMinute(5)->by('user:'.($r->session()->get('security.two_factor.user_id') ?? 'guest'))]);
        RateLimiter::for('security-sensitive', fn (Request $r) => [Limit::perMinute(10)->by('ip:'.$r->ip()), Limit::perMinute(5)->by('user:'.$r->user()->id)]);
        RateLimiter::for('verification-resend', fn (Request $r) => [Limit::perHour(30)->by('ip:'.$r->ip()), Limit::perHour(6)->by('user:'.$r->user()->id)]);
        RateLimiter::for('verification-link', fn (Request $r) => Limit::perMinute(30)->by($r->ip()));
    }
}
