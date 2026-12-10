<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Http\Controllers\FinCardWebhookController;
use App\Domain\CardIssuance\Http\Controllers\LepoWebhookController;
use App\Domain\CardIssuance\Http\Controllers\WaitlistDepositController;
use App\Domain\CardIssuance\Webhooks\CardWaitlistWebhookController;
use App\Http\Controllers\Api\CardIssuance\CardController;
use App\Http\Controllers\Api\CardIssuance\CardholderController;
use App\Http\Controllers\Api\CardIssuance\CardIssuedController;
use App\Http\Controllers\Api\CardIssuance\CardOnboardingController;
use App\Http\Controllers\Api\CardIssuance\CardTopUpController;
use App\Http\Controllers\Api\CardIssuance\CardTransactionWebhookController;
use App\Http\Controllers\Api\CardIssuance\CardWithdrawalController;
use App\Http\Controllers\Api\CardIssuance\FinCardAccountController;
use App\Http\Controllers\Api\CardIssuance\FinCardCardController;
use App\Http\Controllers\Api\CardIssuance\FinCardDevController;
use App\Http\Controllers\Api\CardIssuance\FinCardOnboardingController;
use App\Http\Controllers\Api\CardIssuance\JitFundingWebhookController;
use Illuminate\Support\Facades\Route;

// Plan B Slice 5 — Card waitlist deposit endpoints.
// /waitlist/deposit + /waitlist/deposit/cancel are protected by Sanctum +
// idempotency.required (Idempotency-Key header). /waitlist/entry is a
// read-only Sanctum endpoint (no idempotency).
Route::prefix('v1/cards/waitlist')->name('api.cards.waitlist.')
    ->middleware(['auth:sanctum'])
    ->group(function (): void {
        Route::middleware(['idempotency.required'])->group(function (): void {
            Route::post('/deposit', [WaitlistDepositController::class, 'start'])
                ->name('deposit.start');
            Route::post('/deposit/cancel', [WaitlistDepositController::class, 'cancel'])
                ->name('deposit.cancel');
        });

        Route::get('/entry', [WaitlistDepositController::class, 'entry'])
            ->name('entry');
    });

