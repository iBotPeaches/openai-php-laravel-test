<?php

use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\WebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Upload form that hands the browser's file to the OpenAI client in a chosen way.
// Stateless, so it works without sessions, cookies or an app key.
Route::get('/upload', [FileUploadController::class, 'form'])->withoutMiddleware('web');
Route::post('/upload', [FileUploadController::class, 'store'])->withoutMiddleware('web');

// Generic webhook endpoint that logs all incoming messages.
Route::any('/webhook', WebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class]);
