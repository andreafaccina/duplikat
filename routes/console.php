<?php

use App\Services\Billing\AxerveClient;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('runtime:heartbeat scheduler --ttl=180')->everyMinute();

Schedule::command('ctrader:maintain')->everyMinute()->withoutOverlapping(30)->onOneServer()->runInBackground();

Schedule::command('billing:renew-axerve --limit=100')->everyMinute()->withoutOverlapping(30)
    ->when(fn (): bool => app(AxerveClient::class)->configured());

Schedule::command('alerts:scan --limit=100')->everyMinute()->withoutOverlapping(10)->onOneServer()
    ->when(fn (): bool => (bool) config('alerts.enabled'));

Schedule::command('report-exports:prune --limit=100')->hourly()->withoutOverlapping(10)->onOneServer();

Schedule::command('runtime:prune --retention=86400 --limit=500')->hourly()->withoutOverlapping(10)->onOneServer();
