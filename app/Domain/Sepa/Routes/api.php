<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Sepa\FinventiWebhookController;
use App\Http\Controllers\Api\Sepa\PayeeCheckController;
use App\Http\Controllers\Api\Sepa\SepaAccountController;
use App\Http\Controllers\Api\Sepa\SepaPaymentController;
use App\Http\Controllers\Api\Sepa\SepaResidenceController;
use Illuminate\Support\Facades\Route;

// SEPA credit transfers (off unless SEPA_ENABLED=true). Only for customers
// with a completed identity check (sepa.identity).
Route::prefix('v1/sepa')->name('api.sepa.')
    ->middleware(['sepa.enabled', 'auth:sanctum', 'sepa.identity'])
    ->group(function (): void {
        Route::get('/account', [SepaAccountController::class, 'show'])->name('account');
        Route::get('/payments', [SepaPaymentController::class, 'index'])->name('payments.index');
        Route::get('/payments/{payment}', [SepaPaymentController::class, 'show'])->name('payments.show');
        Route::post('/payments', [SepaPaymentController::class, 'store'])
            ->middleware(['idempotency.required', 'api.rate_limit:mutation'])
            ->name('payments.store');
        // Verification of Payee. PayeeCheckGate counts every name check
        // against one limit per user on every path (this one, payments,
        // the wallet page, payment rails, GraphQL), so that nobody can read
        // the names behind IBANs in bulk.
        Route::post('/payee-checks', [PayeeCheckController::class, 'store'])
            ->middleware(['scope:write'])
            ->name('payee-checks.store');
    });

// The country where the customer lives. It is asked before SEPA opens
// (ERR_SEPA_017), so it sits outside the identity requirement.
Route::post('v1/sepa/residence', [SepaResidenceController::class, 'store'])
    ->middleware(['sepa.enabled', 'auth:sanctum', 'scope:write', 'throttle:10,1'])
    ->name('api.sepa.residence');

// Finventi payment status webhooks. Signed by Finventi instead of a user
// token; the controller answers 404 unless SEPA_TRANSPORT=finventi.
Route::post('v1/sepa/finventi/webhooks', FinventiWebhookController::class)
    ->middleware(['sepa.enabled', 'throttle:600,1'])
    ->name('api.sepa.finventi.webhooks');
