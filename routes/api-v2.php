<?php

use App\Http\Controllers\Api\V2\BankIntegrationController;
use App\Http\Controllers\Api\V2\ComplianceController;
use App\Http\Controllers\Api\V2\FinancialInstitutionController;
use App\Http\Controllers\Api\V2\GCUController;
use App\Http\Controllers\Api\V2\PublicApiController;
use App\Http\Controllers\Api\V2\WebhookController;
use App\Http\Middleware\EnforceApiKeyMoneyLimits;
use App\Infrastructure\Domain\DomainManager;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API V2 Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for version 2 of the public API.
| These routes are designed for external developers and third-party integrations.
|
| Demo-domain groups (baskets, banks, gcu governance/voting) gate on the
| same MODULES_DISABLED flags as ModuleRouteLoader / routes/console.php —
| this shared file bypassed the per-domain route loader (#1135 residual).
| GCU trading uses the `module.enabled:Basket` middleware; account
| deposit/withdraw and basket compose/decompose use the
| `feature:ledger.direct_funding_enabled` flag (both evaluated per request). Core v2 surfaces (status, auth, accounts,
| assets, ...) stay ungated.
|
*/

// Public API information endpoints (no authentication required)
Route::get('/', [PublicApiController::class, 'index']);
Route::get('/status', [PublicApiController::class, 'status']);

// Authentication endpoints (public)
Route::prefix('auth')->middleware('api.rate_limit:auth')->group(function () {
    Route::post('/register', [App\Http\Controllers\Api\Auth\RegisterController::class, 'register']);
    Route::post('/login', [App\Http\Controllers\Api\Auth\LoginController::class, 'login'])->middleware('password.signin:login');

    // Token refresh (public — accepts refresh token in body or Authorization header)
    Route::post('/refresh', [App\Http\Controllers\Api\Auth\LoginController::class, 'refresh'])->middleware('throttle:20,1');

    // Protected auth endpoints
    Route::middleware(['auth:sanctum'])->group(function () {
        Route::post('/logout', [App\Http\Controllers\Api\Auth\LoginController::class, 'logout']);
        Route::post('/logout-all', [App\Http\Controllers\Api\Auth\LoginController::class, 'logoutAll']);
        Route::get('/user', [App\Http\Controllers\Api\Auth\LoginController::class, 'user']);
        Route::post('/change-password', [App\Http\Controllers\Api\Auth\PasswordController::class, 'changePassword']);
    });
});

// GCU-specific endpoints (public read access)
Route::prefix('gcu')->group(function () {
    Route::get('/', [GCUController::class, 'index']);
    Route::get('/composition', [GCUController::class, 'composition']);
    Route::get('/value-history', [GCUController::class, 'valueHistory']);
    if (! DomainManager::isDisabledByConfig('Governance')) {
        Route::get('/governance/active-polls', [GCUController::class, 'activePolls']);
    }
    Route::get('/supported-banks', [GCUController::class, 'supportedBanks']);

    // Trading endpoints (authenticated, Basket domain — GCU is a basket asset).
    // Buy and sell move money, so they dedupe on an optional Idempotency-Key
    // before the rate limiter, like the other money routes.
    Route::middleware(['module.enabled:Basket', 'auth:sanctum'])->group(function () {
        Route::post('/buy', [App\Http\Controllers\Api\V2\GCUTradingController::class, 'buy'])
            ->middleware(['idempotency', 'transaction.rate_limit:convert']);
        Route::post('/sell', [App\Http\Controllers\Api\V2\GCUTradingController::class, 'sell'])
            ->middleware(['idempotency', 'transaction.rate_limit:convert']);
        Route::get('/quote', [App\Http\Controllers\Api\V2\GCUTradingController::class, 'quote']);
        Route::get('/trading-limits', [App\Http\Controllers\Api\V2\GCUTradingController::class, 'tradingLimits']);
    });

    // Voting endpoints (Governance domain)
    if (! DomainManager::isDisabledByConfig('Governance')) {
        Route::prefix('voting')->group(function () {
            Route::get('/proposals', [App\Http\Controllers\Api\V2\VotingController::class, 'proposals']);
            Route::get('/proposals/{id}', [App\Http\Controllers\Api\V2\VotingController::class, 'proposalDetails']);

            Route::middleware('auth:sanctum')->group(function () {
                Route::post('/proposals/{id}/vote', [App\Http\Controllers\Api\V2\VotingController::class, 'vote']);
                Route::get('/my-votes', [App\Http\Controllers\Api\V2\VotingController::class, 'myVotes']);
            });
        });
    }
});

// Webhook event types (public information)
Route::get('/webhooks/events', [WebhookController::class, 'events']);

// Financial Institution Onboarding (public endpoints; status and documents
// take the access token returned by /apply)
Route::prefix('financial-institutions')->middleware(['module.enabled:FinancialInstitution', 'api.rate_limit:public'])->group(function () {
    Route::get('/application-form', [FinancialInstitutionController::class, 'getApplicationForm']);
    Route::post('/apply', [FinancialInstitutionController::class, 'submitApplication']);
    Route::get('/application/{applicationNumber}/status', [FinancialInstitutionController::class, 'getApplicationStatus']);
    Route::post('/application/{applicationNumber}/documents', [FinancialInstitutionController::class, 'uploadDocument']);
    Route::get('/api-documentation', [FinancialInstitutionController::class, 'getApiDocumentation']);
});

// Public basket endpoints (read-only, Basket domain)
if (! DomainManager::isDisabledByConfig('Basket')) {
    Route::prefix('baskets')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\BasketController::class, 'index']);
        Route::get('/{code}', [App\Http\Controllers\Api\BasketController::class, 'show']);
        Route::get('/{code}/value', [App\Http\Controllers\Api\BasketController::class, 'getValue']);
        Route::get('/{code}/history', [App\Http\Controllers\Api\BasketController::class, 'getHistory']);
        Route::get('/{code}/performance', [App\Http\Controllers\Api\BasketController::class, 'getPerformance']);
    });
}

