<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Solana Send Configuration
    |--------------------------------------------------------------------------
    */

    'solana' => [
        // Public RPC endpoint used to broadcast signed transactions.
        // Helius mainnet RPC supports api-key as query param.
        'rpc_url' => (string) env('HELIUS_RPC_URL', 'https://mainnet.helius-rpc.com'),
        // Confirmation level required before treating a tx as confirmed.
        // Options: processed | confirmed | finalized
        'commitment' => (string) env('SOLANA_COMMITMENT', 'confirmed'),
        // Microlamports per compute unit for priority fee. Bump under congestion.
        'priority_fee_microlamports' => (int) env('SOLANA_PRIORITY_FEE_MICROLAMPORTS', 1000),
        // Compute unit limit for a single SPL transfer (with optional ATA create).
        'compute_unit_limit' => (int) env('SOLANA_COMPUTE_UNIT_LIMIT', 200000),

        // A send to someone without a token account first creates it, and the
        // sponsor pays its rent (about 0.002 SOL). The receiver can close the
        // account and keep that rent, so creations are capped per UTC day.
        // In December 2026 scripted accounts sent dust again and again to a
        // receiver that closed its account after each send, so the sponsor
        // also opens one only for a send of at least `min_amount`, from an
        // account older than `trusted_after_days` or with deposits of at least
        // `min_amount`, and never again for a receiver who closed it.
        'new_receiver_accounts' => [
            'per_user_daily'     => (int) env('WALLET_SOLANA_NEW_RECEIVER_PER_USER_DAILY', 1),
            'global_daily'       => (int) env('WALLET_SOLANA_NEW_RECEIVER_GLOBAL_DAILY', 10),
            'min_amount'         => (string) env('WALLET_SOLANA_NEW_RECEIVER_MIN_AMOUNT', '1'),
            'trusted_after_days' => (int) env('WALLET_SOLANA_NEW_RECEIVER_TRUSTED_AFTER_DAYS', 7),
        ],

        /*
        |----------------------------------------------------------------------
        | Fee-Payer (Sponsor) Account
        |----------------------------------------------------------------------
        |
        | A non-custodial Solana wallet holds SPL stablecoins but typically no
        | SOL, so it cannot pay its own transaction fee — the send fails with
        | "Attempt to debit an account but found no record of a prior credit".
        | When `secret_key` is set, the platform's sponsor account becomes the
        | transaction fee payer (account index 0) and co-signs every send; the
        | user's device still signs as the transfer authority. Leave it empty
        | to keep the legacy behaviour (sender pays its own fee).
        |
        | `secret_key` is the base58-encoded 64-byte ed25519 secret key
        | (32-byte seed || 32-byte public key — the standard Solana layout).
        | Generate it OFF-machine and store it only in the secret manager.
        |
        */
        'sponsor' => [
            'secret_key' => (string) env('WALLET_SOLANA_SPONSOR_SECRET_KEY', ''),
            // Alert threshold for the scheduled balance check, in lamports.
            // 1 SOL = 1_000_000_000 lamports; default 0.1 SOL.
            'low_balance_lamports' => (int) env('WALLET_SOLANA_SPONSOR_LOW_BALANCE_LAMPORTS', 100_000_000),
        ],

        /*
        |----------------------------------------------------------------------
        | Inbound Dust Filter
        |----------------------------------------------------------------------
        |
        | Solana addresses are public, so anyone can send a wallet tiny
        | unsolicited SOL transfers ("dusting" / address-poisoning spam).
        | Inbound native-SOL transfers below this threshold are still
        | recorded as a BlockchainTransaction for audit, but are kept out of
        | the activity feed and suppress the push notification — so spam does
        | not buzz the user. Token transfers (USDC/USDT) are never filtered.
        |
        */
        'dust' => [
            'min_inbound_sol' => (string) env('WALLET_SOLANA_DUST_MIN_INBOUND_SOL', '0.001'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | EVM Send Configuration
    |--------------------------------------------------------------------------
    */

    'evm' => [
        // Networks enabled for outbound dispatch. Mobile validates against
        // PaymentNetwork enum, so values must match (lowercase casing).
        //
        // Ethereum L1 is intentionally excluded by default: a single L1 send
        // can cost $1-$20+ in gas (vs fractions of a cent on the L2s), and we
        // sponsor that gas. The L2s — polygon/base/arbitrum — cover real usage
        // cheaply. Re-add 'ethereum' only with a deliberate cost decision.
        'enabled_networks' => array_filter(array_map(
            'trim',
            explode(',', (string) env('WALLET_SEND_EVM_NETWORKS', 'polygon,base,arbitrum')),
        )),
        // Who sponsors and broadcasts EVM sends, in order. Prepare tries the
        // next one when one fails; a provider that cannot be reached is
        // skipped for userop_provider_down_seconds. Alchemy is used only when
        // ALCHEMY_GAS_POLICY_ID and its key are set (see config/relayer.php).
        'userop_providers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WALLET_EVM_USEROP_PROVIDERS', 'pimlico')),
        ))),
        'userop_provider_down_seconds' => (int) env('WALLET_EVM_USEROP_PROVIDER_DOWN_SECONDS', 300),
        // A provider with another one after it gets one try of this many
        // seconds for its first call (Pimlico's gas price, Alchemy's
        // sponsorship), so the user does not wait for retries.
        'userop_fail_fast_timeout_seconds' => (int) env('WALLET_EVM_USEROP_FAIL_FAST_TIMEOUT_SECONDS', 8),
        // Token used to pay sponsorship fee. Must be supported by the paymaster.
        'fee_token' => (string) env('WALLET_SEND_EVM_FEE_TOKEN', 'USDC'),
    ],

    /*
    | The smallest amount a wallet send may move. Every send is sponsored, and
    | dust sends are used for address poisoning and to waste the sponsor's fees.
    */
    'send' => [
        'min_amount' => (string) env('WALLET_SEND_MIN_AMOUNT', '0.01'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sponsored-Send Abuse Guardrail
    |--------------------------------------------------------------------------
    |
    | Gas-sponsored sends (EVM via the Pimlico paymaster, Solana via the fee
    | payer) cost the platform real money per transaction. These caps bound
    | that exposure: a per-user daily limit stops a single scripted account,
    | and a global daily ceiling is a kill-switch against a mass-abuse spike.
    | Counts reset at 00:00 UTC. Defaults are generous enough to be invisible
    | to real users.
    |
    */

    'sponsorship' => [
        'per_user_daily_limit' => (int) env('WALLET_SEND_PER_USER_DAILY_LIMIT', 30),
        'global_daily_limit'   => (int) env('WALLET_SEND_GLOBAL_DAILY_LIMIT', 5000),

        // A sponsored EVM send is refused when the bundler's gas price is at
        // or above this many gwei (a bundler fault or an extreme spike).
        'max_fee_per_gas_gwei' => (int) env('WALLET_MAX_FEE_PER_GAS_GWEI', 3000),

        // Optional value-denominated cap on top of the count caps: total
        // estimated USD the platform will spend on sponsored gas per UTC day.
        // Null/empty disables the check. The spend counter accumulates at
        // confirmation time (when the real fee is known), so enforcement
        // trails in-flight sends slightly — a burst can overshoot the budget,
        // bounded by the count caps above. See SponsorshipCostTracker.
        'daily_budget_usd' => env('WALLET_SPONSORSHIP_DAILY_BUDGET_USD'),

        // USD prices of ETH, POL and SOL for the spend counter, from Alchemy's
        // Prices API (NativeTokenUsdPrices). No key means no USD is counted.
        'usd_prices' => [
            'alchemy_api_key' => env('ALCHEMY_API_KEY'),
            'base_url'        => env('WALLET_USD_PRICES_URL', 'https://api.g.alchemy.com/prices/v1'),
            'cache_seconds'   => (int) env('WALLET_USD_PRICES_CACHE_SECONDS', 600),
            'max_age_seconds' => (int) env('WALLET_USD_PRICES_MAX_AGE_SECONDS', 3600),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Wallet Address Registration (POST /api/v1/wallet/addresses)
    |--------------------------------------------------------------------------
    |
    | Every registered address is watched (Helius/Alchemy) and attributes
    | inbound transfers to its owner, so registration is bounded. Re-posting
    | addresses a user already owns is never limited.
    |
    | ownership_verification: enforce | monitor | off. `enforce` requires each
    | new address to be a wallet of the caller's Privy account (Privy server
    | API, needs PRIVY_APP_SECRET) and fails closed when Privy cannot be
    | asked. `monitor` runs the same check but only logs mismatches — use it
    | to confirm real users pass, then switch to `enforce`. The same check
    | covers a caller-supplied relayer smart-account owner address the user
    | does not hold yet (not the server-derived onboarding owner).
    |
    | max_addresses_per_chain: distinct Privy addresses one user may hold per
    | chain (the EVM address counts once for all EVM chains). A normal user
    | has exactly one; the headroom covers wallet migrations.
    |
    | max_smart_account_owners: distinct owner addresses one user may create
    | relayer smart accounts for (POST /api/v1/relayer/account and
    | /api/v1/wallet/create-account). A normal user has one owner mirrored
    | across the EVM networks.
    |
    | max_new_claims_per_hour: registrations that add an address the user
    | does not hold yet (refused ones count too, so probing is bounded).
    |
    | inbound_side_effects_per_address_per_hour: above this many matched
    | Solana webhook transactions for one address in an hour, the per-tx
    | balance RPC pre-warm and push are skipped (the transfer is still
    | recorded). Bounds the cost of a watched address with heavy traffic.
    |
    */

    'address_registration' => [
        'ownership_verification'                    => (string) env('WALLET_ADDRESS_OWNERSHIP_VERIFICATION', 'monitor'),
        'max_addresses_per_chain'                   => (int) env('WALLET_ADDRESS_MAX_PER_CHAIN', 3),
        'max_smart_account_owners'                  => (int) env('WALLET_SMART_ACCOUNT_MAX_OWNERS', 3),
        'max_new_claims_per_hour'                   => (int) env('WALLET_ADDRESS_NEW_CLAIMS_PER_HOUR', 10),
        'inbound_side_effects_per_address_per_hour' => (int) env('WALLET_INBOUND_SIDE_EFFECTS_PER_ADDRESS_PER_HOUR', 120),
    ],
];
