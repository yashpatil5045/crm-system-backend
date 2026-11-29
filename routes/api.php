<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DestinationController;
use App\Http\Controllers\FacebookController;
use App\Http\Controllers\GoogleAdsController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LogsController;
use App\Http\Controllers\SourceController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Public endpoints
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:30,1');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:30,1');

Route::get('/facebook/callback', [FacebookController::class, 'callback']);
Route::match(['get', 'post'], '/facebook/webhook', [FacebookController::class, 'webhook']);
Route::get('/google-ads/callback', [GoogleAdsController::class, 'callback']);
Route::post('/hook/{token}', [WebhookController::class, 'receive'])->middleware('throttle:120,1');

// Authenticated endpoints
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/stats', [StatsController::class, 'index']);

    Route::get('/leads', [LeadController::class, 'index']);
    Route::get('/leads/{id}', [LeadController::class, 'show']);
    Route::patch('/leads/{id}', [LeadController::class, 'update']);

    Route::get('/sources', [SourceController::class, 'index']);
    Route::post('/sources', [SourceController::class, 'store']);
    Route::patch('/sources/{id}', [SourceController::class, 'update']);
    Route::delete('/sources/{id}', [SourceController::class, 'destroy']);

    Route::get('/facebook/connect', [FacebookController::class, 'connect']);
    Route::get('/facebook/pages', [FacebookController::class, 'pages']);
    Route::post('/facebook/pages/{id}/connect', [FacebookController::class, 'connectPage']);
    Route::post('/facebook/pages/{id}/sync-forms', [FacebookController::class, 'syncForms']);
    Route::delete('/facebook/pages/{id}', [FacebookController::class, 'disconnectPage']);

    Route::get('/google-ads/connect', [GoogleAdsController::class, 'connect']);
    Route::get('/google-ads/accounts', [GoogleAdsController::class, 'accounts']);
    Route::post('/google-ads/accounts/{id}/toggle', [GoogleAdsController::class, 'toggle']);
    Route::post('/google-ads/accounts/{id}/sync', [GoogleAdsController::class, 'sync']);

    Route::get('/destinations', [DestinationController::class, 'index']);
    Route::post('/destinations', [DestinationController::class, 'store']);
    Route::patch('/destinations/{id}', [DestinationController::class, 'update']);
    Route::delete('/destinations/{id}', [DestinationController::class, 'destroy']);
    Route::post('/destinations/{id}/test', [DestinationController::class, 'test']);

    Route::get('/logs/events', [LogsController::class, 'events']);
    Route::get('/logs/deliveries', [LogsController::class, 'deliveries']);
    Route::post('/logs/deliveries/{id}/retry', [LogsController::class, 'retryDelivery']);
    Route::post('/logs/events/{id}/replay', [LogsController::class, 'replayEvent']);
});