// Authenticated endpoints (supports both Sanctum and API Key authentication)
Route::middleware(['auth.api_or_sanctum:read'])->group(function () {
    // POST routes that the JavaScript, PHP and Python SDKs call carry the
    // `idempotency` middleware. The SDKs send an Idempotency-Key header on
    // every POST and repeat it when they retry after a network error or a
    // 5xx, so a retry replays the first response instead of running again.
    // Requests without the header are not affected. It runs before the
    // transaction rate limiter, so a replay does not count as a new transfer.
    //
    // Every route that moves money also carries EnforceApiKeyMoneyLimits,
    // after `idempotency` and the write check: a request signed with an API
    // key must stay within the key's per-transfer and daily limits and may
    // only move money from the owner's (pinned) accounts.

    // User profile endpoint
    Route::get('/profile', function (Illuminate\Http\Request $request) {
        $user = $request->user();

        return response()->json([
            'data' => [
                'id'         => $user->id,
                'name'       => $user->name,
                'email'      => $user->email,
                'uuid'       => $user->uuid,
                'created_at' => $user->created_at,
                'updated_at' => $user->updated_at,
            ],
        ]);
    });
    // Webhook management: platform administrators only. Webhooks have no
    // owner and the dispatcher sends every subscribed event to every active
    // webhook, so they are platform configuration (GHSA-385w-q6j4-5qw6).
    Route::prefix('webhooks')->middleware('is_admin')->group(function () {
        Route::get('/', [WebhookController::class, 'index']);
        Route::post('/', [WebhookController::class, 'store'])->middleware(['idempotency', 'auth.api_or_sanctum:write']);
        Route::get('/{id}', [WebhookController::class, 'show']);
        Route::put('/{id}', [WebhookController::class, 'update'])->middleware('auth.api_or_sanctum:write');
        Route::delete('/{id}', [WebhookController::class, 'destroy'])->middleware('auth.api_or_sanctum:delete');
        Route::get('/{id}/deliveries', [WebhookController::class, 'deliveries']);
    });

    // Include existing V2 endpoints from main api.php
    Route::prefix('accounts')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\AccountController::class, 'index']);
        Route::post('/', [App\Http\Controllers\Api\AccountController::class, 'store'])->middleware(['idempotency', 'auth.api_or_sanctum:write']);
        Route::get('/{uuid}', [App\Http\Controllers\Api\AccountController::class, 'show']);
        Route::delete('/{uuid}', [App\Http\Controllers\Api\AccountController::class, 'destroy'])->middleware('auth.api_or_sanctum:delete');
        Route::post('/{uuid}/freeze', [App\Http\Controllers\Api\AccountController::class, 'freeze'])->middleware(['idempotency', 'auth.api_or_sanctum:write']);
        Route::post('/{uuid}/unfreeze', [App\Http\Controllers\Api\AccountController::class, 'unfreeze'])->middleware(['idempotency', 'auth.api_or_sanctum:write']);

        // Multi-asset operations
        Route::get('/{uuid}/balances', [App\Http\Controllers\Api\AccountBalanceController::class, 'show']);
        Route::post('/{uuid}/deposit', [App\Http\Controllers\Api\TransactionController::class, 'deposit'])->middleware(['feature:ledger.direct_funding_enabled', 'idempotency', 'auth.api_or_sanctum:write', EnforceApiKeyMoneyLimits::on(EnforceApiKeyMoneyLimits::ACCOUNT)]);
        Route::post('/{uuid}/withdraw', [App\Http\Controllers\Api\TransactionController::class, 'withdraw'])->middleware(['feature:ledger.direct_funding_enabled', 'idempotency', 'auth.api_or_sanctum:write', EnforceApiKeyMoneyLimits::on(EnforceApiKeyMoneyLimits::ACCOUNT)]);
        Route::get('/{uuid}/transactions', [App\Http\Controllers\Api\TransactionController::class, 'history']);
        Route::get('/{uuid}/transfers', [App\Http\Controllers\Api\TransferController::class, 'history']);

        // Basket operations (Basket domain)
        if (! DomainManager::isDisabledByConfig('Basket')) {
            Route::prefix('{uuid}/baskets')->group(function () {
                Route::get('/', [App\Http\Controllers\Api\BasketAccountController::class, 'getBasketHoldings']);
                Route::post('/decompose', [App\Http\Controllers\Api\BasketAccountController::class, 'decompose'])->middleware(['feature:ledger.direct_funding_enabled', 'idempotency', 'auth.api_or_sanctum:write', EnforceApiKeyMoneyLimits::on(EnforceApiKeyMoneyLimits::BASKET)]);
                Route::post('/compose', [App\Http\Controllers\Api\BasketAccountController::class, 'compose'])->middleware(['feature:ledger.direct_funding_enabled', 'idempotency', 'auth.api_or_sanctum:write', EnforceApiKeyMoneyLimits::on(EnforceApiKeyMoneyLimits::BASKET)]);
            });
        }
    });

    // Assets (read-only; operators manage assets in the admin panel)
    Route::prefix('assets')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\AssetController::class, 'index']);
        Route::get('/{code}', [App\Http\Controllers\Api\AssetController::class, 'show']);
    });

    // Exchange rates (read-only; operators refresh rates through
    // POST /api/v1/exchange-providers/refresh)
    Route::prefix('exchange-rates')->group(function () {
        Route::get('/', [App\Http\Controllers\Api\ExchangeRateController::class, 'index']);
        Route::get('/{from}/{to}', [App\Http\Controllers\Api\ExchangeRateController::class, 'show']);
        Route::get('/{from}/{to}/convert', [App\Http\Controllers\Api\ExchangeRateController::class, 'convert']);
    });

    // Transfers
    Route::prefix('transfers')->group(function () {
        Route::post('/', [App\Http\Controllers\Api\TransferController::class, 'store'])->middleware(['idempotency', 'transaction.rate_limit:transfer', 'auth.api_or_sanctum:write', EnforceApiKeyMoneyLimits::on(EnforceApiKeyMoneyLimits::TRANSFER)]);
        Route::get('/{uuid}', [App\Http\Controllers\Api\TransferController::class, 'show']);
    });

    // Basket assets (protected operations, Basket domain)
    if (! DomainManager::isDisabledByConfig('Basket')) {
        Route::prefix('baskets')->group(function () {
            Route::post('/', [App\Http\Controllers\Api\BasketController::class, 'store'])->middleware(['idempotency', 'auth.api_or_sanctum:write']);
            Route::post('/{code}/rebalance', [App\Http\Controllers\Api\BasketController::class, 'rebalance'])->middleware(['idempotency', 'auth.api_or_sanctum:write']);
        });
    }

    // Compliance and KYC/AML
    Route::prefix('compliance')->group(function () {
        Route::get('/kyc/status', [ComplianceController::class, 'getKycStatus']);
        // Starting a check and uploading documents change the user's
        // records, so they need write permission (the group only checks read).
        Route::post('/kyc/start', [ComplianceController::class, 'startVerification'])->middleware('auth.api_or_sanctum:write');
        Route::post('/kyc/{verificationId}/document', [ComplianceController::class, 'uploadDocument'])->middleware('auth.api_or_sanctum:write');
        Route::post('/kyc/{verificationId}/selfie', [ComplianceController::class, 'uploadSelfie'])->middleware('auth.api_or_sanctum:write');

        Route::get('/aml/status', [ComplianceController::class, 'getScreeningStatus']);
        Route::post('/aml/request-screening', [ComplianceController::class, 'requestScreening'])->middleware('auth.api_or_sanctum:write');

        Route::get('/risk-profile', [ComplianceController::class, 'getRiskProfile']);
        // A question with a body; it stores nothing, so read is enough.
        Route::post('/check-transaction', [ComplianceController::class, 'checkTransactionEligibility']);
    });

    // Bank Integration endpoints (Banking domain — demo connectors)
    if (! DomainManager::isDisabledByConfig('Banking')) {
        Route::prefix('banks')->group(function () {
            Route::get('/available', [BankIntegrationController::class, 'getAvailableBanks']);
            Route::get('/health/{bankCode}', [BankIntegrationController::class, 'getBankHealth']);
            Route::get('/recommendations', [BankIntegrationController::class, 'getRecommendedBanks']);

            // User bank connections
            Route::get('/connections', [BankIntegrationController::class, 'getUserConnections']);
            Route::post('/connect', [BankIntegrationController::class, 'connectBank'])->middleware('auth.api_or_sanctum:write');
            Route::delete('/disconnect/{bankCode}', [BankIntegrationController::class, 'disconnectBank'])->middleware('auth.api_or_sanctum:delete');

            // Bank accounts
            Route::get('/accounts', [BankIntegrationController::class, 'getBankAccounts']);
            Route::post('/accounts/sync/{bankCode}', [BankIntegrationController::class, 'syncAccounts'])->middleware('auth.api_or_sanctum:write');

            // Balances and transfers
            Route::get('/balance/aggregate', [BankIntegrationController::class, 'getAggregatedBalance']);
            // Moves money, so it needs write permission like the other
            // money routes (the group only checks read).
            Route::post('/transfer', [BankIntegrationController::class, 'initiateTransfer'])->middleware(['idempotency', 'transaction.rate_limit:transfer', 'auth.api_or_sanctum:write', EnforceApiKeyMoneyLimits::on(EnforceApiKeyMoneyLimits::BANK)]);
        });
    }
});
