<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Gas Relayer Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the ERC-4337 gas relayer (meta-transaction service).
    | This allows users to execute transactions without holding native gas tokens.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Default Network
    |--------------------------------------------------------------------------
    */

    'default_network' => env('RELAYER_DEFAULT_NETWORK', 'polygon'),

    /*
    |--------------------------------------------------------------------------
    | Generic sponsorship (REST POST /api/v1/relayer/sponsor, GraphQL
    | sponsorTransaction)
    |--------------------------------------------------------------------------
    |
    | Operator-paid gas for client-built UserOperations. Secure by default:
    | on only for APP_ENV=local, testing or demo, off for every other value;
    | an explicit RELAYER_GENERIC_SPONSOR_ENABLED value always wins. When off,
    | the REST route answers 404 and the mutation returns an error. When on,
    | SponsorshipRequestValidator binds the sender to the caller and only
    | sponsors USDC/USDT transfers on WALLET_SEND_EVM_NETWORKS. The wallet send
    | flow (/api/v1/wallet/transactions/*) does not depend on this flag.
    |
    */

    'generic_sponsor_enabled' => (bool) env('RELAYER_GENERIC_SPONSOR_ENABLED', in_array(env('APP_ENV', 'production'), ['local', 'testing', 'demo'], true)),

    // Cache TTL for read-only RPC calls (blockNumber, gasPrice) in seconds.
    // Reduces Alchemy/Infura usage by serving cached results for repeated queries.
    'rpc_cache_ttl_seconds' => (int) env('RPC_CACHE_TTL', 15),

    /*
    |--------------------------------------------------------------------------
    | Fee Configuration
    |--------------------------------------------------------------------------
    */

    'fees' => [
        // Supported tokens for fee payment
        'supported_tokens' => ['USDC', 'USDT'],

        // Default token for fee payment
        'default_token' => env('RELAYER_FEE_TOKEN', 'USDC'),

        // Fee markup percentage (e.g., 0.1 = 10% markup over actual gas cost)
        'markup_percentage' => env('RELAYER_FEE_MARKUP', 0.1),

        // Minimum fee in USD
        'minimum_fee' => env('RELAYER_MIN_FEE', 0.01),
    ],

    /*
    |--------------------------------------------------------------------------
    | Network Configurations
    |--------------------------------------------------------------------------
    */

    'networks' => [
        'polygon' => [
            'chain_id' => 137,
            'rpc_url'  => env('POLYGON_RPC_URL', 'https://polygon-rpc.com'),
            // Asked for reads when rpc_url cannot be reached (an Alchemy outage).
            'rpc_fallback_url' => env('POLYGON_RPC_FALLBACK_URL', 'https://polygon-bor-rpc.publicnode.com'),
            'entry_point'      => '0x5FF137D4b0FDCD49DcA30c7CF57E578a026d2789',
            'paymaster'        => env('POLYGON_PAYMASTER_ADDRESS'),
            'bundler_url'      => env('POLYGON_BUNDLER_URL'),
        ],

        'arbitrum' => [
            'chain_id' => 42161,
            'rpc_url'  => env('ARBITRUM_RPC_URL', 'https://arb1.arbitrum.io/rpc'),
            // Asked for reads when rpc_url cannot be reached (an Alchemy outage).
            'rpc_fallback_url' => env('ARBITRUM_RPC_FALLBACK_URL', 'https://arb1.arbitrum.io/rpc'),
            'entry_point'      => '0x5FF137D4b0FDCD49DcA30c7CF57E578a026d2789',
            'paymaster'        => env('ARBITRUM_PAYMASTER_ADDRESS'),
            'bundler_url'      => env('ARBITRUM_BUNDLER_URL'),
        ],

        'base' => [
            'chain_id' => 8453,
            'rpc_url'  => env('BASE_RPC_URL', 'https://mainnet.base.org'),
            // Asked for reads when rpc_url cannot be reached (an Alchemy outage).
            'rpc_fallback_url' => env('BASE_RPC_FALLBACK_URL', 'https://mainnet.base.org'),
            'entry_point'      => '0x5FF137D4b0FDCD49DcA30c7CF57E578a026d2789',
            'paymaster'        => env('BASE_PAYMASTER_ADDRESS'),
            'bundler_url'      => env('BASE_BUNDLER_URL'),
        ],

        'ethereum' => [
            'chain_id' => 1,
            'rpc_url'  => env('ETHEREUM_RPC_URL', 'https://eth.llamarpc.com'),
            // Asked for reads when rpc_url cannot be reached (an Alchemy outage).
            'rpc_fallback_url' => env('ETHEREUM_RPC_FALLBACK_URL', 'https://eth.llamarpc.com'),
            'entry_point'      => '0x5FF137D4b0FDCD49DcA30c7CF57E578a026d2789',
            'paymaster'        => env('ETHEREUM_PAYMASTER_ADDRESS'),
            'bundler_url'      => env('ETHEREUM_BUNDLER_URL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Bundler Configuration
    |--------------------------------------------------------------------------
    */

    'bundler' => [
        // Use demo bundler for development
        'driver' => env('BUNDLER_DRIVER', 'demo'),

        // External bundler providers
        'providers' => [
            'pimlico' => [
                'api_key' => env('PIMLICO_API_KEY'),
            ],
            'stackup' => [
                'api_key' => env('STACKUP_API_KEY'),
            ],
            'alchemy' => [
                'api_key' => env('ALCHEMY_API_KEY'),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    */

    'rate_limits' => [
        // Max sponsored transactions per user per day
        'per_user_daily' => env('RELAYER_DAILY_LIMIT', 100),

        // Max sponsored value per user per day (in USD)
        'per_user_daily_value' => env('RELAYER_DAILY_VALUE_LIMIT', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Smart Account Configuration (v2.6.0)
    |--------------------------------------------------------------------------
    |
    | Configuration for ERC-4337 smart account factories.
    |
    */

    'smart_accounts' => [
        // Factory contract addresses per network (SimpleAccountFactory or custom)
        'factory_addresses' => [
            'polygon'  => env('POLYGON_FACTORY_ADDRESS', '0x9406Cc6185a346906296840746125a0E44976454'),
            'base'     => env('BASE_FACTORY_ADDRESS', '0x9406Cc6185a346906296840746125a0E44976454'),
            'arbitrum' => env('ARBITRUM_FACTORY_ADDRESS', '0x9406Cc6185a346906296840746125a0E44976454'),
        ],

        // Paymaster contract addresses per network
        'paymaster_addresses' => [
            'polygon'  => env('POLYGON_PAYMASTER_ADDRESS'),
            'base'     => env('BASE_PAYMASTER_ADDRESS'),
            'arbitrum' => env('ARBITRUM_PAYMASTER_ADDRESS'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pimlico Integration (v2.6.0)
    |--------------------------------------------------------------------------
    |
    | Configuration for Pimlico bundler service.
    |
    */

    'pimlico' => [
        'api_key' => env('PIMLICO_API_KEY'),
        // Optional override; empty = https://api.pimlico.io/v2/{chainId}/rpc
        // per network. The key is appended as ?apikey= by EthRpcClient.
        'bundler_url' => env('PIMLICO_BUNDLER_URL'),
        'chain_id'    => (int) env('PIMLICO_CHAIN_ID', 137),
        'timeout'     => (int) env('PIMLICO_TIMEOUT', 15),
        'retry_count' => (int) env('PIMLICO_RETRY_COUNT', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Alchemy fallback for wallet sends (v7.19.22)
    |--------------------------------------------------------------------------
    |
    | Alchemy's bundler and Gas Manager, tried when Pimlico cannot sponsor a
    | send (wallet.evm.userop_providers). The key must belong to the Alchemy
    | app that holds the Gas Manager policy, with Polygon, Base and Arbitrum
    | enabled. The policy's sponsorship expiry must not be longer than
    | sponsorship_valid_seconds: after that time a send that never reached the
    | network is reported as failed.
    |
    */

    'alchemy' => [
        'api_key'       => env('ALCHEMY_BUNDLER_API_KEY', env('ALCHEMY_API_KEY')),
        'gas_policy_id' => env('ALCHEMY_GAS_POLICY_ID'),
        // paymaster: Alchemy signs paymaster data (its Onchain Paymaster,
        // which mainnet teams get only after Alchemy's review). bundler:
        // Alchemy's bundler pays the gas of an operation with no paymaster
        // and zero fees, under a Gas Sponsorship policy (Bundler Sponsored
        // Operations).
        'sponsorship'               => env('ALCHEMY_GAS_SPONSORSHIP', 'paymaster'),
        'sponsorship_valid_seconds' => (int) env('ALCHEMY_GAS_SPONSORSHIP_VALID_SECONDS', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Balance Checking Configuration (v2.7.0)
    |--------------------------------------------------------------------------
    |
    | Configuration for ERC-20 balance checking via RPC providers.
    |
    */

    'balance_checking' => [
        // Provider: 'demo', 'alchemy', 'infura', 'custom'
        'provider' => env('BALANCE_PROVIDER', 'demo'),

        // Cache TTL in seconds (balances don't change fast — 120s is safe)
        'cache_ttl_seconds' => (int) env('BALANCE_CACHE_TTL', 120),

        // Alchemy configuration
        'alchemy_api_key' => env('ALCHEMY_API_KEY'),

        // Infura configuration
        'infura_project_id' => env('INFURA_PROJECT_ID'),

        // Custom RPC URLs per network
        'custom_rpc' => [
            'polygon'  => env('CUSTOM_RPC_POLYGON'),
            'base'     => env('CUSTOM_RPC_BASE'),
            'arbitrum' => env('CUSTOM_RPC_ARBITRUM'),
            'ethereum' => env('CUSTOM_RPC_ETHEREUM'),
        ],

        // Token contract addresses (can override defaults)
        'tokens' => [
            'USDC' => [
                'polygon'  => env('USDC_POLYGON', '0x3c499c542cEF5E3811e1192ce70d8cC03d5c3359'),
                'base'     => env('USDC_BASE', '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913'),
                'arbitrum' => env('USDC_ARBITRUM', '0xaf88d065e77c8cC2239327C5EDb3A432268e5831'),
                'ethereum' => env('USDC_ETHEREUM', '0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48'),
            ],
            'USDT' => [
                'polygon'  => env('USDT_POLYGON', '0xc2132D05D31c914a87C6611C10748AEb04B58e8F'),
                'ethereum' => env('USDT_ETHEREUM', '0xdAC17F958D2ee523a2206206994597C13D831ec7'),
                'arbitrum' => env('USDT_ARBITRUM', '0xFd086bC7CD5C481DCC9C85ebE478A1C0b69FCbb9'),
            ],
        ],

        // Demo mode balances (for testing)
        'demo_balances' => [
            // Example: '0x123...' => ['USDC' => '1000.000000', 'USDT' => '500.000000']
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Gas Sponsorship Configuration (v5.13.0)
    |--------------------------------------------------------------------------
    |
    | Free transaction sponsorship for new and referred users.
    |
    */

    'sponsorship' => [
        'enabled' => (bool) env('RELAYER_SPONSORSHIP_ENABLED', false),

        // Default number of free transactions for new users
        'default_free_tx' => (int) env('RELAYER_SPONSORSHIP_DEFAULT_FREE_TX', 5),

        // Default free period in days
        'default_free_period_days' => (int) env('RELAYER_SPONSORSHIP_PERIOD_DAYS', 30),
    ],
];
