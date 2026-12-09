<?php

use App\Http\Controllers\OperationsController;
use Illuminate\Support\Facades\Route;

Route::get('/health/ready', [OperationsController::class, 'ready']);
Route::get('/metrics', [OperationsController::class, 'metrics']);
