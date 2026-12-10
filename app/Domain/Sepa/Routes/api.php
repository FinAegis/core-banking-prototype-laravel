<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Sepa\PayeeCheckController;
use App\Http\Controllers\Api\Sepa\SepaAccountController;
use App\Http\Controllers\Api\Sepa\SepaPaymentController;
use Illuminate\Support\Facades\Route;

// SEPA credit transfers (off unless SEPA_ENABLED=true).
Route::prefix('v1/sepa')->name('api.sepa.')
    ->middleware(['sepa.enabled', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/account', [SepaAccountController::class, 'show'])->name('account');
        Route::get('/payments', [SepaPaymentController::class, 'index'])->name('payments.index');
        Route::get('/payments/{payment}', [SepaPaymentController::class, 'show'])->name('payments.show');
        Route::post('/payments', [SepaPaymentController::class, 'store'])
            ->middleware(['idempotency.required', 'api.rate_limit:mutation'])
            ->name('payments.store');
        // Verification of Payee. The limit keeps anyone from reading the
        // names behind IBANs in bulk.
        Route::post('/payee-checks', [PayeeCheckController::class, 'store'])
            ->middleware(['scope:write', 'throttle:30,1'])
            ->name('payee-checks.store');
    });
