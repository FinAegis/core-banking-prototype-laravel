<?php

use App\Http\Controllers\ContactController;
use App\Http\Controllers\GCUController;
use App\Http\Controllers\StatusController;
use App\Http\Controllers\Web\InvestorController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Public Pages — production (Zelta.app) serves app landing at root; demo/other serves full marketing site
Route::get('/', function () {
    if (app()->environment('production')) {
        return view('app');
    }

    return view('welcome');
})->name('home');

// The wallet landing page belongs to zelta.app. On the open-source demo
// (promo pages on) it would duplicate that page under another domain, so
// the demo sends it to zelta.app instead.
Route::get('/app', function () {
    if (config('brand.show_promo_pages')) {
        return redirect()->away('https://zelta.app', 301);
    }

    return view('app');
})->name('app.landing');

// Public consumer-facing MCP onboarding flow. Available on production
// (zelta.app) and demo alike — the agentic-payments brand voice fits
// both surfaces and we want a single canonical "connect to AI" page.
Route::get('/connect', function () {
    return view('connect');
})->name('connect');

// Public investor lead-capture page for the FinAegis legal-entity raise.
// Brand exception: the page itself reads "FinAegis" because investors
// invest in the entity, not the Zelta product. Header/footer/nav stay
// Zelta — only the body copy here is FinAegis-branded.
// INVESTOR_PAGE_ENABLED=false: GETs 301 to /, the form POST answers 404.
Route::middleware('feature:investor.page_enabled,redirect')->group(function () {
    Route::get('/invest', [InvestorController::class, 'show'])->name('invest.show');
    Route::post('/invest', [InvestorController::class, 'submit'])
        ->middleware('throttle:5,1440')   // 5 submissions per 24h per IP
        ->name('invest.submit');
    Route::get('/invest/thanks', [InvestorController::class, 'thanks'])->name('invest.thanks');
    Route::get('/invest/data-room', [InvestorController::class, 'dataRoom'])->name('invest.data-room');
});

// Privy email-OTP web login (gated by MCP_WEB_PRIVY_LOGIN). The matching
// GET /login view is registered by Fortify::loginView() in the service
// provider when the flag is on. With the flag off both POST routes answer
// 404 (their names stay resolvable) and the legacy Jetstream login form
// is used instead.
Route::middleware('feature:privy.web_login_enabled')->group(function () {
    Route::post('/login/privy/send', [App\Http\Controllers\Web\PrivyWebAuthController::class, 'sendCode'])
        ->middleware('throttle:6,1')
        ->name('login.privy.send');
    Route::post('/login/privy/verify', [App\Http\Controllers\Web\PrivyWebAuthController::class, 'verifyCode'])
        ->middleware('throttle:10,1')
        ->name('login.privy.verify');
});

// Card identity check opened by the app from a signed, short-lived link
// (POST /api/v1/cards/kyc/session). The page itself checks the signature so an
// expired link gets a readable page instead of a bare 403.
Route::get('/cards/kyc/{cardholder}', [App\Http\Controllers\Web\Cards\HostedKycController::class, 'show'])
    ->whereUuid('cardholder')
    ->middleware('throttle:20,1')
    ->name('cards.kyc.hosted');
Route::get('/cards/kyc/{cardholder}/token', [App\Http\Controllers\Web\Cards\HostedKycController::class, 'token'])
    ->whereUuid('cardholder')
    ->middleware(['signed:relative', 'throttle:20,1'])
    ->name('cards.kyc.hosted.token');
Route::post('/cards/kyc/{cardholder}/submitted', [App\Http\Controllers\Web\Cards\HostedKycController::class, 'submitted'])
    ->whereUuid('cardholder')
    ->middleware(['signed:relative', 'throttle:20,1'])
    ->name('cards.kyc.hosted.submitted');

// Card details (number, expiry, security code) shown by Interlace Widget.js.
// The link is signed, valid for 5 minutes and opens once (nonce `n`).
Route::get('/cards/details/{card}', [App\Http\Controllers\Web\Cards\HostedCardDetailsController::class, 'show'])
    ->whereUuid('card')
    ->middleware('throttle:20,1')
    ->name('cards.details.hosted');
// The page reports a failure of the card partner's frame (no card data).
Route::post('/cards/details/{card}/client-error', [App\Http\Controllers\Web\Cards\HostedCardDetailsController::class, 'clientError'])
    ->whereUuid('card')
    ->withoutMiddleware([Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class, Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])
    ->middleware('throttle:10,1')
    ->name('cards.details.client-error');

// Applies a profile email change from the signed link sent to the new address.
Route::get('/user/confirm-email', App\Http\Controllers\Web\ConfirmEmailChangeController::class)
    ->middleware(['auth:sanctum', config('jetstream.auth_session'), 'signed', 'throttle:6,1'])
    ->name('user.email-change.confirm');

// WebSocket endpoint with origin validation
Route::get('/ws', function (Request $request) {
    $origin = $request->header('Origin');

    // Get allowed origins from CORS config and app URL
    $allowedOrigins = config('cors.allowed_origins', []);

    // Also allow the application's own URL
    $appUrl = config('app.url');
    if ($appUrl && ! in_array($appUrl, $allowedOrigins)) {
        $allowedOrigins[] = $appUrl;
    }

    // In testing environment, also allow the test URL
    if (app()->environment('testing')) {
        $allowedOrigins[] = 'http://localhost';
    }

    // Check if this is a WebSocket upgrade request
    if ($request->header('Upgrade') !== 'websocket') {
        return response('Not a WebSocket request', 400);
    }

    // Validate origin
    if (! $origin || ! in_array($origin, $allowedOrigins)) {
        return response('Forbidden', 403);
    }

    // In a real implementation, this would upgrade to WebSocket protocol
    // For testing purposes, we return 426 to indicate upgrade required
    return response('Upgrade Required', 426)
        ->header('Upgrade', 'websocket')
        ->header('Connection', 'Upgrade');
})->name('websocket');

