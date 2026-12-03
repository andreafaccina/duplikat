<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BillingPlanController;
use App\Http\Controllers\BillingProviderController;
use App\Http\Controllers\CTraderController;
use App\Http\Controllers\TerminalController;
use App\Http\Controllers\TradingController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('app');
});

// Session authenticated JSON API, deliberately in web middleware for CSRF.
Route::prefix('api/v1')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:registration');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::middleware(['auth', 'throttle:trading-api'])->group(function () {
        Route::get('/billing', [BillingController::class, 'index']);
        Route::post('/billing/checkout', [BillingController::class, 'checkout'])->middleware('throttle:billing-checkout');
        Route::post('/billing/portal', [BillingController::class, 'portal'])->middleware('throttle:billing-checkout');
        Route::post('/billing/subscription/cancel', [BillingController::class, 'cancel'])->middleware('throttle:billing-checkout');
        Route::get('/admin/billing-providers', [BillingProviderController::class, 'index']);
        Route::patch('/admin/billing-providers/{code}', [BillingProviderController::class, 'update'])->whereIn('code', ['stripe', 'paypal', 'bancasella']);
        Route::get('/admin/billing-plans', [BillingPlanController::class, 'index']);
        Route::post('/admin/billing-plans', [BillingPlanController::class, 'store']);
        Route::patch('/admin/billing-plans/{id}', [BillingPlanController::class, 'update'])->whereNumber('id');
        Route::get('/terminals', [TerminalController::class, 'index']);
        Route::post('/terminals', [TerminalController::class, 'store']);
        Route::post('/terminals/{id}/rotate', [TerminalController::class, 'rotate'])->whereNumber('id');
        Route::delete('/terminals/{id}', [TerminalController::class, 'destroy'])->whereNumber('id');
        Route::post('/terminal-commands/{id}/retry', [TerminalController::class, 'retry'])->whereNumber('id');
        Route::get('/terminals/download/{platform}', [TerminalController::class, 'download'])->whereIn('platform', ['mt4', 'mt5', 'common']);
        Route::get('/ctrader/status', [CTraderController::class, 'status'])->name('ctrader.status');
        Route::get('/ctrader/connect', [CTraderController::class, 'redirect'])->name('ctrader.connect');
        Route::get('/ctrader/callback', [CTraderController::class, 'callback'])->name('ctrader.callback');
        Route::post('/ctrader/sync', [CTraderController::class, 'sync'])->middleware('throttle:ctrader-sync');
        Route::delete('/ctrader/connection', [CTraderController::class, 'disconnect']);
        Route::post('/ctrader/commands/{id}/retry', [CTraderController::class, 'retry'])->whereNumber('id');
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/overview', [TradingController::class, 'overview']);
        Route::get('/accounts', [TradingController::class, 'accounts']);
        Route::post('/accounts', [TradingController::class, 'createAccount']);
        Route::patch('/accounts/{id}', [TradingController::class, 'updateAccount'])->whereNumber('id');
        Route::post('/rules', [TradingController::class, 'createRule']);
        Route::patch('/rules/{id}', [TradingController::class, 'updateRule'])->whereNumber('id');
        Route::put('/copy-pause', [TradingController::class, 'pause']);
        Route::post('/paper-events', [TradingController::class, 'event']);
        Route::get('/executions', [TradingController::class, 'executions']);
        Route::get('/audit', [TradingController::class, 'auditEntries']);
    });
});
