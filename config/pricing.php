<?php

/**
 * Plan B v1.3.0 — Pricing configuration.
 *
 * Renamed from config/fees.php per ADR-0003 (Pricing bounded context).
 *
 * Fee-tier amounts: verify tx_flat_eur_cents / tx_flat_asset_amount against
 * the commercial agreement before a production deploy. The values below are
 * sourced from commercial §10.2 + deltas Q4 sample and are placeholders.
 *
 * IMPORTANT: Domain/Subscription code must NEVER read config('pricing.tiers')
 * directly — it goes through the ResolveFeeTier query handler. This file is
 * the query handler's backing store only.
 *
 * @see docs/adr/0003-pricing-bounded-context.md
 * @see docs/archive/BACKEND_HANDOVER_PLAN_B_COMMERCIAL.md §2 (fee resolver)
 * @see docs/archive/BACKEND_HANDOVER_PLAN_B_REVIEW_DELTAS.md Backend-Q4
 */

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Fee tiers
    |--------------------------------------------------------------------------
    |
    | tx_flat_eur_cents    — flat fee per transaction in EUR cents (€0.20 = 20)
    | tx_flat_asset_amount — flat fee in USDC smallest-unit (1.0 USDC = 1000000)
    | swap_margin_bps      — swap margin in basis points (1 bp = 0.01%)
    | ramp_margin_bps      — ramp margin in basis points
    |
    | PLACEHOLDER VALUES — verify against commercial agreement before baking
    | into production. Update this file; no migration or code change needed.
    |
    */

    'tiers' => [
        'free' => [
            'tx_flat_eur_cents'    => 20,          // €0.20 per commercial §10.2 (verify before prod)
            'tx_flat_asset_amount' => '1000000',   // 1.0 USDC (6 decimals)
            'swap_margin_bps'      => 20,
            'ramp_margin_bps'      => 100,
        ],
        'pro' => [
            'tx_flat_eur_cents'    => 5,            // €0.05 per commercial §10.2 (verify before prod)
            'tx_flat_asset_amount' => '50000',      // 0.05 USDC
            'swap_margin_bps'      => 5,
            'ramp_margin_bps'      => 50,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Public price list (GET /api/v1/pricing)
    |--------------------------------------------------------------------------
    |
    | The prices the app shows for the free plan and Zelta Pro, in US dollars.
    | Money is a decimal string; percents are percents ("0.5" is 0.5 %).
    | free_transfers_per_month null means unlimited.
    |
    | The card partner's own fees (the monthly card fee and its share of a
    | card top-up) are NOT here: PriceList reads them from
    | config/cardissuance.php, so a change there stays in one place. On the
    | free plan a top-up costs the card partner's percent plus
    | zelta_topup_percent. On Pro the top-up percent, its monthly cap and the
    | percent above the cap are set directly (Zelta covers the gap below the
    | cap). These are shown only; no fee is charged from them yet.
    |
    | starts_at (PRICING_STARTS_AT, ISO 8601) is the day the prices and the
    | sale of Zelta Pro start; empty means no date is set.
    |
    | notice_at (PRICING_NOTICE_AT, ISO 8601) is the notice day: from it the
    | Zelta Terms show the new fees and zelta.app/prices is served, which is
    | the notice to people. Our Terms promise at least 30 days' notice of a
    | new fee, so the notice day counts only when starts_at leaves 30 full
    | days after it (no earlier than 00:00 UTC on the 31st day); otherwise
    | nothing is shown and ops:verify-env warns. The global fee switch and
    | the sale of Zelta Pro also wait for such a notice (pricesInForce).
    |
    */

    'price_list' => [
        'version'  => 1,
        'currency' => 'USD',
        'free'     => [
            'free_transfers_per_month' => (int) env('PRICING_FREE_TRANSFERS_PER_MONTH', 10),
            'transfer_fee'             => (string) env('PRICING_FREE_TRANSFER_FEE', '0.20'),
            'card_price'               => (string) env('PRICING_FREE_CARD_PRICE', '9.00'),
            'zelta_topup_percent'      => (string) env('PRICING_FREE_TOPUP_PERCENT', '0.5'),
            'bank_fee_percent'         => (string) env('PRICING_FREE_BANK_FEE_PERCENT', '1.0'),
        ],
        'pro' => [
            'free_transfers_per_month' => null,
            'transfer_fee'             => (string) env('PRICING_PRO_TRANSFER_FEE', '0.00'),
            'card_price'               => (string) env('PRICING_PRO_CARD_PRICE', '0.00'),
            // Zelta covers the card partner's monthly fee for a Pro person.
            'card_monthly_fee' => (string) env('PRICING_PRO_CARD_MONTHLY_FEE', '0.00'),
            // Pro's top-up percent is set directly, not partner + Zelta:
            // Zelta covers the gap to the partner's share on top-ups up to
            // the monthly cap; above it the higher percent applies. Shown
            // only for now; no fee is charged from these yet. Leave the cap
            // empty for no cap (both cap fields are then null).
            'topup_fee_percent'           => (string) env('PRICING_PRO_TOPUP_FEE_PERCENT', '1.0'),
            'topup_fee_cap_monthly'       => env('PRICING_PRO_TOPUP_FEE_CAP_MONTHLY', '500.00'),
            'topup_fee_percent_above_cap' => env('PRICING_PRO_TOPUP_FEE_PERCENT_ABOVE_CAP', '1.5'),
            'bank_fee_percent'            => (string) env('PRICING_PRO_BANK_FEE_PERCENT', '0.5'),
        ],
        'starts_at' => env('PRICING_STARTS_AT'),
        'notice_at' => env('PRICING_NOTICE_AT'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Zelta's card top-up fee
    |--------------------------------------------------------------------------
    |
    | When the switch is on and the fee wallet is set, a top-up from a build
    | that can show the fee carries Zelta's fee as a second USDC transfer in
    | the same signed operation: the card price on the first free-plan
    | top-up, then zelta_topup_percent of each free-plan top-up. Off by
    | default. The fee wallet is an EVM address that Zelta controls; the app
    | must pin it in a release before the switch goes on.
    |
    */

    'topup_fees' => [
        'enabled'    => (bool) env('PRICING_TOPUP_FEES_ENABLED', false),
        'fee_wallet' => (string) env('PRICING_FEE_WALLET_EVM', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Quote TTL (seconds, per kind)
    |--------------------------------------------------------------------------
    |
    | Different kinds have different price-drift profiles. Swap quotes are
    | very short-lived (AMM prices move fast). Subscription/deposit are flat
    | and long-lived.
    |
    */

    'quote_ttl_seconds' => [
        'send'                  => 300,    // 5 min — gas estimation drift is slow
        'swap'                  => 30,     // 30 s  — AMM prices move fast
        'ramp_buy'              => 60,     // 60 s  — Stripe Bridge quote window
        'ramp_sell'             => 60,
        'subscription_initial'  => 3600,   // 60 min — flat price, user may delay during consent
        'card_waitlist_deposit' => 3600,   // 60 min — flat €5, no rate drift
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limiting
    |--------------------------------------------------------------------------
    */

    'rate_limit' => [
        'quotes_per_minute_per_user' => 60,
        'quotes_per_minute_per_ip'   => 600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pepper env key
    |--------------------------------------------------------------------------
    |
    | The PRICING_QUOTE_PEPPER env var is read via config('pricing.quote_pepper').
    | See config/services.php for the actual env() binding.
    |
    */

    'quote_pepper_env_key' => 'PRICING_QUOTE_PEPPER',

    /*
    |--------------------------------------------------------------------------
    | Fee-collector wallet addresses (per chain)
    |--------------------------------------------------------------------------
    |
    | These are the EOA / smart-account addresses that receive service fees.
    | Provisioned via the ADR-0001 KMS-backed wallet setup (separate ops concern).
    | PLACEHOLDER — fill in before first on-chain fee collection.
    |
    */

    'fee_collectors' => [
        'polygon'  => env('FEE_COLLECTOR_POLYGON', ''),
        'base'     => env('FEE_COLLECTOR_BASE', ''),
        'arbitrum' => env('FEE_COLLECTOR_ARBITRUM', ''),
        'ethereum' => env('FEE_COLLECTOR_ETHEREUM', ''),
        'solana'   => env('FEE_COLLECTOR_SOLANA', ''),
    ],

];