// Promotional / marketing routes — controlled by SHOW_PROMO_PAGES env flag
// FinAegis.org (demo): defaults true → full marketing site visible
// Zelta.app (production): SHOW_PROMO_PAGES=false → redirects to /
if (config('brand.show_promo_pages')) {
    Route::get('/about', function () {
        return view('about');
    })->name('about');

    Route::get('/changelog', fn () => view('changelog'))->name('changelog');

    Route::get('/platform', function () {
        return view('platform.index');
    })->name('platform');

    Route::get('/gcu', [GCUController::class, 'index'])->name('gcu');

    Route::get('/sub-products', function () {
        return view('sub-products.index');
    })->name('sub-products');

    // Only /sub-products itself has content; the old /sub-products/index
    // duplicate answers 301 to it, anything else stays a 404.
    Route::get('/sub-products/{product}', function ($product) {
        if ($product !== 'index') {
            abort(404);
        }

        return redirect()->route('sub-products', [], 301);
    })->name('sub-products.show');

    // Features routes
    Route::get('/features', function () {
        return view('features.index');
    })->name('features');

    Route::get('/features/gcu', fn () => redirect()->route('gcu', [], 301))->name('features.gcu');

    Route::get('/features/{feature}', function ($feature) {
        $validFeatures = ['multi-asset', 'settlements', 'governance', 'bank-integration', 'api', 'crosschain-defi', 'privacy-identity', 'mobile-payments', 'regtech-compliance', 'baas-platform', 'ai-framework', 'multi-tenancy', 'x402-protocol', 'visa-cli', 'virtuals-protocol', 'plugin-marketplace', 'machine-payments', 'agent-protocol', 'zelta-cli', 'iso20022', 'open-banking', 'payment-rails', 'interledger', 'ledger', 'microfinance', 'developer-experience', 'mcp'];

        if (! in_array($feature, $validFeatures)) {
            abort(404);
        }

        return view('features.' . $feature);
    })->name('features.show');

    // AI Agent Framework routes
    Route::get('/ai-framework', function () {
        return view('ai-framework.index');
    })->name('ai-framework');

    Route::get('/ai-framework/demo', function () {
        return view('ai-framework.demo');
    })->name('ai-framework.demo');

    Route::get('/demo/ai-agent', function () {
        return view('demo.ai-agent');
    })->name('demo.ai-agent');

    Route::get('/ai-framework/docs', function () {
        return view('ai-framework.docs');
    })->name('ai-framework.docs');

    Route::get('/pricing', function () {
        return view('pricing');
    })->name('pricing');

    Route::get('/security', function () {
        return view('security');
    })->name('security');

    Route::get('/compliance', function () {
        return view('compliance');
    })->name('compliance');

    // Plugin Marketplace (public browsing)
    Route::get('/marketplace', [App\Http\Controllers\PluginMarketplaceWebController::class, 'index'])->name('marketplace.index');
    Route::get('/marketplace/{vendor}/{name}', [App\Http\Controllers\PluginMarketplaceWebController::class, 'show'])
        ->where(['vendor' => '[a-zA-Z0-9_-]+', 'name' => '[a-zA-Z0-9_-]+'])
        ->name('marketplace.show');

    Route::get('/developers', function () {
        return view('developers.index');
    })->name('developers');

    Route::get('/developers/{section}', function ($section) {
        $validSections = ['api-docs', 'sdks', 'examples', 'webhooks', 'postman', 'plugins', 'graphql', 'event-streaming', 'mcp-tools', 'sandbox'];

        if (! in_array($section, $validSections)) {
            abort(404);
        }

        return view('developers.' . $section);
    })->name('developers.show');

    // Subproduct routes
    Route::get('/subproducts/exchange', function () {
        return view('subproducts.exchange');
    })->name('subproducts.exchange');

    Route::get('/subproducts/lending', function () {
        return view('subproducts.lending');
    })->name('subproducts.lending');

    Route::get('/subproducts/stablecoins', function () {
        return view('subproducts.stablecoins');
    })->name('subproducts.stablecoins');

    Route::get('/subproducts/treasury', function () {
        return view('subproducts.treasury');
    })->name('subproducts.treasury');

    // Financial institutions routes
    Route::get('/financial-institutions/apply', [App\Http\Controllers\FinancialInstitutionApplicationController::class, 'show'])
        ->name('financial-institutions.apply');

    Route::post('/financial-institutions/submit', [App\Http\Controllers\FinancialInstitutionApplicationController::class, 'submit'])
        ->name('financial-institutions.submit');

    Route::get('/support', function () {
        return view('support.index');
    })->name('support');

    Route::get('/support/contact', function () {
        return view('support.contact');
    })->name('support.contact');

    Route::post('/support/contact', [ContactController::class, 'submit'])->name('support.contact.submit');

    Route::get('/support/faq', function () {
        return view('support.faq');
    })->name('support.faq');

    Route::get('/support/guides', function () {
        return view('support.guides');
    })->name('support.guides');

    Route::get('/blog', [App\Http\Controllers\BlogController::class, 'index'])->name('blog');
    Route::get('/blog/{slug}', [App\Http\Controllers\BlogController::class, 'show'])->name('blog.show');
    Route::post('/blog/subscribe', [App\Http\Controllers\BlogController::class, 'subscribe'])->name('blog.subscribe');

    Route::get('/partners', function () {
        return view('partners');
    })->name('partners');
} else {
    // Promo pages disabled: register named route fallbacks that redirect to /
    $promoRoutes = [
        'about', 'platform', 'gcu', 'sub-products', 'features', 'ai-framework',
        'pricing', 'security', 'compliance', 'developers', 'partners',
        'support', 'support.contact', 'support.faq', 'support.guides',
        'blog', 'subproducts.exchange', 'subproducts.lending',
        'subproducts.stablecoins', 'subproducts.treasury',
        'financial-institutions.apply',
    ];

    $redirectHome = function () {
        return redirect('/', 301);
    };

    foreach ($promoRoutes as $name) {
        $path = '/' . str_replace('.', '/', $name);
        Route::get($path, $redirectHome)->name($name);
    }

    Route::get('/sub-products/{product}', $redirectHome)->name('sub-products.show');
    Route::get('/features/{feature}', $redirectHome)->name('features.show');
    Route::get('/developers/{section}', $redirectHome)->name('developers.show');
    Route::get('/ai-framework/demo', $redirectHome)->name('ai-framework.demo');
    Route::get('/ai-framework/docs', $redirectHome)->name('ai-framework.docs');
    Route::get('/demo/ai-agent', $redirectHome)->name('demo.ai-agent');
    Route::get('/blog/{slug}', $redirectHome)->name('blog.show');
    Route::post('/blog/subscribe', $redirectHome)->name('blog.subscribe');
    Route::post('/support/contact', $redirectHome)->name('support.contact.submit');
    Route::post('/financial-institutions/submit', $redirectHome)->name('financial-institutions.submit');
    Route::get('/marketplace', $redirectHome)->name('marketplace.index');
    Route::get('/marketplace/{vendor}/{name}', $redirectHome)->where(['vendor' => '[a-zA-Z0-9_-]+', 'name' => '[a-zA-Z0-9_-]+'])->name('marketplace.show');

    // Jetstream registers /terms-of-service and /privacy-policy (markdown
    // pages). App routes load after package routes, so these same-URI routes
    // replace them and point to the product legal pages (names kept for the
    // registration form links).
    Route::get('/terms-of-service', fn () => redirect()->route('legal.terms', [], 301))->name('terms.show');
    Route::get('/privacy-policy', fn () => redirect()->route('legal.privacy', [], 301))->name('policy.show');
}