// FinCard cardholder onboarding + KYC (Phase 2). Registered BEFORE the generic
// v1/cards group so these specific paths are not swallowed by the greedy
// /v1/cards/{cardId} route. No require.kyc here — these endpoints START the
// FinCard KYC flow (mirrors the Bridge KYC-setup routes); card creation gates
// on a verified cardholder later.
Route::prefix('v1/cards')->name('api.cards.fincard.')
    ->middleware(['auth:sanctum'])
    ->group(function (): void {
        // Provider-neutral: Lepo is served by CardOnboardingController, FinCard
        // users are handed on to the FinCard controllers.
        Route::get('/onboarding', [CardOnboardingController::class, 'onboarding'])->name('onboarding');
        Route::get('/reference/card-types', [FinCardOnboardingController::class, 'cardTypes'])->middleware('card.api:fincard')->name('reference.card-types');
        Route::get('/cardholder', [CardOnboardingController::class, 'status'])->name('cardholder.status');
        Route::post('/kyc/documents', [FinCardOnboardingController::class, 'uploadDocument'])
            ->middleware(['card.api:fincard', 'api.rate_limit:mutation'])
            ->name('kyc.documents');
        Route::post('/cardholder', [CardOnboardingController::class, 'createCardholder'])
            ->middleware(['idempotency.required', 'api.rate_limit:mutation'])
            ->name('cardholder.create');

        // Funding (Phase 3) — account balance, deposit coins, crypto address.
        Route::post('/kyc/session', [CardOnboardingController::class, 'startKyc'])
            ->middleware('api.rate_limit:mutation')
            ->name('kyc.session');
        Route::get('/account', [CardOnboardingController::class, 'account'])->name('account');
        Route::get('/account/coins', [FinCardAccountController::class, 'coins'])->middleware('card.api:fincard')->name('account.coins');
        Route::post('/account/deposit-address', [FinCardAccountController::class, 'depositAddress'])
            ->middleware(['card.api:fincard', 'idempotency.required', 'api.rate_limit:mutation'])
            ->name('account.deposit-address');

        // DEV/QA ONLY — simulate an inbound deposit to exercise the funding UI
        // without a chain deposit or FinCard creds. Registered in non-production
        // ONLY; additionally gated behind FINCARD_DEV_SIMULATE_ENABLED in the
        // controller. Credits the LOCAL balance mirror + fires the same
        // fincard.account.funded broadcast a real webhook would.
        if (! app()->environment('production')) {
            Route::post('/dev/simulate-deposit', [FinCardDevController::class, 'simulateDeposit'])
                ->middleware(['idempotency.required', 'api.rate_limit:mutation'])
                ->name('dev.simulate-deposit');
        }

        // Provider-neutral cards: Lepo is served by CardIssuedController, FinCard
        // users are handed on to FinCardCardController.
        Route::prefix('/issued')->name('issued.')->group(function (): void {
            Route::get('/', [CardIssuedController::class, 'index'])->name('index');
            Route::post('/', [CardIssuedController::class, 'store'])
                ->middleware(['idempotency.required', 'api.rate_limit:mutation'])->name('store');
            Route::get('/{card}', [CardIssuedController::class, 'show'])->name('show');
            Route::get('/{card}/transactions', [CardIssuedController::class, 'transactions'])->name('transactions');
            Route::get('/{card}/sensitive', [CardIssuedController::class, 'sensitive'])->name('sensitive');
            Route::get('/{card}/3ds/code', [CardIssuedController::class, 'threeDsCode'])->name('3ds.code');
            // Each estimate asks the card provider for a quote, so it is limited
            // like a money call.
            Route::get('/{card}/topups/estimate', [CardTopUpController::class, 'estimate'])->middleware('api.rate_limit:transaction')->name('topups.estimate');
            Route::get('/{card}/topups', [CardTopUpController::class, 'index'])->name('topups.index');
            Route::get('/{card}/topups/{topup}', [CardTopUpController::class, 'show'])->name('topups.show');
            Route::get('/{card}/withdrawals/estimate', [CardWithdrawalController::class, 'estimate'])->middleware('api.rate_limit:transaction')->name('withdrawals.estimate');
            Route::get('/{card}/withdrawals', [CardWithdrawalController::class, 'index'])->name('withdrawals.index');
            Route::get('/{card}/withdrawals/{withdrawal}', [CardWithdrawalController::class, 'show'])->name('withdrawals.show');
            // No Idempotency-Key: the idempotency table keeps a hash of the
            // body, and a 6-digit PIN can be read back from it. Repeating the
            // same PIN is harmless, and LepoCardPins limits attempts per card.
            Route::put('/{card}/pin', [CardIssuedController::class, 'pin'])->middleware('api.rate_limit:mutation')->name('pin');
            Route::middleware(['idempotency.required', 'api.rate_limit:mutation'])->group(function (): void {
                Route::post('/{card}/freeze', [CardIssuedController::class, 'freeze'])->name('freeze');
                Route::post('/{card}/unfreeze', [CardIssuedController::class, 'unfreeze'])->name('unfreeze');
                Route::post('/{card}/cancel', [CardIssuedController::class, 'cancel'])->name('cancel');
                Route::post('/{card}/topups', [CardTopUpController::class, 'store'])->name('topups.store');
                Route::patch('/{card}/topups/{topup}', [CardTopUpController::class, 'update'])->name('topups.update');
                Route::post('/{card}/topups/{topup}/cancel', [CardTopUpController::class, 'cancel'])->name('topups.cancel');
                Route::post('/{card}/withdrawals', [CardWithdrawalController::class, 'store'])->name('withdrawals.store');
                Route::post('/{card}/withdrawals/{withdrawal}/confirm', [CardWithdrawalController::class, 'confirm'])->name('withdrawals.confirm');
                Route::post('/{card}/withdrawals/{withdrawal}/resend-code', [CardWithdrawalController::class, 'resendCode'])->name('withdrawals.resend-code');
            });
        });

        // Card lifecycle (Phase 4) — namespaced under /fincard/* to avoid the
        // generic card routes. Sensitive PAN/CVV is fetched on demand, never stored.
        Route::prefix('/fincard')->name('cards.')->middleware('card.api:fincard')->group(function (): void {
            Route::get('/', [FinCardCardController::class, 'index'])->name('index');
            Route::post('/open', [FinCardCardController::class, 'open'])
                ->middleware(['idempotency.required', 'api.rate_limit:mutation'])->name('open');
            Route::get('/{cardId}', [FinCardCardController::class, 'show'])->name('show');
            Route::get('/{cardId}/sensitive', [FinCardCardController::class, 'sensitive'])->name('sensitive');
            Route::get('/{cardId}/transactions', [FinCardCardController::class, 'transactions'])->name('transactions');
            Route::middleware(['idempotency.required', 'api.rate_limit:mutation'])->group(function (): void {
                Route::post('/{cardId}/freeze', [FinCardCardController::class, 'freeze'])->name('freeze');
                Route::post('/{cardId}/unfreeze', [FinCardCardController::class, 'unfreeze'])->name('unfreeze');
                Route::post('/{cardId}/cancel', [FinCardCardController::class, 'cancel'])->name('cancel');
                Route::post('/{cardId}/topup', [FinCardCardController::class, 'topUp'])->name('topup');
                Route::post('/{cardId}/withdraw', [FinCardCardController::class, 'withdraw'])->name('withdraw');
            });
        });
    });

