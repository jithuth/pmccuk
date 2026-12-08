<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\MemberApiController;

/*
|--------------------------------------------------------------------------
| PMCC-UK Member Mobile Application API Routes (v1)
|--------------------------------------------------------------------------
*/

// Top-level health check endpoint
Route::get('/health', [MemberApiController::class, 'health']);

Route::prefix('v1')->group(function () {
    // System Health & Diagnostics
    Route::get('/health', [MemberApiController::class, 'health']);

    // Auth (rate-limited)
    Route::post('/auth/login', [MemberApiController::class, 'login'])->middleware('throttle:login');
    Route::post('/auth/logout', [MemberApiController::class, 'logout']);

    // Member Endpoints (Authenticated via Bearer Token)
    Route::get('/member/profile', [MemberApiController::class, 'profile']);
    Route::get('/member/card', [MemberApiController::class, 'digitalCard']);
    Route::get('/member/tickets', [MemberApiController::class, 'tickets']);
    Route::get('/member/transactions', [MemberApiController::class, 'transactions']);

    // Public & Community Endpoints
    Route::get('/community/events', [MemberApiController::class, 'events']);
    Route::get('/community/offers', [MemberApiController::class, 'offers']);
});

// WhatsApp Two-Way Interactive Daemon Webhook
Route::post('/whatsapp/webhook', [\App\Http\Controllers\WhatsAppWebhookController::class, 'handle'])->name('api.whatsapp.webhook');