// User invitation acceptance (public — rate-limited to prevent token brute-force)
Route::middleware('throttle:5,1')->group(function () {
    Route::get('/invitation/accept', [App\Http\Controllers\InvitationController::class, 'show'])->name('invitation.show');
    Route::post('/invitation/accept', [App\Http\Controllers\InvitationController::class, 'accept'])->name('invitation.accept');
});

// The FinAegis demo (APP_ENV=demo or SHOW_PROMO_PAGES=true) has its own
// terms, privacy, cookie and account deletion pages under legal/demo. The
// zelta.app views stay as they are: their text is in force for real customers.
Route::get('/legal/terms', function () {
    return view((app()->environment('demo') || config('brand.show_promo_pages')) ? 'legal.demo.terms' : 'legal.terms');
})->name('legal.terms');

// The Zelta price page goes live on the notice day (PRICING_NOTICE_AT); the
// FinAegis demo site never serves it.
Route::get('/prices', function (App\Domain\Pricing\Services\PricePage $pricePage) {
    abort_unless($pricePage->isPublished(), 404);

    return view('legal.prices', [
        'prices' => $pricePage->prices(),
        'start'  => $pricePage->startDate(),
    ]);
})->name('prices');

Route::get('/legal/privacy', function () {
    return view((app()->environment('demo') || config('brand.show_promo_pages')) ? 'legal.demo.privacy' : 'legal.privacy');
})->name('legal.privacy');

Route::get('/legal/cookies', function () {
    return view((app()->environment('demo') || config('brand.show_promo_pages')) ? 'legal.demo.cookies' : 'legal.cookies');
})->name('legal.cookies');

Route::get('/legal/delete-account', function () {
    return view((app()->environment('demo') || config('brand.show_promo_pages')) ? 'legal.demo.delete-account' : 'legal.delete-account');
})->name('legal.delete-account');

// Apple App Site Association — enables passkey AutoFill + Universal Links on iOS 16+
Route::get('/.well-known/apple-app-site-association', function () {
    $appId = config('mobile.apple_team_id') . '.com.zelta.wallet';

    return response()->json([
        'webcredentials' => [
            'apps' => [$appId],
        ],
        'applinks' => [
            'apps'    => [],
            'details' => [
                [
                    'appID' => $appId,
                    'paths' => ['/pay/*', '/verify/*'],
                ],
            ],
        ],
    ], 200, ['Content-Type' => 'application/json']);
})->name('well-known.apple-app-site-association');

// Android Digital Asset Links — enables passkey + App Links on Android 9+
Route::get('/.well-known/assetlinks.json', function () {
    return response()->json([
        [
            'relation' => [
                'delegate_permission/common.handle_all_urls',
                'delegate_permission/common.get_login_creds',
            ],
            'target' => [
                'namespace'    => 'android_app',
                'package_name' => 'com.zelta.wallet',
                // The Play app signing key and the upload key (config/mobile.php).
                'sha256_cert_fingerprints' => array_values((array) config('mobile.android_sha256_fingerprints', [])),
            ],
        ],
    ], 200, ['Content-Type' => 'application/json']);
})->name('well-known.assetlinks');

