<?php

use App\Http\Controllers\TerminalExchangeController;
use App\Http\Middleware\AuthenticateTerminal;
use Illuminate\Support\Facades\Route;

Route::post('terminal/v1/exchange', TerminalExchangeController::class)->middleware(['throttle:terminal-ingress', AuthenticateTerminal::class]);
