<?php

use App\Http\Controllers\WebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Generic webhook endpoint that logs all incoming messages.
Route::any('/webhook', WebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class]);