// RFC 9116: tells security researchers where to report a problem in the
// open-source project, so only the project site has the file.
Route::get('/.well-known/security.txt', function () {
    abort_unless(app()->environment('demo') || config('brand.show_promo_pages'), 404);

    $repository = 'https://github.com/FinAegis/core-banking-prototype-laravel';

    return response(implode("\n", [
        'Contact: mailto:info@finaegis.org',
        "Policy: {$repository}/security/policy",
        'Preferred-Languages: en, lt',
        'Expires: ' . now()->utc()->startOfMonth()->addMonths(6)->format('Y-m-d\TH:i:s\Z'),
    ]) . "\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
})->name('well-known.security');

Route::get('/status', [StatusController::class, 'index'])->name('status');

// CGO pages follow MODULES_DISABLED (Cgo): 404 when disabled, names kept
// because shared layouts call route('cgo').
Route::middleware('module.enabled:Cgo')->group(function () {
    Route::get('/cgo', function () {
        return view('cgo');
    })->name('cgo');

    // The CGO terms page is withdrawn: no contributions are accepted, so
    // there are no terms for them. Old links land on the concept page.
    Route::get('/cgo/terms', fn () => redirect()->route('cgo', [], 301))->name('cgo.terms');

    Route::post('/cgo/notify', [App\Http\Controllers\CgoController::class, 'notify'])
        ->middleware('throttle:10,1')
        ->name('cgo.notify');
    Route::get('/cgo/notify-success', [App\Http\Controllers\CgoController::class, 'notifySuccess'])->name('cgo.notify-success');
});

// Subscriber routes. Sign-ups are double opt-in: POST stores a pending
// subscriber and emails a signed confirmation link (per-IP and per-email
// limits in SubscriberEmailService). Opening the link (GET) only shows a
// confirm button, because mail scanners open links; the button's POST to
// the same signed URL activates the subscriber.
Route::get('/subscriber/unsubscribe/{email}', [App\Http\Controllers\SubscriberController::class, 'unsubscribe'])->name('subscriber.unsubscribe');
Route::get('/subscriber/confirm/{subscriber}', [App\Http\Controllers\SubscriberController::class, 'showConfirm'])
    ->middleware('throttle:30,1')
    ->name('subscriber.confirm');
Route::post('/subscriber/confirm/{subscriber}', [App\Http\Controllers\SubscriberController::class, 'confirm'])
    ->middleware('throttle:30,1')
    ->name('subscriber.confirm.submit');
Route::post('/subscriber/{source}', [App\Http\Controllers\SubscriberController::class, 'subscribe'])
    ->middleware('throttle:10,1')
    ->name('subscriber.subscribe');

// Authenticated CGO routes
Route::middleware(['module.enabled:Cgo', 'auth', 'verified'])->prefix('cgo')->name('cgo.')->group(function () {
    Route::get('/investments', [App\Http\Controllers\CgoController::class, 'myInvestments'])->name('investments');
    Route::get('/invest', [App\Http\Controllers\CgoController::class, 'invest'])->name('invest');
    Route::post('/invest', [App\Http\Controllers\CgoController::class, 'processInvestment'])->name('invest.process');
    Route::get('/payment/success/{investment}', [App\Http\Controllers\CgoController::class, 'paymentSuccess'])->name('payment.success');
    Route::get('/payment/cancel/{investment}', [App\Http\Controllers\CgoController::class, 'paymentCancel'])->name('payment.cancel');
    Route::get('/certificate/{uuid}', [App\Http\Controllers\CgoController::class, 'downloadCertificate'])->name('certificate');

    // Agreement routes
    Route::post('/agreement/{investment}/generate', [App\Http\Controllers\CgoAgreementController::class, 'generateAgreement'])->name('agreement.generate');
    Route::get('/agreement/{investment}/download', [App\Http\Controllers\CgoAgreementController::class, 'downloadAgreement'])->name('agreement.download');
    Route::post('/agreement/{investment}/sign', [App\Http\Controllers\CgoAgreementController::class, 'markAsSigned'])->name('agreement.sign');
    Route::post('/certificate/{investment}/generate', [App\Http\Controllers\CgoAgreementController::class, 'generateCertificate'])->name('certificate.generate');
    Route::get('/certificate/{investment}/download', [App\Http\Controllers\CgoAgreementController::class, 'downloadCertificate'])->name('certificate.download');
    Route::get('/agreement/{investment}/preview', [App\Http\Controllers\CgoAgreementController::class, 'previewAgreement'])->name('agreement.preview');

    // KYC routes for CGO
    Route::prefix('kyc')->name('kyc.')->group(function () {
        Route::get('/status', [App\Http\Controllers\CgoKycController::class, 'status'])->name('status');
        Route::post('/check-requirements', [App\Http\Controllers\CgoKycController::class, 'checkRequirements'])->name('check-requirements');
        Route::get('/documents', [App\Http\Controllers\CgoKycController::class, 'documents'])->name('documents');
        Route::post('/submit', [App\Http\Controllers\CgoKycController::class, 'submitDocuments'])->name('submit');
        Route::post('/verify/{investment}', [App\Http\Controllers\CgoKycController::class, 'verifyInvestment'])->name('verify');
    });

    // Payment verification routes
    Route::prefix('payment-verification')->name('payment-verification.')->group(function () {
        Route::get('/', [App\Http\Controllers\CgoPaymentVerificationController::class, 'index'])->name('index');
        Route::post('/{investment}/check', [App\Http\Controllers\CgoPaymentVerificationController::class, 'checkStatus'])->name('check');
        Route::post('/{investment}/resend', [App\Http\Controllers\CgoPaymentVerificationController::class, 'resendInstructions'])->name('resend');
        Route::get('/{investment}/timeline', [App\Http\Controllers\CgoPaymentVerificationController::class, 'timeline'])->name('timeline');
    });
});

// GCU Voting routes (public and authenticated, Governance domain)
Route::prefix('gcu/voting')->name('gcu.voting.')->middleware('module.enabled:Governance')->group(function () {
    Route::get('/', [App\Http\Controllers\GcuVotingController::class, 'index'])->name('index');

    // Registered before /{proposal}, which would otherwise capture "create".
    Route::middleware(['auth', 'verified'])->group(function () {
        Route::get('/create', [App\Http\Controllers\GcuVotingController::class, 'create'])->name('create');
        Route::post('/store', [App\Http\Controllers\GcuVotingController::class, 'store'])->name('store');
        Route::post('/{proposal}/vote', [App\Http\Controllers\GcuVotingController::class, 'vote'])->name('vote');
    });

    Route::get('/{proposal}', [App\Http\Controllers\GcuVotingController::class, 'show'])->name('show');
});

// GCU Trading routes (authenticated, Basket domain)
Route::middleware(['module.enabled:Basket', 'auth', 'verified'])->group(function () {
    Route::get('/gcu/trading', [App\Http\Controllers\GcuTradingController::class, 'index'])->name('gcu.trading');
});

// Exchange routes (public and authenticated, demo trading engine — TRADING_ENABLED)
Route::prefix('exchange')->name('exchange.')->middleware('feature:trading.enabled')->group(function () {
    // Public routes
    Route::get('/', [App\Http\Controllers\ExchangeController::class, 'index'])->name('index');

    // Authenticated routes
    Route::middleware(['auth', 'verified'])->group(function () {
        Route::get('/orders', [App\Http\Controllers\ExchangeController::class, 'orders'])->name('orders');
        Route::get('/trades', [App\Http\Controllers\ExchangeController::class, 'trades'])->name('trades');
        Route::post('/place-order', [App\Http\Controllers\ExchangeController::class, 'placeOrder'])->name('place-order');
        Route::delete('/cancel-order/{orderId}', [App\Http\Controllers\ExchangeController::class, 'cancelOrder'])->name('cancel-order');
        Route::get('/export-trades', [App\Http\Controllers\ExchangeController::class, 'exportTrades'])->name('export-trades');

        // External exchange integration routes. The arbitrage and price
        // alignment pages were removed: they read tables that no migration
        // creates, and arbitrage execution would move funds.
        Route::prefix('external')->name('external.')->group(function () {
            Route::get('/', [App\Http\Controllers\ExternalExchangeController::class, 'index'])->name('index');
            Route::post('/connect', [App\Http\Controllers\ExternalExchangeController::class, 'connect'])->name('connect');
            Route::delete('/disconnect/{exchange}', [App\Http\Controllers\ExternalExchangeController::class, 'disconnect'])->name('disconnect');
        });
    });
});

// Liquidity pool routes (demo trading engine — TRADING_ENABLED)
Route::prefix('liquidity')->name('liquidity.')->middleware('feature:trading.enabled')->group(function () {
    // Public routes
    Route::get('/', [App\Http\Controllers\LiquidityPoolController::class, 'index'])->name('index');
    Route::get('/{poolId}', [App\Http\Controllers\LiquidityPoolController::class, 'show'])->name('show');
});

// Lending platform routes (Lending domain)
Route::middleware(['module.enabled:Lending', 'auth', 'verified'])->prefix('lending')->name('lending.')->group(function () {
    Route::get('/', [App\Http\Controllers\LendingController::class, 'index'])->name('index');
    Route::get('/apply', [App\Http\Controllers\LendingController::class, 'apply'])->name('apply');
    Route::post('/apply', [App\Http\Controllers\LendingController::class, 'submitApplication'])->name('apply.submit');
    Route::get('/application/{applicationId}', [App\Http\Controllers\LendingController::class, 'showApplication'])->name('application');
    Route::get('/loan/{loanId}', [App\Http\Controllers\LendingController::class, 'showLoan'])->name('loan');
    Route::get('/loan/{loanId}/repay', [App\Http\Controllers\LendingController::class, 'repay'])->name('repay');
    Route::post('/loan/{loanId}/repay', [App\Http\Controllers\LendingController::class, 'processRepayment'])->name('repay.process');
});

// Blockchain wallet routes
Route::middleware(['auth', 'verified'])->prefix('wallet/blockchain')->name('wallet.blockchain.')->group(function () {
    Route::get('/', [App\Http\Controllers\BlockchainWalletController::class, 'index'])->name('index');
    Route::get('/create', [App\Http\Controllers\BlockchainWalletController::class, 'createAddress'])->name('create');
    Route::post('/generate', [App\Http\Controllers\BlockchainWalletController::class, 'generateAddress'])->name('generate');
    Route::get('/address/{addressId}', [App\Http\Controllers\BlockchainWalletController::class, 'showAddress'])->name('show');
    Route::get('/address/{addressId}/send', [App\Http\Controllers\BlockchainWalletController::class, 'sendForm'])
        ->middleware('feature:ledger.direct_funding_enabled')
        ->name('send');
    Route::post('/address/{addressId}/send', [App\Http\Controllers\BlockchainWalletController::class, 'send'])
        ->middleware('feature:ledger.direct_funding_enabled')
        ->name('send.process');
    Route::get('/transaction/{transactionId}', [App\Http\Controllers\BlockchainWalletController::class, 'showTransaction'])->name('transaction');
    Route::post('/backup', [App\Http\Controllers\BlockchainWalletController::class, 'exportBackup'])->name('backup');
});

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {
    Route::get('/dashboard', function () {
        return view('dashboard');
    })->name('dashboard');

    // Cross-Chain Portfolio
    Route::get('/crosschain', function () {
        return view('crosschain.index');
    })->name('crosschain.index');

    // DeFi Portfolio
    Route::get('/defi', function () {
        return view('defi.index');
    })->name('defi.index');

    // Privacy & Identity
    Route::get('/privacy', function () {
        return view('privacy.index');
    })->name('privacy.index');

    // Trust Certificates
    Route::get('/trustcert', function () {
        return view('trustcert.index');
    })->name('trustcert.index');

    // Team Member Management (for business organizations)
    Route::prefix('teams/{team}')->name('teams.')->group(function () {
        Route::get('/members', [App\Http\Controllers\TeamMemberController::class, 'index'])->name('members.index');
        Route::get('/members/create', [App\Http\Controllers\TeamMemberController::class, 'create'])->name('members.create');
        Route::post('/members', [App\Http\Controllers\TeamMemberController::class, 'store'])->name('members.store');
        Route::get('/members/{user}/edit', [App\Http\Controllers\TeamMemberController::class, 'edit'])->name('members.edit');
        Route::put('/members/{user}', [App\Http\Controllers\TeamMemberController::class, 'update'])->name('members.update');
        Route::delete('/members/{user}', [App\Http\Controllers\TeamMemberController::class, 'destroy'])->name('members.destroy');
    });

    // Onboarding routes
    Route::post('/onboarding/complete', [App\Http\Controllers\OnboardingController::class, 'complete'])->name('onboarding.complete');
    Route::post('/onboarding/skip', [App\Http\Controllers\OnboardingController::class, 'skip'])->name('onboarding.skip');

    // API Key Management
    Route::resource('api-keys', App\Http\Controllers\ApiKeyController::class);
    Route::post('/api-keys/{apiKey}/regenerate', [App\Http\Controllers\ApiKeyController::class, 'regenerate'])->name('api-keys.regenerate');

    // Compliance Routes
    Route::prefix('compliance')->name('compliance.')->group(function () {
        // KYC route
        Route::get('/kyc', function () {
            return view('compliance.kyc');
        })->name('kyc');

        // Compliance Metrics
        Route::get('/metrics', function () {
            $metrics = [
                'overall_score'   => 94.5,
                'kyc_rate'        => 98.2,
                'pending_kyc'     => 12,
                'aml_alerts'      => 23,
                'resolved_alerts' => 18,
                'sanctions_hits'  => 2,
                'risk_score'      => 'Low',
            ];

            return view('compliance.metrics', compact('metrics'));
        })->name('metrics');

        // AML/BSA/OFAC Reporting
        Route::get('/aml', function () {
            $stats = [
                'active_alerts' => 18,
                'new_today'     => 3,
                'ofac_matches'  => 2,
                'bsa_reports'   => 45,
                'pending_bsa'   => 5,
                'risk_score'    => 'Low',
            ];

            return view('compliance.aml-reporting', compact('stats'));
        })->name('aml');
        Route::get('/aml/create', function () {
            return redirect()->route('regulatory.reports.create');
        })->name('aml.create');
        Route::get('/bsa/create', function () {
            return redirect()->route('regulatory.reports.create');
        })->name('bsa.create');
        Route::get('/risk/assessment', function () {
            return redirect()->route('risk.analysis.index');
        })->name('risk.assessment');
    });

    // Audit Trail Routes
    Route::prefix('audit')->name('audit.')->group(function () {
        Route::get('/trail', function () {
            $auditLogs = collect(); // Empty collection for now

            return view('audit.trail', compact('auditLogs'));
        })->name('trail');
    });

    // Fraud Alerts Routes
    Route::prefix('fraud')->name('fraud.')->group(function () {
        Route::get('/alerts', [App\Http\Controllers\FraudAlertsController::class, 'index'])->name('alerts.index');
        Route::get('/alerts/export', [App\Http\Controllers\FraudAlertsController::class, 'export'])->name('alerts.export');
        Route::get('/alerts/{fraudCase}', [App\Http\Controllers\FraudAlertsController::class, 'show'])->name('alerts.show');
        Route::patch('/alerts/{fraudCase}/status', [App\Http\Controllers\FraudAlertsController::class, 'updateStatus'])->name('alerts.update-status');
    });

    // Regulatory Reports Routes
    Route::prefix('regulatory')->name('regulatory.')->group(function () {
        Route::get('/reports', [App\Http\Controllers\RegulatoryReportsController::class, 'index'])->name('reports.index');
        Route::get('/reports/create', [App\Http\Controllers\RegulatoryReportsController::class, 'create'])->name('reports.create');
        Route::post('/reports', [App\Http\Controllers\RegulatoryReportsController::class, 'store'])->name('reports.store');
        Route::get('/reports/{report}', [App\Http\Controllers\RegulatoryReportsController::class, 'show'])->name('reports.show');
        Route::get('/reports/{report}/download', [App\Http\Controllers\RegulatoryReportsController::class, 'download'])->name('reports.download');
        Route::post('/reports/{report}/submit', [App\Http\Controllers\RegulatoryReportsController::class, 'submit'])->name('reports.submit');
    });

    // Risk Analysis Routes
    Route::prefix('risk')->name('risk.')->group(function () {
        Route::get('/analysis', function () {
            // Mock data for demonstration
            $stats = [
                'low_risk'        => 1243,
                'medium_risk'     => 567,
                'high_risk'       => 190,
                'total_customers' => 2000,
                'avg_risk_score'  => 32.5,
            ];

            $topRiskFactors = [
                ['name' => 'High Transaction Volume', 'count' => 234, 'percentage' => 45],
                ['name' => 'Geographic Risk', 'count' => 189, 'percentage' => 36],
                ['name' => 'PEP Status', 'count' => 123, 'percentage' => 24],
                ['name' => 'Unusual Transaction Patterns', 'count' => 98, 'percentage' => 19],
                ['name' => 'Business Type Risk', 'count' => 87, 'percentage' => 17],
            ];

            $highRiskCustomers = collect(); // Empty collection for now

            return view('risk.analysis.index', compact('stats', 'topRiskFactors', 'highRiskCustomers'));
        })->name('analysis.index');
    });

    // Transaction Monitoring Routes
    Route::prefix('monitoring')->name('monitoring.')->group(function () {
        Route::get('/transactions', function () {
            return view('monitoring.transactions.index');
        })->name('transactions.index');
    });

    // Account Management Routes
    Route::get('/accounts', function () {
        $accounts = Auth::user()->accounts()->with('balances.asset')->get();

        return view('accounts.index', compact('accounts'));
    })->name('accounts');

    // Web accounts endpoint for CSRF testing
    Route::post('/web/accounts', function (Request $request) {
        $request->validate([
            'name' => 'required|string|max:255',
        ]);

        // This would create an account in a real implementation
        return response()->json(['success' => true]);
    });

    Route::post('/accounts/create', function (Request $request) {
        try {
            $request->validate([
                'name' => 'required|string|max:255',
            ]);

            $user = Auth::user();

            Log::info('Creating account for user', [
                'user_id'      => $user->id,
                'user_uuid'    => $user->uuid,
                'account_name' => $request->name,
            ]);

            // Use the AccountService to create the account via event sourcing
            $accountService = app(App\Domain\Account\Services\AccountService::class);
            $account = new App\Domain\Account\DataObjects\Account(
                name: $request->name,
                userUuid: $user->uuid
            );

            $accountService->create($account);

            // Process the workflow queue immediately
            Artisan::call('queue:work', [
                '--stop-when-empty' => true,
                '--queue'           => 'default,events,ledger,transactions',
            ]);

            // Verify account was created
            $createdAccount = App\Domain\Account\Models\Account::where('user_uuid', $user->uuid)
                ->where('name', $request->name)
                ->first();

            Log::info('Account creation result', [
                'account_found' => $createdAccount ? true : false,
                'account_id'    => $createdAccount ? $createdAccount->id : null,
            ]);

            return response()->json([
                'success'         => true,
                'account_created' => $createdAccount ? true : false,
            ]);
        } catch (Exception $e) {
            Log::error('Account creation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create account: ' . $e->getMessage(),
            ], 500);
        }
    })->name('accounts.create');

    // Transaction History Route
    Route::get('/transactions', function () {
        return redirect()->route('wallet.transactions');
    })->name('transactions');

    // Transaction Status Tracking Routes
    Route::get('/transactions/status', [App\Http\Controllers\TransactionStatusController::class, 'index'])->name('transactions.status');
    Route::prefix('transactions/status')->name('transactions.status.')->group(function () {
        Route::get('/{transactionId}', [App\Http\Controllers\TransactionStatusController::class, 'show'])->name('show');
        Route::get('/{transactionId}/status', [App\Http\Controllers\TransactionStatusController::class, 'status'])->name('status');
        Route::post('/{transactionId}/cancel', [App\Http\Controllers\TransactionStatusController::class, 'cancel'])->name('cancel');
        Route::post('/{transactionId}/retry', [App\Http\Controllers\TransactionStatusController::class, 'retry'])->name('retry');
    });

    // Fund Flow Visualization Routes
    Route::prefix('fund-flow')->name('fund-flow.')->group(function () {
        Route::get('/', [App\Http\Controllers\FundFlowController::class, 'index'])->name('index');
        Route::get('/account/{accountUuid}', [App\Http\Controllers\FundFlowController::class, 'accountFlow'])->name('account');
        Route::get('/data', [App\Http\Controllers\FundFlowController::class, 'data'])->name('data');
    });

    // Exchange Rate Viewer Routes
    Route::prefix('exchange-rates')->name('exchange-rates.')->group(function () {
        Route::get('/', [App\Http\Controllers\ExchangeRateViewController::class, 'index'])->name('index');
        Route::post('/rates', [App\Http\Controllers\ExchangeRateViewController::class, 'rates'])->name('rates');
        Route::get('/historical', [App\Http\Controllers\ExchangeRateViewController::class, 'historical'])->name('historical');
    });

    // Batch transfers and payments (demo feature — BATCH_PROCESSING_ENABLED)
    Route::prefix('batch-processing')->name('batch-processing.')->middleware('feature:ledger.batch_processing_enabled')->group(function () {
        Route::get('/', [App\Http\Controllers\BatchProcessingController::class, 'index'])->name('index');
        Route::get('/create', [App\Http\Controllers\BatchProcessingController::class, 'create'])->name('create');
        Route::post('/', [App\Http\Controllers\BatchProcessingController::class, 'store'])->name('store');
        Route::get('/{batchJob}', [App\Http\Controllers\BatchProcessingController::class, 'show'])->name('show');
        Route::post('/{batchJob}/cancel', [App\Http\Controllers\BatchProcessingController::class, 'cancel'])->name('cancel');
        Route::post('/{batchJob}/retry', [App\Http\Controllers\BatchProcessingController::class, 'retry'])->name('retry');
        Route::get('/{batchJob}/download', [App\Http\Controllers\BatchProcessingController::class, 'download'])->name('download');
    });

    // Asset Management Routes
    Route::prefix('asset-management')->name('asset-management.')->group(function () {
        Route::get('/', [App\Http\Controllers\AssetManagementController::class, 'index'])->name('index');
        Route::get('/analytics', [App\Http\Controllers\AssetManagementController::class, 'analytics'])->name('analytics');
        Route::get('/export', [App\Http\Controllers\AssetManagementController::class, 'export'])->name('export');
        Route::get('/{asset}', [App\Http\Controllers\AssetManagementController::class, 'show'])->name('show');
    });

    // Transfer Route
    Route::get('/transfers', function () {
        return redirect()->route('wallet.transfer');
    })->name('transfers');

    // Removed conflicting exchange route - now handled by ExchangeController

    // GCU Wallet Routes
    Route::prefix('wallet')->name('wallet.')->group(function () {
        Route::get('/', [App\Http\Controllers\WalletController::class, 'index'])->name('index');

        // SEPA pages (404 unless SEPA_ENABLED=true; 403 without a completed
        // identity check). The other-bank pages answer 404 unless the
        // transport is the CENTROlink simulator.
        // The country where the customer lives, asked before SEPA opens, so
        // it sits outside the identity requirement.
        Route::post('/sepa/residence', [App\Http\Controllers\Wallet\SepaWalletController::class, 'storeResidence'])
            ->middleware(['sepa.enabled', 'throttle:10,1'])->name('sepa.residence');

        Route::prefix('sepa')->name('sepa.')->middleware(['sepa.enabled', 'sepa.identity'])->group(function () {
            Route::get('/', [App\Http\Controllers\Wallet\SepaWalletController::class, 'index'])->name('index');
            Route::get('/send', [App\Http\Controllers\Wallet\SepaWalletController::class, 'create'])->name('create');
            // PayeeCheckGate counts the name checks of every path together.
            Route::post('/check', [App\Http\Controllers\Wallet\SepaWalletController::class, 'checkPayee'])
                ->name('check');
            Route::post('/send', [App\Http\Controllers\Wallet\SepaWalletController::class, 'store'])
                ->middleware('throttle:sepa-wallet-send')->name('store');
            Route::get('/payments/{uuid}', [App\Http\Controllers\Wallet\SepaWalletController::class, 'show'])
                ->whereUuid('uuid')->name('show');
            Route::get('/other-bank', [App\Http\Controllers\Wallet\SepaWalletController::class, 'otherBank'])->name('other-bank');
            Route::post('/other-bank', [App\Http\Controllers\Wallet\SepaWalletController::class, 'payIn'])->name('pay-in');
        });

        Route::get('/bank-allocation', function () {
            return view('wallet.bank-allocation');
        })->name('bank-allocation');

        Route::get('/voting', function () {
            return redirect()->route('gcu.voting.index');
        })->name('voting');

        Route::get('/transactions', [App\Http\Controllers\WalletController::class, 'transactions'])->name('transactions');

        // Wallet transaction routes (views only - operations handled via API)
        Route::get('/deposit', [App\Http\Controllers\WalletController::class, 'showDeposit'])->name('deposit');
        Route::get('/withdraw', [App\Http\Controllers\WalletController::class, 'showWithdraw'])->name('withdraw');
        Route::get('/transfer', [App\Http\Controllers\WalletController::class, 'showTransfer'])->name('transfer');
        // Form for POST /api/exchange/convert (ledger.direct_funding_enabled)
        Route::get('/convert', [App\Http\Controllers\WalletController::class, 'showConvert'])->name('convert')
            ->middleware('feature:ledger.direct_funding_enabled');

        // New Interface Routes
        // Stablecoin Operations
        Route::prefix('stablecoin-operations')->name('stablecoin-operations.')->group(function () {
            Route::get('/', [App\Http\Controllers\StablecoinOperationsController::class, 'index'])->name('index');
            Route::get('/mint', [App\Http\Controllers\StablecoinOperationsController::class, 'mint'])->name('mint');
            // Mint and burn move ledger balances: same flag and sub-product
            // gate as the API and GraphQL mint/redeem.
            Route::post('/mint', [App\Http\Controllers\StablecoinOperationsController::class, 'processMint'])->name('mint.process')
                ->middleware(['feature:ledger.direct_funding_enabled', 'sub_product:stablecoins']);
            Route::get('/burn', [App\Http\Controllers\StablecoinOperationsController::class, 'burn'])->name('burn');
            Route::post('/burn', [App\Http\Controllers\StablecoinOperationsController::class, 'processBurn'])->name('burn.process')
                ->middleware(['feature:ledger.direct_funding_enabled', 'sub_product:stablecoins']);
            Route::get('/history', [App\Http\Controllers\StablecoinOperationsController::class, 'history'])->name('history');
        });

        // Custodian Integration Status
        Route::prefix('custodian-integration')->name('custodian-integration.')->group(function () {
            Route::get('/', [App\Http\Controllers\CustodianIntegrationController::class, 'index'])->name('index');
            Route::get('/{custodianCode}', [App\Http\Controllers\CustodianIntegrationController::class, 'show'])->name('show');
            Route::post('/{custodianCode}/test-connection', [App\Http\Controllers\CustodianIntegrationController::class, 'testConnection'])->name('test-connection');
            Route::post('/{custodianCode}/synchronize', [App\Http\Controllers\CustodianIntegrationController::class, 'synchronize'])->name('synchronize');
        });

        // Payment-backed deposits do not depend on the direct-funding flag:
        // card deposits (Stripe / HyperSwitch) use
        // ledger.web_card_deposits_enabled, Paysera uses PAYSERA_ENABLED
        // (PayseraDepositController::ensureAvailable). Their simulated demo
        // gateways still need ledger.direct_funding_enabled.
        Route::prefix('deposit')->name('deposit.')->group(function () {
            Route::middleware('feature:ledger.web_card_deposits_enabled')->group(function () {
                Route::get('/card', [App\Http\Controllers\DepositController::class, 'create'])->name('create');
                Route::post('/card', [App\Http\Controllers\DepositController::class, 'store'])->name('store');
                Route::get('/confirm', [App\Http\Controllers\DepositController::class, 'confirm'])->name('confirm');
                Route::post('/payment-method', [App\Http\Controllers\DepositController::class, 'addPaymentMethod'])->name('payment-method.add');
                Route::delete('/payment-method/{id}', [App\Http\Controllers\DepositController::class, 'removePaymentMethod'])->name('payment-method.remove');
            });
            Route::post('/paysera/initiate', [App\Http\Controllers\PayseraDepositController::class, 'initiate'])->name('paysera.initiate');
            Route::get('/paysera/callback', [App\Http\Controllers\PayseraDepositController::class, 'callback'])->name('paysera.callback');
        });

        // Simulated deposit routes (demo fiat rails — ledger.direct_funding_enabled).
        // GET /wallet/deposit above stays available.
        Route::prefix('deposit')->name('deposit.')->middleware('feature:ledger.direct_funding_enabled')->group(function () {
            // Demo/Simulated deposits (only in demo mode)
            Route::post('/simulate', [App\Http\Controllers\DepositController::class, 'simulateDeposit'])->name('simulate');

            // Bank deposits
            Route::get('/bank', function () {
                $account = Auth::user()->accounts()->first();

                return view('wallet.deposit-bank', compact('account'));
            })->name('bank');

            // Paysera deposits
            Route::get('/paysera', function () {
                $account = Auth::user()->accounts()->first();

                return view('wallet.deposit-paysera', compact('account'));
            })->name('paysera');

            // Open Banking deposits
            Route::get('/openbanking', function () {
                $account = Auth::user()->accounts()->first();

                return view('wallet.deposit-openbanking', compact('account'));
            })->name('openbanking');
            Route::post('/openbanking/initiate', [App\Http\Controllers\OpenBankingDepositController::class, 'initiate'])->name('openbanking.initiate');
            Route::get('/openbanking/callback', [App\Http\Controllers\OpenBankingDepositController::class, 'callback'])->name('openbanking.callback');

            // Manual bank transfer
            Route::get('/manual', function () {
                $account = Auth::user()->accounts()->first();
                $bankDetails = config('cgo.bank_details');
                $isDemo = app()->environment('demo');

                return view('wallet.deposit-manual', compact('account', 'bankDetails', 'isDemo'));
            })->name('manual');

            // Crypto deposits
            Route::get('/crypto', function () {
                $cryptoAddresses = config('cgo.deposit_addresses');
                $isDemo = app()->environment('demo');

                return view('wallet.deposit-crypto', compact('cryptoAddresses', 'isDemo'));
            })->name('crypto');
        });

        // Bank withdrawal routes (ledger.direct_funding_enabled): the bank
        // payout activity is a stub, so these only debit the ledger.
        // GET /wallet/withdraw above stays available.
        Route::prefix('withdraw')->name('withdraw.')->middleware('feature:ledger.direct_funding_enabled')->group(function () {
            Route::get('/bank', [App\Http\Controllers\WithdrawalController::class, 'create'])->name('create');
            Route::post('/bank', [App\Http\Controllers\WithdrawalController::class, 'store'])->name('store');

            // OpenBanking withdrawal routes
            Route::get('/openbanking', [App\Http\Controllers\OpenBankingWithdrawalController::class, 'create'])->name('openbanking');
            Route::post('/openbanking/initiate', [App\Http\Controllers\OpenBankingWithdrawalController::class, 'initiate'])->name('openbanking.initiate');
            Route::get('/openbanking/callback', [App\Http\Controllers\OpenBankingWithdrawalController::class, 'callback'])->name('openbanking.callback');
            Route::post('/openbanking/select-account', [App\Http\Controllers\OpenBankingWithdrawalController::class, 'selectAccount'])->name('openbanking.select-account');
            Route::post('/openbanking/process', [App\Http\Controllers\OpenBankingWithdrawalController::class, 'processWithAccount'])->name('openbanking.process');
        });
    });
});

