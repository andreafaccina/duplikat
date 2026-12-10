<?php

use App\Http\Controllers\AxerveCallbackController;
use App\Http\Controllers\PayPalWebhookController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\TerminalDeliveryController;
use App\Http\Controllers\TerminalExchangeController;
use App\Http\Controllers\TerminalFinancialController;
use App\Http\Middleware\AuthenticateTerminal;
use Illuminate\Support\Facades\Route;

Route::post('terminal/v1/exchange', TerminalExchangeController::class)->middleware(['throttle:terminal-ingress', AuthenticateTerminal::class]);
Route::post('terminal/v1/session', [TerminalDeliveryController::class, 'session'])->middleware(['throttle:terminal-control', AuthenticateTerminal::class]);
Route::post('terminal/v1/claim', [TerminalDeliveryController::class, 'claim'])->middleware(['throttle:terminal-control', AuthenticateTerminal::class]);
Route::post('terminal/v1/financial/plan', [TerminalFinancialController::class, 'plan'])->middleware(['throttle:terminal-financial', AuthenticateTerminal::class]);
Route::post('terminal/v1/financial/page', [TerminalFinancialController::class, 'page'])->middleware(['throttle:terminal-financial', AuthenticateTerminal::class]);
Route::post('billing/stripe/webhook', [StripeWebhookController::class, '__invoke'])->middleware('throttle:billing-webhooks');
Route::post('billing/paypal/webhook', [PayPalWebhookController::class, '__invoke'])->middleware('throttle:billing-webhooks');
Route::match(['GET', 'POST'], 'billing/axerve/callback', [AxerveCallbackController::class, '__invoke'])->middleware('throttle:billing-webhooks');