Route::prefix('v1/cards')->name('api.cards.')->group(function () {
    // Authenticated endpoints. Closed unless the older card API is on
    // (CARD_LEGACY_API_ENABLED; by default only with the demo issuer).
    Route::middleware(['auth:sanctum', 'card.api:legacy'])->group(function () {
        Route::get('/', [CardController::class, 'index'])->name('index');
        Route::post('/', [CardController::class, 'store'])
            ->middleware('transaction.rate_limit:card_provision')
            ->name('store');
        Route::post('/provision', [CardController::class, 'provision'])
            ->middleware('transaction.rate_limit:card_provision')
            ->name('provision');
        Route::get('/{cardId}', [CardController::class, 'show'])->name('show');
        Route::patch('/{cardId}', [CardController::class, 'update'])->name('update');
        Route::get('/{cardId}/transactions', [CardController::class, 'transactions'])->name('transactions');
        Route::post('/{cardId}/freeze', [CardController::class, 'freeze'])->name('freeze');
        Route::delete('/{cardId}/freeze', [CardController::class, 'unfreeze'])->name('unfreeze');
        Route::delete('/{cardId}', [CardController::class, 'cancel'])->name('cancel');
    });
});

// Plan B Slice 5 — Stripe Checkout webhook for card deposits. Signature
// verified inside the controller via STRIPE_CARDS_WEBHOOK_SECRET (distinct
// from /webhooks/stripe/subscriptions). Dedup via processed_webhook_events
// (provider='stripe_cards').
Route::post('webhooks/stripe/cards', [CardWaitlistWebhookController::class, 'handle'])
    ->middleware('api.rate_limit:webhook')
    ->name('api.webhooks.stripe.cards');

// Cardholder management
Route::prefix('v1/cardholders')->name('api.cardholders.')->middleware(['auth:sanctum', 'card.api:legacy'])->group(function () {
    Route::get('/', [CardholderController::class, 'index'])->name('index');
    Route::post('/', [CardholderController::class, 'store'])->name('store');
    Route::get('/{id}', [CardholderController::class, 'show'])->name('show');
});

// FinCard (FinHub) platform webhook — single endpoint for card lifecycle,
// authorization, 3DS, cardholder-KYC, work-order and crypto-wallet events.
// Authenticated by RSA signature inside the controller (not Sanctum); FinCard
// retries on non-success, so processing is idempotent via
// processed_webhook_events (provider='fincard').
Route::post('v1/webhooks/fincard', [FinCardWebhookController::class, 'handle'])
    ->middleware('api.rate_limit:webhook')
    ->name('api.v1.webhooks.fincard');

// Lepo Finance webhook — public (Lepo signs with HMAC-SHA256 over the raw
// body), deduplicated on processed_webhook_events (provider='lepo') and
// processed in a queued job.
Route::post('v1/webhooks/lepo', [LepoWebhookController::class, 'handle'])
    ->middleware('api.rate_limit:webhook')
    ->name('api.webhooks.lepo');

// Card issuer webhook endpoints (CRITICAL: <2000ms latency budget)
Route::prefix('webhooks/card-issuer')->name('api.webhooks.card.')
    ->middleware(['api.rate_limit:webhook', 'webhook.signature:marqeta'])
    ->group(function () {
        Route::post('/authorization', [JitFundingWebhookController::class, 'handleAuthorization'])->name('authorization');
        Route::post('/settlement', [JitFundingWebhookController::class, 'settlement'])->name('settlement');
        Route::post('/transaction', [CardTransactionWebhookController::class, 'handleTransaction'])->name('transaction');
    });