// API Documentation routes — production requires authentication
$apiDocsMiddleware = app()->environment('production')
    ? ['auth', 'verified', 'L5Swagger\Http\Middleware\Config']
    : ['L5Swagger\Http\Middleware\Config'];

Route::middleware(app()->environment('production') ? ['auth', 'verified'] : [])
    ->get('/docs/api-docs.json', function () {
        $path = storage_path('api-docs/api-docs.json');
        if (! file_exists($path)) {
            abort(404, 'API documentation not found. Run: php artisan l5-swagger:generate');
        }

        return response()->json(json_decode(file_get_contents($path), true));
    });

// L5-Swagger routes - manually register since they're not loading automatically
Route::group([
    'middleware'               => $apiDocsMiddleware,
    'l5-swagger.documentation' => 'default',
], function () {
    Route::get('/api/documentation', '\L5Swagger\Http\Controllers\SwaggerController@api')
        ->name('l5-swagger.default.api');

    Route::get('/docs', '\L5Swagger\Http\Controllers\SwaggerController@docs')
        ->name('l5-swagger.default.docs');

    Route::get('/docs/asset/{asset}', '\L5Swagger\Http\Controllers\SwaggerAssetController@index')
        ->name('l5-swagger.default.asset');
});

// ---------------------------------------------------------------------------
// Foodo Insights — Restaurant Analytics Dashboard (demo / prototype)
// ---------------------------------------------------------------------------
Route::prefix('foodo')->group(function () {
    Route::get('/', [App\Http\Controllers\Foodo\FoodoDashboardController::class, 'index'])->name('foodo.dashboard');
    Route::get('/chat', [App\Http\Controllers\Foodo\FoodoChatController::class, 'index'])->name('foodo.chat');
    Route::post('/chat/message', [App\Http\Controllers\Foodo\FoodoChatController::class, 'send'])->name('foodo.chat.send');
    Route::get('/dish/demo', [App\Http\Controllers\Foodo\FoodoDishAnalysisController::class, 'demo'])->name('foodo.dish.demo');
    Route::get('/dish/{id}', [App\Http\Controllers\Foodo\FoodoDishAnalysisController::class, 'show'])->name('foodo.dish');
    Route::post('/dish/{id}/verify', [App\Http\Controllers\Foodo\FoodoDishAnalysisController::class, 'verify'])->name('foodo.dish.verify');
});

