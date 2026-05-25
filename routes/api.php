<?php

use App\Http\Controllers\Api\V1\LedgerController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\WebhookEndpointController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    // Payments
    Route::post('/payments', [PaymentController::class, 'store']);
    Route::get('/payments/{payment}', [PaymentController::class, 'show']);
    Route::post('/payments/{payment}/authorize', [PaymentController::class, 'authorize']);
    Route::post('/payments/{payment}/capture', [PaymentController::class, 'capture']);
    Route::post('/payments/{payment}/refund', [PaymentController::class, 'refund']);
    Route::post('/payments/{payment}/cancel', [PaymentController::class, 'cancel']);
    Route::get('/payments/{payment}/events', [PaymentController::class, 'events']);

    // Webhook Endpoints
    Route::get('/webhook-endpoints', [WebhookEndpointController::class, 'index']);
    Route::post('/webhook-endpoints', [WebhookEndpointController::class, 'store']);
    Route::delete('/webhook-endpoints/{webhookEndpoint}', [WebhookEndpointController::class, 'destroy']);
    Route::get('/webhook-endpoints/{webhookEndpoint}/deliveries', [WebhookEndpointController::class, 'deliveries']);

    // Ledger
    Route::get('/ledger/accounts', [LedgerController::class, 'accounts']);
    Route::get('/ledger/accounts/{ledgerAccount}/entries', [LedgerController::class, 'entries']);
    Route::get('/ledger/balances', [LedgerController::class, 'balances']);
});
