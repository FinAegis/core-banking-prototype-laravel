<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Card Issuance Configuration
    |--------------------------------------------------------------------------
    |
    | This file configures the virtual card issuance system for tap-to-pay
    | functionality via Apple Pay and Google Pay.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Default Card Issuer
    |--------------------------------------------------------------------------
    |
    | The card issuer provider to use. Supported: "demo", "marqeta", "lithic",
    | "stripe_issuing", "fincard"
    |
    */

    'default_issuer' => env('CARD_ISSUER', 'demo'),

    /*
    | The older card API (/v1/cards, /v1/cardholders) issues through
    | CARD_ISSUER. By default it is open only with the demo issuer outside
    | production (the demo site); a deployment that issues through it sets
    | CARD_LEGACY_API_ENABLED=true. While it is closed it answers
    | ERR_CARDS_022 and never calls an issuer. Zelta runs the provider-neutral
    | card programme (/v1/cards/onboarding, /v1/cards/issued) and keeps it closed.
    */
    'legacy_api_enabled' => (bool) env(
        'CARD_LEGACY_API_ENABLED',
        env('CARD_ISSUER', 'demo') === 'demo' && env('APP_ENV', 'production') !== 'production',
    ),

    /*
    |--------------------------------------------------------------------------
    | Card providers (provider-neutral card programme)
    |--------------------------------------------------------------------------
    |
    | Which providers new cardholders may get. The provider is stored on the
    | cardholder and read from there afterwards, so changing the default never
    | moves an existing user. While the Lepo pilot is on, only the listed users
    | (uuids or e-mails, comma-separated) are offered Lepo cards.
    |
    */
    'providers' => [
        // Opt-in: an enabled provider without credentials would break cards
        // (and fails ops:verify-env in production). Zelta: CARD_PROVIDERS_ENABLED=lepo.
        'enabled'          => env('CARD_PROVIDERS_ENABLED', ''),
        'default'          => env('CARD_PROVIDER_DEFAULT', 'lepo'),
        'selection'        => env('CARD_PROVIDER_SELECTION', 'default'),
        'lepo_pilot_only'  => (bool) env('CARD_PROVIDER_LEPO_PILOT_ONLY', true),
        'lepo_pilot_users' => env('CARD_PROVIDER_LEPO_PILOT_USERS', ''),
        // The first network is the one the app offers by default.
        'lepo_deposit_networks' => env('LEPO_DEPOSIT_NETWORKS', 'arbitrum,polygon'),
        // How the app runs the identity check: hosted_url (our page with the
        // SumSub web SDK, opened in the app's browser) or sumsub_sdk (a token
        // for the native SumSub SDK).
        'lepo_kyc_method' => env('CARD_LEPO_KYC_METHOD', 'hosted_url'),
        // Which page hosted_url opens: ours (our page with the SumSub web SDK,
        // needs zelta.app on Lepo's SumSub allow list) or lepo (Lepo's own
        // hosted page from sumsub/kyc-url, any domain).
        'lepo_kyc_page' => env('CARD_LEPO_KYC_PAGE', 'ours'),
        // Where the identity-check page sends the user when the check is sent.
        'kyc_return_url'   => env('CARD_KYC_RETURN_URL', 'zelta://cards/kyc-done'),
        'kyc_link_minutes' => (int) env('CARD_KYC_LINK_MINUTES', 30),
        // Cards a user may hold at once (cancelled, expired and failed cards
        // do not count). Each top-up names its card, so two cards are safe.
        'lepo_max_cards' => (int) env('CARD_LEPO_MAX_CARDS', 1),
        // "Add to card": off until Lepo confirms the money path. Limits are
        // USDC decimal strings; a top-up link waits this long for a deposit.
        'lepo_topups_enabled'    => (bool) env('CARD_TOPUPS_ENABLED', false),
        'lepo_topup_min'         => (string) env('CARD_TOPUP_MIN', '10.00'),
        'lepo_topup_max'         => (string) env('CARD_TOPUP_MAX', '1000.00'),
        'lepo_topup_ttl_minutes' => (int) env('CARD_TOPUP_TTL_MINUTES', 60),
        // "Send to wallet" (money from the card back to the user's own wallet):
        // off until the read-only probe with the pilot user has set the chain
        // codes. Rows already past the unload keep being reconciled while off.
        // Limits are US-dollar decimal strings leaving the card.
        'lepo_withdrawals_enabled' => (bool) env('CARD_WITHDRAWALS_ENABLED', false),
        'lepo_withdrawal_networks' => env('LEPO_WITHDRAWAL_NETWORKS', 'arbitrum,polygon'),
        // Our network name to the provider's chain code ("arbitrum:ARB,polygon:MATIC").
        // A network without a code cannot be used.
        'lepo_withdrawal_chain_codes' => env('LEPO_WITHDRAWAL_CHAIN_CODES', ''),
        'lepo_withdrawal_min'         => (string) env('CARD_WITHDRAWAL_MIN', '5.00'),
        // Lepo's own minimum for a USDC withdrawal (10 USDC on 2026-12-05).
        'lepo_withdrawal_provider_min_usdc' => (string) env('LEPO_WITHDRAWAL_MIN_USDC', '10'),
        'lepo_withdrawal_max'               => (string) env('CARD_WITHDRAWAL_MAX', '1000.00'),
        'lepo_withdrawal_daily_max'         => (string) env('CARD_WITHDRAWAL_DAILY_MAX', '2000.00'),
        'lepo_withdrawal_daily_count'       => (int) env('CARD_WITHDRAWAL_DAILY_COUNT', 3),
        'lepo_withdrawal_address_hours'     => (int) env('CARD_WITHDRAWAL_NEW_ADDRESS_HOURS', 24),
        // "Set PIN": the owner chooses a 6-digit card PIN, which we pass to the
        // card provider and never keep. Off until the first live change works.
        'lepo_pin_enabled' => (bool) env('CARD_LEPO_PIN_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Issuer Configurations
    |--------------------------------------------------------------------------
    */

    'issuers' => [
        'demo' => [
            'driver' => 'demo',
        ],

        'marqeta' => [
            'driver'             => 'marqeta',
            'base_url'           => env('MARQETA_BASE_URL', 'https://sandbox-api.marqeta.com/v3'),
            'application_token'  => env('MARQETA_APPLICATION_TOKEN'),
            'admin_access_token' => env('MARQETA_ADMIN_ACCESS_TOKEN'),
            'webhook_secret'     => env('MARQETA_WEBHOOK_SECRET'),
            'hmac_secret'        => env('MARQETA_HMAC_SECRET'),
            'webhook_username'   => env('MARQETA_WEBHOOK_USERNAME'),
            'webhook_password'   => env('MARQETA_WEBHOOK_PASSWORD'),
        ],

        'lithic' => [
            'driver'         => 'lithic',
            'base_url'       => env('LITHIC_BASE_URL', 'https://sandbox.lithic.com/v1'),
            'api_key'        => env('LITHIC_API_KEY'),
            'webhook_secret' => env('LITHIC_WEBHOOK_SECRET'),
        ],

        'stripe_issuing' => [
            'driver'         => 'stripe_issuing',
            'api_key'        => env('STRIPE_SECRET'),
            'webhook_secret' => env('STRIPE_ISSUING_WEBHOOK_SECRET'),
        ],

        // FinCard (FinHub BFF, finhub.cloud) — prefunded stored-value virtual
        // cards. Auth is a session-JWT login (no request signing on our side;
        // FinHub's BFF signs to its upstream). Inbound webhooks are RSA-signed
        // and verified with `webhook_public_key`.
        // @see docs/superpowers/specs/2026-07-06-fincard-card-issuing-design.md
        'fincard' => [
            'driver'               => 'fincard',
            'base_url'             => env('FINCARD_BASE_URL', 'https://sandbox.finhub.cloud/api/v2.1/fincard/virtual'),
            'tenant_id'            => env('FINCARD_TENANT_ID'),
            'org_id'               => env('FINCARD_ORG_ID'),
            'user_id'              => env('FINCARD_USER_ID'),
            'username'             => env('FINCARD_USERNAME'),
            'password'             => env('FINCARD_PASSWORD'),
            'forwarded_from'       => env('FINCARD_FORWARDED_FROM', 'zelta'),
            'webhook_public_key'   => env('FINCARD_WEBHOOK_PUBLIC_KEY', ''),
            'default_card_type_id' => env('FINCARD_DEFAULT_CARD_TYPE_ID'),
            'default_coin_key'     => env('FINCARD_DEFAULT_COIN_KEY', 'USDT_TRC20'),

            // DEV/QA ONLY — enables POST /v1/cards/dev/simulate-deposit, a
            // money-crediting test affordance for the funding UI. The route is
            // registered in non-production ONLY; this flag is a second gate.
            // Never set in production.
            'dev_simulate_enabled' => (bool) env('FINCARD_DEV_SIMULATE_ENABLED', false),
        ],

        // Lepo Finance — virtual cards issued by Interlace, identity checks by
        // SumSub, funding from USDC/USDT deposits. A company API key in the
        // `x-api-key` header; every user-scoped call names the Lepo user id.
        // Inbound webhooks carry a lowercase hex HMAC-SHA256 of the raw body
        // (header X-LepoFinance-Signature) keyed by `webhook_secret`.
        // Tier and card-type ids are partner data: env only, never in code.
        'lepo' => [
            'driver'               => 'lepo',
            'base_url'             => env('LEPO_BASE_URL', 'https://api.lepofinance.com/api/v2'),
            'api_key'              => env('LEPO_API_KEY'),
            'webhook_secret'       => env('LEPO_WEBHOOK_SECRET', ''),
            'card_type_id_virtual' => env('LEPO_CARD_TYPE_ID_VIRTUAL'),
            'tier_id'              => env('LEPO_TIER_ID'),
            'timeout_seconds'      => (int) env('LEPO_TIMEOUT_SECONDS', 15),
            // The card's fees, shown to the app at onboarding and used for the
            // top-up minimum: a one-time issuance fee and a monthly fee (USD
            // cents, both taken by the provider) and the card-load fee as a
            // fraction of the loaded amount (0.015 = 1.5 %).
            'fees' => [
                'issuance_fee_cents' => (int) env('LEPO_CARD_ISSUANCE_FEE_CENTS', 100),
                'monthly_fee_cents'  => (int) env('LEPO_CARD_MONTHLY_FEE_CENTS', 100),
                'topup_fee_fraction' => (string) env('LEPO_CARD_TOPUP_FEE_FRACTION', '0.015'),
            ],
            // What the card is, as the app describes it (provider-neutral;
            // Lepo does not report the card network). withdrawal_fees is the
            // network fee of "Send to wallet" per network, from the
            // read-only fee-and-quota probe.
            'product' => [
                'id'            => env('LEPO_CARD_PRODUCT_ID', 'zelta-virtual-visa'),
                'name'          => env('LEPO_CARD_PRODUCT_NAME', 'Zelta Visa card'),
                'network'       => env('LEPO_CARD_NETWORK', 'visa'),
                'form'          => env('LEPO_CARD_FORM', 'virtual'),
                'phone_wallets' => env('LEPO_CARD_PHONE_WALLETS', 'google_pay'),
                'atm'           => (bool) env('LEPO_CARD_ATM', false),
                // Where the card is issued, two letters (for example US).
                'issued_in'       => env('LEPO_CARD_ISSUED_IN'),
                'withdrawal_fees' => env('LEPO_WITHDRAWAL_FEES', 'polygon:0.20,arbitrum:0.22'),
            ],
            // A second card the user can choose instead of (or next to) the
            // first. It is offered only when the id, the name and the card
            // type id are all set; its card type id is partner data like
            // card_type_id_virtual. "Send to wallet" fees are the same.
            'product_2' => [
                'id'            => env('LEPO_CARD_PRODUCT_2_ID'),
                'card_type_id'  => env('LEPO_CARD_PRODUCT_2_TYPE_ID'),
                'name'          => env('LEPO_CARD_PRODUCT_2_NAME'),
                'network'       => env('LEPO_CARD_PRODUCT_2_NETWORK', 'visa'),
                'form'          => env('LEPO_CARD_PRODUCT_2_FORM', 'virtual'),
                'phone_wallets' => env('LEPO_CARD_PRODUCT_2_PHONE_WALLETS', ''),
                'atm'           => (bool) env('LEPO_CARD_PRODUCT_2_ATM', false),
                'issued_in'     => env('LEPO_CARD_PRODUCT_2_ISSUED_IN'),
            ],
            // Interlace Widget.js for the card-details page (staging:
            // https://staging-static.univisioncard.com/api/sdk/card/1.0.0/index.min.js).
            'widget_script_url' => env('LEPO_WIDGET_SCRIPT_URL') ?: 'https://static.univisioncard.com/api/sdk/card/1.0.0/index.min.js',
            // Hosts of Lepo's own card page (widgetUrl), comma-separated, which
            // the details page frames; empty or any other host uses Widget.js.
            'widget_page_hosts' => (string) env('LEPO_WIDGET_PAGE_HOSTS', ''),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | JIT Funding Configuration
    |--------------------------------------------------------------------------
    |
    | Just-in-Time funding settings for real-time card authorization.
    |
    */

    'jit_funding' => [
        // Maximum latency budget for authorization (milliseconds)
        'latency_budget_ms' => env('CARD_AUTH_LATENCY_BUDGET', 2000),

        // Default stablecoin for funding card transactions
        'default_token' => env('CARD_FUNDING_TOKEN', 'USDC'),

        // Supported tokens for card funding
        'supported_tokens' => ['USDC', 'USDT', 'DAI'],

        // Whether to allow partial approvals
        'allow_partial_approval' => env('CARD_ALLOW_PARTIAL', false),

        // Per-card rate limit: maximum JIT authorization attempts per 60-second window.
        // Prevents a compromised card token from flooding the authorization pipeline.
        'max_auth_per_minute' => (int) env('CARD_JIT_MAX_AUTH_PER_MINUTE', 10),

        // Live issuers only (CARD_ISSUER other than demo): approved amounts
        // are held against the cardholder's balance for this long, so later
        // authorizations cannot spend the same funds.
        'hold_ttl_seconds' => (int) env('CARD_JIT_HOLD_TTL_SECONDS', 604800),
    ],

    /*
    |--------------------------------------------------------------------------
    | Card Limits
    |--------------------------------------------------------------------------
    */

    'limits' => [
        // Maximum cards per user
        'max_cards_per_user' => env('CARD_MAX_PER_USER', 5),

        // Default daily spending limit (in USD cents)
        'default_daily_limit' => env('CARD_DAILY_LIMIT', 500000), // $5,000

        // Default per-transaction limit (in USD cents)
        'default_transaction_limit' => env('CARD_TRANSACTION_LIMIT', 100000), // $1,000
    ],

    /*
    |--------------------------------------------------------------------------
    | Apple Pay / Google Pay Configuration
    |--------------------------------------------------------------------------
    */

    'wallet_provisioning' => [
        'apple_pay' => [
            'enabled'          => env('APPLE_PAY_ENABLED', true),
            'certificate_path' => env('APPLE_PAY_CERTIFICATE_PATH'),
            'key_path'         => env('APPLE_PAY_KEY_PATH'),
            'merchant_id'      => env('APPLE_PAY_MERCHANT_ID'),
        ],

        'google_pay' => [
            'enabled'          => env('GOOGLE_PAY_ENABLED', true),
            'wallet_issuer_id' => env('GOOGLE_PAY_WALLET_ISSUER_ID'),
            'backend_url'      => env('GOOGLE_PAY_BACKEND_URL'),
        ],
    ],
];