// Public payment receipt page — shareable, no auth (keyed on an unguessable
// 64-char share_token). This is the target of the `sharePayload` link
// returned by POST /api/v1/transactions/{txId}/receipt.
Route::get('/receipt/{shareToken}', [App\Http\Controllers\Web\ReceiptController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('receipt.show');

// SEO routes - Sitemap and Robots.txt
Route::get('/sitemap.xml', [App\Http\Controllers\SitemapController::class, 'index'])->name('sitemap');
Route::get('/robots.txt', [App\Http\Controllers\SitemapController::class, 'robots'])->name('robots');

Route::get('/.well-known/oauth-authorization-server', App\Domain\MCP\Discovery\AuthorizationServerMetadataController::class)
    ->middleware(['throttle:mcp.discovery'])
    ->name('mcp.discovery.authorization-server');

// RFC 7591 DCR is by design unauthenticated and called by external clients
// that have no Laravel session, so they cannot carry a CSRF token. Inheriting
// the `web` group's VerifyCsrfToken middleware (because this route lives in
// routes/web.php) returns 419 to every legitimate request. Strip CSRF here.
Route::post('/oauth/register', App\Domain\MCP\Auth\DynamicClientRegistrationController::class)
    ->middleware(['api', 'throttle:5,1'])
    ->withoutMiddleware([App\Http\Middleware\VerifyCsrfToken::class])
    ->name('mcp.oauth.register');
