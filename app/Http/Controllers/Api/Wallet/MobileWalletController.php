<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Wallet;

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\MobilePayment\Enums\PaymentIntentStatus;
use App\Domain\MobilePayment\Enums\PaymentNetwork;
use App\Domain\MobilePayment\Models\PaymentIntent;
use App\Domain\MobilePayment\Services\ActivityFeedService;
use App\Domain\MobilePayment\Services\TransactionDetailService;
use App\Domain\Pricing\Services\ClientCapabilities;
use App\Domain\Pricing\Services\TopUpFeeClaims;
use App\Domain\Pricing\Services\TopUpFeeForSend;
use App\Domain\Pricing\Services\TopUpFeeSwitch;
use App\Domain\Relayer\Contracts\WalletBalanceProviderInterface;
use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Services\SmartAccountService;
use App\Domain\Sepa\Services\SanctionsWalletGuard;
use App\Domain\Wallet\Constants\SolanaCacheKeys;
use App\Domain\Wallet\Constants\SolanaTokens;
use App\Domain\Wallet\Exceptions\AddressOwnershipUnavailableException;
use App\Domain\Wallet\Exceptions\AddressRegistrationRateLimitedException;
use App\Domain\Wallet\Exceptions\IdempotencyConflictException;
use App\Domain\Wallet\Exceptions\InvalidAddressException;
use App\Domain\Wallet\Exceptions\InvalidAmountException;
use App\Domain\Wallet\Exceptions\InvalidAssetException;
use App\Domain\Wallet\Exceptions\InvalidSendStateException;
use App\Domain\Wallet\Exceptions\InvalidSignatureException;
use App\Domain\Wallet\Exceptions\NetworkDisabledException;
use App\Domain\Wallet\Exceptions\NewReceiverLimitException;
use App\Domain\Wallet\Exceptions\NewReceiverNotSponsoredException;
use App\Domain\Wallet\Factories\BlockchainConnectorFactory;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Conversion\ConversionException;
use App\Domain\Wallet\Services\Conversion\PusdConversion;
use App\Domain\Wallet\Services\NativeTokenUsdPrices;
use App\Domain\Wallet\Services\PrivyAddressRegistrar;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Domain\Wallet\Services\Send\EvmUserOpSubmitter;
use App\Domain\Wallet\Services\Send\SolanaSendPreparer;
use App\Domain\Wallet\Services\Send\SolanaSendSubmitter;
use App\Domain\Wallet\Services\SponsorshipBudget;
use App\Domain\Wallet\Services\SponsorshipCostTracker;
use App\Http\Controllers\Controller;
use App\Support\SecretRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use Throwable;

class MobileWalletController extends Controller
{
    /** Upper bound on one submit: three bundler attempts of 15 seconds plus margin. */
    private const int SUBMIT_LOCK_SECONDS = 120;

    public function __construct(
        private readonly WalletBalanceProviderInterface $balanceService,
        private readonly SmartAccountService $smartAccountService,
        private readonly ActivityFeedService $activityFeedService,
        private readonly TransactionDetailService $transactionDetailService,
        private readonly PrivyAddressRegistrar $privyAddressRegistrar,
        private readonly SolanaSendPreparer $solanaSendPreparer,
        private readonly SolanaSendSubmitter $solanaSendSubmitter,
        private readonly EvmUserOpPreparer $evmUserOpPreparer,
        private readonly EvmUserOpSubmitter $evmUserOpSubmitter,
        private readonly SponsorshipCostTracker $sponsorshipCostTracker,
        private readonly NativeTokenUsdPrices $usdPrices,
    ) {
    }

    /**
     * Market prices already looked up in this request, by symbol, so a
     * token held on several networks asks the price service once.
     *
     * @var array<string, numeric-string|null>
     */
    private array $usdPriceMemo = [];

    /**
     * Get supported token list with network and decimals info.
     */
    #[OA\Get(
        path: '/api/v1/wallet/tokens',
        operationId: 'walletTokens',
        summary: 'Get supported token list',
        description: 'Returns the list of supported tokens with network availability and decimals info.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'Token list',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object', properties: [
        new OA\Property(property: 'symbol', type: 'string', example: 'USDC'),
        new OA\Property(property: 'name', type: 'string', example: 'USD Coin'),
        new OA\Property(property: 'decimals', type: 'integer', example: 6),
        new OA\Property(property: 'networks', type: 'array', example: ['polygon', 'base', 'arbitrum'], items: new OA\Items(type: 'string')),
        new OA\Property(property: 'icon', type: 'string', example: 'usdc'),
        ])),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function tokens(Request $request): JsonResponse
    {
        /** @var array<string, array{name: string, decimals: int, icon: string, networks: array<string, string>}> $registry */
        $registry = config('supported_tokens', []);
        $chainFilter = $request->query('chain_id');

        $tokens = [];
        foreach ($registry as $symbol => $meta) {
            $networks = $meta['networks'] ?? [];

            if ($chainFilter !== null) {
                $networks = array_filter(
                    $networks,
                    fn (string $network) => $network === $chainFilter,
                    ARRAY_FILTER_USE_KEY,
                );
                if (empty($networks)) {
                    continue;
                }
            }

            $tokens[] = [
                'symbol'    => $symbol,
                'name'      => $meta['name'],
                'decimals'  => $meta['decimals'],
                'networks'  => array_keys($networks),
                'icon'      => $meta['icon'],
                'addresses' => $networks,
            ];
        }

        return response()->json([
            'success' => true,
            'data'    => $tokens,
        ]);
    }

    /**
     * Get token balances across user's smart accounts and Solana wallet.
     */
    #[OA\Get(
        path: '/api/v1/wallet/balances',
        operationId: 'walletBalances',
        summary: 'Get token balances (EVM + Solana)',
        description: 'Returns token balances across all of the authenticated user\'s EVM smart accounts and Solana wallet (SPL tokens + native SOL).',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'Balances per token and network',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object', properties: [
        new OA\Property(property: 'token', type: 'string', example: 'USDC'),
        new OA\Property(property: 'network', type: 'string', example: 'polygon'),
        new OA\Property(property: 'address', type: 'string', example: '0x1234...abcd'),
        new OA\Property(property: 'balance', type: 'string', example: '1000.50'),
        new OA\Property(property: 'usd_value', type: 'number', format: 'float', example: 1000.50, description: 'USD equivalent of the balance'),
        new OA\Property(property: 'error', type: 'string', nullable: true, example: null, description: 'Present only if balance query failed'),
        ])),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function balances(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $accounts = $this->evmAccounts($user);

        $balances = [];
        $supportedTokens = ['USDC', 'USDT', 'WETH', 'WBTC'];

        foreach ($accounts as $account) {
            $networkStr = $account['network'];
            $network = SupportedNetwork::tryFrom($networkStr);
            if (! $network) {
                continue;
            }
            foreach ($supportedTokens as $token) {
                if (! $this->balanceService->isTokenSupported($token, $network)) {
                    continue;
                }
                try {
                    $balance = $this->balanceService->getBalance(
                        $account['address'],
                        $token,
                        $network,
                    );
                    $usdValue = $this->usdValue($token, $balance);
                    $balances[] = [
                        'token'             => $token,
                        'network'           => $networkStr,
                        'address'           => $account['address'],
                        'balance'           => $balance,
                        'balance_formatted' => $this->formatBalance($balance, $token),
                        'usd_value'         => $usdValue,
                        'change_24h'        => 0.0,
                    ];
                } catch (Throwable) {
                    $balances[] = [
                        'token'             => $token,
                        'network'           => $networkStr,
                        'address'           => $account['address'],
                        'balance'           => '0',
                        'balance_formatted' => '0.00',
                        'usd_value'         => 0.0,
                        'change_24h'        => 0.0,
                        'error'             => 'Balance query failed',
                    ];
                }
            }
        }

        // Query Solana token balances
        $solanaAddress = BlockchainAddress::where('user_uuid', $user->uuid)
            ->where('chain', 'solana')
            ->where('is_active', true)
            ->first();

        if ($solanaAddress) {
            $solanaBalances = $this->fetchSolanaBalances($solanaAddress);
            foreach ($solanaBalances as $bal) {
                $balances[] = array_merge($bal, [
                    'address'           => $solanaAddress->address,
                    'balance_formatted' => $bal['balance'],
                    'change_24h'        => 0.0,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data'    => $balances,
        ]);
    }

    /**
     * Get aggregated wallet state (balances + addresses + sync info).
     */
    #[OA\Get(
        path: '/api/v1/wallet/state',
        operationId: 'walletState',
        summary: 'Get aggregated wallet state',
        description: 'Returns aggregated wallet state including addresses, balances, supported networks and sync information.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'Aggregated wallet state',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'addresses', type: 'array', items: new OA\Items(type: 'object', properties: [
        new OA\Property(property: 'address', type: 'string', example: '0x1234...abcd'),
        new OA\Property(property: 'network', type: 'string', example: 'polygon'),
        new OA\Property(property: 'deployed', type: 'boolean', example: true),
        ])),
        new OA\Property(property: 'balances', type: 'array', items: new OA\Items(type: 'object', properties: [
        new OA\Property(property: 'token', type: 'string', example: 'USDC'),
        new OA\Property(property: 'network', type: 'string', example: 'polygon'),
        new OA\Property(property: 'balance', type: 'string', example: '1000.50'),
        new OA\Property(property: 'usd_value', type: 'number', format: 'float', example: 1000.50),
        ])),
        new OA\Property(property: 'total_usd_value', type: 'number', format: 'float', example: 2500.75),
        new OA\Property(property: 'shielded_balance', type: 'number', format: 'float', example: 0.0),
        new OA\Property(property: 'networks', type: 'array', example: ['polygon', 'ethereum', 'arbitrum'], items: new OA\Items(type: 'string')),
        new OA\Property(property: 'synced_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'account_count', type: 'integer', example: 2),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function state(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $accounts = $this->evmAccounts($user);

        $addresses = [];
        $balances = [];
        $totalUsdValue = 0.0;
        $supportedTokens = ['USDC', 'USDT', 'WETH', 'WBTC'];

        foreach ($accounts as $account) {
            $networkStr = $account['network'];
            $addresses[] = $account;

            $network = SupportedNetwork::tryFrom($networkStr);
            if (! $network) {
                continue;
            }

            foreach ($supportedTokens as $token) {
                if (! $this->balanceService->isTokenSupported($token, $network)) {
                    continue;
                }
                try {
                    $balance = $this->balanceService->getBalance(
                        $account['address'],
                        $token,
                        $network,
                    );
                    $usdValue = $this->usdValue($token, $balance);
                    $totalUsdValue += $usdValue;
                    $balances[] = [
                        'token'     => $token,
                        'network'   => $networkStr,
                        'balance'   => $balance,
                        'usd_value' => $usdValue,
                    ];
                } catch (Throwable) {
                    $balances[] = [
                        'token'     => $token,
                        'network'   => $networkStr,
                        'balance'   => '0',
                        'usd_value' => 0.0,
                    ];
                }
            }
        }

        // Query Solana address and balances
        $solanaAddress = BlockchainAddress::where('user_uuid', $user->uuid)
            ->where('chain', 'solana')
            ->where('is_active', true)
            ->first();

        if ($solanaAddress) {
            $addresses[] = ['address' => $solanaAddress->address, 'network' => 'solana', 'deployed' => true];
            $solanaBalances = $this->fetchSolanaBalances($solanaAddress);
            foreach ($solanaBalances as $bal) {
                $totalUsdValue += $bal['usd_value'];
                $balances[] = $bal;
            }
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'addresses'        => $addresses,
                'balances'         => $balances,
                'total_usd_value'  => $totalUsdValue,
                'shielded_balance' => 0.0,
                'networks'         => $this->smartAccountService->getSupportedNetworks(),
                'synced_at'        => now()->toIso8601String(),
                'account_count'    => count($accounts),
            ],
        ]);
    }

    /**
     * EVM accounts to show balances for: the user's smart_accounts rows plus
     * the Privy smart-account rows in blockchain_addresses. Privy registration
     * (PrivyAddressRegistrar) writes only blockchain_addresses, so without the
     * second source an email-code account showed no EVM balance at all. An
     * address present in both is listed once.
     *
     * @return list<array{address: string, network: string, deployed: bool}>
     */
    private function evmAccounts(\App\Models\User $user): array
    {
        $accounts = [];
        $seen = [];

        foreach ($this->smartAccountService->getUserAccounts($user) as $account) {
            $network = (string) ($account->network ?? 'polygon');
            $address = (string) $account->account_address;
            $key = $network . ':' . strtolower($address);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $accounts[] = [
                'address'  => $address,
                'network'  => $network,
                'deployed' => (bool) ($account->is_deployed ?? false),
            ];
        }

        $privyRows = BlockchainAddress::where('user_uuid', $user->uuid)
            ->where('is_active', true)
            ->whereIn('chain', array_map(
                static fn (SupportedNetwork $network): string => $network->value,
                SupportedNetwork::cases(),
            ))
            ->orderBy('chain')
            ->get();

        foreach ($privyRows as $row) {
            $metadata = is_array($row->metadata) ? $row->metadata : [];
            if (($metadata['wallet_kind'] ?? null) !== 'privy_smart_account') {
                continue;
            }
            $key = $row->chain . ':' . strtolower($row->address);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $accounts[] = [
                'address' => $row->address,
                'network' => $row->chain,
                // Privy-managed; deployed at the first send (same as addresses()).
                'deployed' => true,
            ];
        }

        return $accounts;
    }

    /**
     * List user's addresses per network.
     */
    #[OA\Get(
        path: '/api/v1/wallet/addresses',
        operationId: 'walletAddresses',
        summary: 'List user\'s addresses per network',
        description: 'Returns all smart account addresses for the authenticated user across supported networks.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'User addresses',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object', properties: [
        new OA\Property(property: 'address', type: 'string', example: '0x1234...abcd'),
        new OA\Property(property: 'network', type: 'string', example: 'polygon'),
        new OA\Property(property: 'deployed', type: 'boolean', example: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
        ])),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function addresses(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $records = BlockchainAddress::where('user_uuid', $user->uuid)
            ->where('is_active', true)
            ->orderBy('chain')
            ->get();

        $addresses = $records->map(function (BlockchainAddress $record): array {
            return [
                'address'    => $record->address,
                'network'    => $record->chain,
                'type'       => $record->chain === 'solana' ? 'keypair' : 'smart_account',
                'deployed'   => true, // Privy-managed; deployment is handled at first-tx time
                'created_at' => $record->created_at?->toIso8601String(),
            ];
        })->values()->all();

        return response()->json([
            'success' => true,
            'data'    => $addresses,
        ]);
    }

    /**
     * Register Privy-derived addresses for the authenticated user.
     *
     * Mobile sends its Privy embedded EVM signer and Solana ed25519 key; the
     * EVM money lives in the smart account the signer owns, so the
     * backend can index balances, fire Helius webhook sync, etc. The backend
     * stores public addresses only — keys never leave the device.
     */
    #[OA\Post(
        path: '/api/v1/wallet/addresses',
        operationId: 'walletRegisterAddresses',
        summary: 'Register Privy-derived addresses',
        description: 'Takes the user\'s Privy embedded EVM signer and Solana ed25519 public key. The server stores the SimpleAccount v0.6 smart account that the signer owns as the EVM address to receive and send on all 4 EVM chains (the same address on each), and keeps the signer as its inactive owner. The response lists the smart account per EVM chain and the Solana address. Idempotent: re-posting the same payload changes nothing.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['evm', 'solana'], properties: [
        new OA\Property(property: 'evm', type: 'object', required: ['address'], properties: [
        new OA\Property(property: 'address', type: 'string', example: '0x742d35Cc6634C0532925a3b844Bc454e4438f44e'),
        new OA\Property(property: 'ownerPasskeyCredentialId', type: 'string', nullable: true, example: 'cred_abc123'),
        ]),
        new OA\Property(property: 'solana', type: 'object', required: ['address'], properties: [
        new OA\Property(property: 'address', type: 'string', example: 'EfkncjQTojTB6m9DqoyBqizLLwZgLu1uwg3Y3FqE6f7Z'),
        ]),
        ]))
    )]
    #[OA\Response(response: 201, description: 'Addresses registered')]
    #[OA\Response(response: 422, description: 'Invalid address, or the address cannot be registered to this account (INVALID_ADDRESS; one generic message for reserved, unowned, over-cap or already-claimed addresses)')]
    #[OA\Response(response: 429, description: 'Too many new-address registrations (ADDRESS_REGISTRATION_RATE_LIMITED); re-posting owned addresses is never limited')]
    #[OA\Response(response: 503, description: 'Wallet ownership could not be verified while verification is enforced (ADDRESS_VERIFICATION_UNAVAILABLE)')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    public function registerAddresses(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'evm.address'                  => ['required', 'string', 'regex:/^0x[a-fA-F0-9]{40}$/'],
            'evm.ownerPasskeyCredentialId' => ['nullable', 'string', 'max:512'],
            'solana.address'               => ['required', 'string', 'min:32', 'max:44'],
        ]);

        try {
            $records = $this->privyAddressRegistrar->register(
                user: $user,
                evm: [
                    'address'                     => (string) $validated['evm']['address'],
                    'owner_passkey_credential_id' => $validated['evm']['ownerPasskeyCredentialId'] ?? null,
                ],
                solana: ['address' => (string) $validated['solana']['address']],
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_ADDRESS', 'message' => $e->getMessage()],
            ], 422);
        } catch (AddressRegistrationRateLimitedException $e) {
            return response()->json([
                'success'     => false,
                'error'       => ['code' => 'ADDRESS_REGISTRATION_RATE_LIMITED', 'message' => $e->getMessage()],
                'retry_after' => $e->retryAfterSeconds,
            ], 429)->header('Retry-After', (string) $e->retryAfterSeconds);
        } catch (AddressOwnershipUnavailableException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'ADDRESS_VERIFICATION_UNAVAILABLE', 'message' => $e->getMessage()],
            ], 503);
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'addresses' => collect($records)->map(fn (BlockchainAddress $r): array => [
                    'address' => $r->address,
                    'network' => $r->chain,
                ])->values()->all(),
            ],
        ], 201);
    }

    /**
     * Cursor-based transaction list from activity feed.
     */
    #[OA\Get(
        path: '/api/v1/wallet/transactions',
        operationId: 'walletTransactions',
        summary: 'List transactions with cursor-based pagination',
        description: 'Returns a paginated list of transactions from the user\'s activity feed using cursor-based pagination.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'cursor', in: 'query', required: false, description: 'Pagination cursor for the next page', schema: new OA\Schema(type: 'string')),
        new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Number of items per page (max 100, default 20)', schema: new OA\Schema(type: 'integer', default: 20, maximum: 100)),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Transaction feed',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', description: 'Activity feed with items and pagination cursor'),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function transactions(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $feed = $this->activityFeedService->getFeed(
            userId: $user->id,
            cursor: $request->query('cursor'),
            limit: min((int) $request->query('limit', '20'), 100),
        );

        return response()->json([
            'success' => true,
            'data'    => $feed,
        ]);
    }

    /**
     * Get transaction detail.
     */
    #[OA\Get(
        path: '/api/v1/wallet/transactions/{id}',
        operationId: 'walletTransactionDetail',
        summary: 'Get transaction detail',
        description: 'Returns detailed information for a specific transaction by ID.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Transaction identifier', schema: new OA\Schema(type: 'string')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Transaction detail',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', description: 'Transaction detail object'),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Transaction not found',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'error', type: 'object', properties: [
        new OA\Property(property: 'code', type: 'string', example: 'TRANSACTION_NOT_FOUND'),
        new OA\Property(property: 'message', type: 'string', example: 'Transaction not found.'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function transactionDetail(string $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $detail = $this->transactionDetailService->getDetails($id, $user->id);

        if (! $detail) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'TRANSACTION_NOT_FOUND',
                    'message' => 'Transaction not found.',
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $detail,
        ]);
    }

    /**
     * Get live status for a wallet send by its intent id (`pi_send_…`).
     *
     * Lets mobile poll a send through to a terminal state from the
     * send-confirmation screen: `submit` returns immediately, so this is how
     * the UI learns the final outcome (confirmed vs failed) and the on-chain
     * tx hash / explorer link once available.
     */
    #[OA\Get(
        path: '/api/v1/wallet/transactions/by-intent/{intentId}',
        operationId: 'walletTransactionByIntent',
        summary: 'Get wallet send status by intent id',
        description: 'Returns the live status of a wallet send identified by its prepare/submit intent id.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'intentId', in: 'path', required: true, description: 'Send intent id (pi_send_…)', schema: new OA\Schema(type: 'string')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Wallet send status',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', description: 'Wallet send status object'),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Intent not found'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function transactionByIntent(string $intentId, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'UNAUTHORIZED', 'message' => 'Not authenticated.'],
            ], 401);
        }

        $record = WalletSendRecord::query()
            ->where('user_id', $user->id)
            ->where('public_id', $intentId)
            ->first();

        if (! $record instanceof WalletSendRecord) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INTENT_NOT_FOUND', 'message' => 'No send matches this id.'],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $record->toIntentStatusResponse(),
        ]);
    }

    /**
     * Step 1 of a non-custodial send: build the unsigned payload for the
     * device to sign.
     *
     * Mobile must read `Idempotency-Key` from a previous attempt to replay.
     * Same key + same body → same `intentId` + same payload-to-sign.
     * Same key + different body → 409 IDEMPOTENCY_CONFLICT.
     */
    #[OA\Post(
        path: '/api/v1/wallet/transactions/prepare',
        operationId: 'walletTransactionPrepare',
        summary: 'Prepare an unsigned send payload',
        description: 'Builds the unsigned Solana legacy-tx message bytes (ed25519) or ERC-4337 v0.6 UserOp hash (with Pimlico paymaster sponsorship) for the device to sign via Privy. Persists a `pending` wallet_send_record. Mobile signs and POSTs the signature to /transactions/submit.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['to', 'token', 'amount', 'network', 'quote_id'], properties: [
        new OA\Property(property: 'to', type: 'string', example: '0x1234...abcd or base58 Solana pubkey'),
        new OA\Property(property: 'token', type: 'string', enum: ['USDC', 'USDT'], example: 'USDC'),
        new OA\Property(property: 'amount', type: 'string', example: '1.50', description: 'Decimal major units. Send "1" or "1.5"; not "1000000".'),
        new OA\Property(property: 'network', type: 'string', example: 'SOLANA', description: 'SOLANA | TRON | polygon | base | arbitrum | ethereum (case-sensitive — must match the exact PaymentNetwork enum value, same as the value returned in quote response)'),
        new OA\Property(property: 'quote_id', type: 'string', example: 'q_abc123', description: 'Canonical snake_case. The legacy camelCase `quoteId` is also accepted.'),
        ]))
    )]
    #[OA\Response(response: 201, description: 'Unsigned payload ready')]
    #[OA\Response(response: 409, description: 'Idempotency conflict')]
    #[OA\Response(response: 429, description: 'Daily send limit reached (SEND_DAILY_LIMIT_REACHED), sends paused platform-wide (SEND_TEMPORARILY_UNAVAILABLE), or the daily allowance for opening Solana receiver token accounts is used up (NEW_RECEIVER_LIMIT_REACHED)')]
    #[OA\Response(response: 422, description: 'Validation / address / asset / amount / network error, SEND_NOT_AVAILABLE when sends are not available on this account right now, or RECIPIENT_NOT_AVAILABLE when sends to this address are not available')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    public function prepareTransaction(Request $request, TopUpFeeForSend $topUpFees, TopUpFeeSwitch $feeSwitch, SanctionsWalletGuard $sanctions): JsonResponse
    {
        // Canonical field name is snake_case (`quote_id`) to match the rest of
        // the API. camelCase (`quoteId`) is still accepted for compatibility
        // with older mobile builds — see /transactions/submit.
        $request->merge([
            'quote_id' => $request->input('quote_id', $request->input('quoteId')),
        ]);

        $validated = $request->validate([
            'to'       => ['required', 'string', 'min:26', 'max:128'],
            'token'    => ['required', 'string', 'in:USDC,USDT'],
            'amount'   => ['required', 'string'],
            'network'  => ['required', 'string', Rule::enum(PaymentNetwork::class)],
            'quote_id' => ['required', 'string', 'max:64'],
        ]);

        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['success' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'Not authenticated.']], 401);
        }

        $idempotencyKey = $request->header('Idempotency-Key');
        $idempotencyKey = is_string($idempotencyKey) ? $idempotencyKey : null;

        $networkKey = strtolower((string) $validated['network']);
        $assetSymbol = strtoupper((string) $validated['token']);
        $recipient = (string) $validated['to'];
        $amount = (string) $validated['amount'];
        $quoteId = (string) $validated['quote_id'];

        // We pay the fee of every send, so a send by or to a customer whose
        // sanctions screening holds them is refused before anything is
        // reserved (owner decision 2026-12-19).
        $refused = $this->sanctionsRefusal($sanctions, $user, $networkKey, $recipient, $assetSymbol, $amount);
        if ($refused !== null) {
            return $refused;
        }

        // Every send is sponsored, so dust (address poisoning, or wasting the
        // sponsor's fees) is refused before anything is reserved. A malformed
        // amount is left to the preparer, which names the problem.
        $minAmount = $this->minSendAmount();
        $plainAmount = trim($amount);
        if (preg_match('/^\d+(\.\d+)?$/', $plainAmount) === 1 && is_numeric($plainAmount) && bccomp($plainAmount, $minAmount, 8) < 0) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'SEND_AMOUNT_TOO_SMALL',
                    'message' => "The smallest amount you can send is {$minAmount} {$assetSymbol}.",
                    'meta'    => ['min_amount' => $minAmount],
                ],
            ], 422);
        }

        // Reject sends on EVM networks not enabled for outbound dispatch
        // (e.g. Ethereum L1 — uncapped, volatile gas that we sponsor).
        if ($networkKey !== 'solana' && ! $this->isEvmSendNetworkEnabled($networkKey)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'NETWORK_DISABLED',
                    'message' => "Sends on '{$networkKey}' are not currently available. Use Base, Arbitrum or Polygon.",
                ],
            ], 422);
        }

        // Zelta's fee on a card top-up (pricing phase 2), as stored on the
        // top-up when it started. A build that cannot show the fee, or a
        // removed fee wallet, refuses the send rather than dropping the fee.
        $zeltaFee = null;
        if ($networkKey !== 'solana') {
            $topup = $topUpFees->forRecipient($user, $networkKey, $assetSymbol, $recipient, $amount);
            if ($topup !== null) {
                if (! ClientCapabilities::fromRequest($request)->has(ClientCapabilities::TOPUP_FEE_V1)) {
                    return response()->json(['success' => false, 'error' => ['code' => 'TOPUP_FEE_UNSUPPORTED_CLIENT', 'message' => 'Please update the app to top up the card.']], 422);
                }
                if ($feeSwitch->feeWallet() === null) {
                    return response()->json(['success' => false, 'error' => ['code' => 'FEE_WALLET_UNAVAILABLE', 'message' => 'Card top-ups are not available right now. Please try again later.']], 503);
                }
                $zeltaFee = [
                    'wallet'           => (string) $topup->zelta_fee_wallet,
                    'cents'            => (int) $topup->zelta_fee_cents,
                    'card_price_cents' => (int) $topup->zelta_card_price_cents,
                    'card_topup_id'    => (string) $topup->id,
                ];
            }
        }

        // Anti-abuse guardrail: bound per-user and global sponsored-send volume.
        // Prepare reserves one unit of the caller's own daily allowance (given
        // back below when the prepare fails or replays an existing intent);
        // the shared global unit is only taken at submit.
        $budget = new SponsorshipBudget($this->sponsorshipCostTracker);
        $rateLimited = $this->enforceSendRateLimit($user, $budget);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        $sender = $this->resolveSenderAddress($user, $networkKey);
        if ($sender === null) {
            $budget->releaseUser();

            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NO_SENDER_ADDRESS', 'message' => 'No registered address for this network. POST /api/v1/wallet/addresses first.'],
            ], 422);
        }

        try {
            if ($networkKey === 'solana') {
                $result = $this->solanaSendPreparer->prepare(
                    user: $user,
                    senderAddressBase58: $sender,
                    recipientAddressBase58: $recipient,
                    assetSymbol: $assetSymbol,
                    amountMajor: $amount,
                    idempotencyKey: $idempotencyKey,
                    quoteId: $quoteId,
                );
            } else {
                $result = $this->evmUserOpPreparer->prepare(
                    user: $user,
                    senderSmartAccountAddress: $sender,
                    recipientAddress: $recipient,
                    assetSymbol: $assetSymbol,
                    networkKey: $networkKey,
                    amountMajor: $amount,
                    idempotencyKey: $idempotencyKey,
                    quoteId: $quoteId,
                    zeltaFee: $zeltaFee,
                );
            }
        } catch (IdempotencyConflictException $e) {
            $budget->releaseUser();

            return response()->json([
                'success' => false,
                'error'   => ['code' => 'IDEMPOTENCY_CONFLICT', 'message' => $e->getMessage()],
            ], 409);
        } catch (NetworkDisabledException | InvalidAssetException | InvalidAddressException | InvalidAmountException $e) {
            $budget->releaseUser();

            return response()->json([
                'success' => false,
                'error'   => ['code' => $this->errorCodeFor($e), 'message' => $e->getMessage()],
            ], 422);
        } catch (NewReceiverNotSponsoredException $e) {
            $budget->releaseUser();

            return response()->json([
                'success' => false,
                'error'   => array_filter([
                    'code'    => $e->errorCode,
                    'message' => $e->getMessage(),
                    'meta'    => $e->minAmount !== null ? ['min_amount' => $e->minAmount] : null,
                ], fn ($value): bool => $value !== null),
            ], 422);
        } catch (NewReceiverLimitException $e) {
            $budget->releaseUser();

            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NEW_RECEIVER_LIMIT_REACHED', 'message' => $e->getMessage()],
            ], 429);
        } catch (Throwable $e) {
            $budget->releaseUser();
            Log::warning('wallet.prepare failed', ['exception' => $e::class, 'message' => SecretRedactor::message($e)]);

            return response()->json([
                'success' => false,
                'error'   => ['code' => 'PREPARE_FAILED', 'message' => 'Could not prepare the transaction.'],
            ], 422);
        }

        // An idempotent replay returns the intent the original prepare already
        // paid for; a record that failed at prepare (e.g. paymaster refusal)
        // will never be sent. Neither keeps the reserved unit.
        if (! $result['record']->wasRecentlyCreated || $result['record']->status === WalletSendRecord::STATUS_FAILED) {
            $budget->releaseUser();
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'intentId' => $result['record']->public_id,
                'payload'  => $result['payload'],
                'record'   => $result['record']->toApiResponse(),
            ],
        ], 201);
    }

    /**
     * Tokens the user holds that the app does not handle and can convert:
     * Polymarket USD (pUSD) on Polygon, on the smart account or its signer.
     */
    #[OA\Get(
        path: '/api/v1/wallet/conversions',
        operationId: 'walletConversions',
        summary: 'List token conversions',
        description: 'Polymarket USD (pUSD) on Polygon that can be converted to USDC. holder is wallet (the smart account) or signer (the key that owns it). For signer, sign permit.typed_data with EIP-712 and pass it to prepare. Amounts are decimal strings with 6 decimals. Empty when there is nothing to convert.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
    )]
    #[OA\Response(response: 200, description: '{success, data: {items: [{id, network, asset, asset_name, amount, receive_asset, estimated_receive, holder, permit}]}}')]
    public function conversions(Request $request, PusdConversion $conversions): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        try {
            $items = $conversions->items($user);
        } catch (Throwable $e) {
            Log::warning('wallet.conversions failed', ['message' => SecretRedactor::message($e)]);

            return response()->json(['success' => false, 'error' => ['code' => 'CONVERSIONS_UNAVAILABLE', 'message' => 'Conversions cannot be read right now.']], 503);
        }

        return response()->json(['success' => true, 'data' => ['items' => $items]]);
    }

    /**
     * Prepare a conversion as a sponsored UserOperation. The device signs the
     * hash and submits it with POST /wallet/transactions/submit.
     */
    #[OA\Post(
        path: '/api/v1/wallet/conversions/prepare',
        operationId: 'walletConversionPrepare',
        summary: 'Prepare a token conversion',
        description: 'Body: conversion_id, amount (optional, the amount shown in the list; a different balance answers 409 CONVERSION_CHANGED), and for holder signer permit_signature and permit_deadline from the signed permit. Needs an Idempotency-Key header. Answers like /wallet/transactions/prepare, with estimated_receive and min_receive. The conversion refuses a price more than 1% below par (CONVERSION_PRICE_TOO_LOW).',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
    )]
    #[OA\Response(response: 201, description: '{success, data: {intentId, payload, record, estimated_receive, min_receive}}')]
    #[OA\Response(response: 409, description: 'CONVERSION_CHANGED or IDEMPOTENCY_CONFLICT')]
    #[OA\Response(response: 422, description: 'CONVERSION_PRICE_TOO_LOW, INVALID_PERMIT, PREPARE_FAILED or SEND_NOT_AVAILABLE')]
    public function prepareConversion(Request $request, PusdConversion $conversions, SanctionsWalletGuard $sanctions): JsonResponse
    {
        $validated = $request->validate([
            'conversion_id'    => ['required', 'string', 'max:64'],
            'amount'           => ['nullable', 'string', 'max:40'],
            'permit_signature' => ['nullable', 'string', 'max:200'],
            'permit_deadline'  => ['nullable', 'string', 'max:20'],
        ]);

        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // A conversion is a sponsored operation too.
        if ($sanctions->senderHeld($user)) {
            return $this->senderNotAvailable();
        }

        $budget = new SponsorshipBudget($this->sponsorshipCostTracker);
        $rateLimited = $this->enforceSendRateLimit($user, $budget);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        $idempotencyKey = $request->header('Idempotency-Key');

        try {
            $result = $conversions->prepare(
                $user,
                (string) $validated['conversion_id'],
                isset($validated['amount']) ? (string) $validated['amount'] : null,
                isset($validated['permit_signature']) ? (string) $validated['permit_signature'] : null,
                isset($validated['permit_deadline']) ? (string) $validated['permit_deadline'] : null,
                is_string($idempotencyKey) ? $idempotencyKey : null,
            );
        } catch (ConversionException $e) {
            $budget->releaseUser();

            return response()->json(['success' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->status);
        } catch (IdempotencyConflictException $e) {
            $budget->releaseUser();

            return response()->json(['success' => false, 'error' => ['code' => 'IDEMPOTENCY_CONFLICT', 'message' => $e->getMessage()]], 409);
        } catch (Throwable $e) {
            $budget->releaseUser();
            Log::warning('wallet.conversion prepare failed', ['exception' => $e::class, 'message' => SecretRedactor::message($e)]);

            return response()->json(['success' => false, 'error' => ['code' => 'PREPARE_FAILED', 'message' => 'Could not prepare the conversion.']], 422);
        }

        if (! $result['record']->wasRecentlyCreated || $result['record']->status === WalletSendRecord::STATUS_FAILED) {
            $budget->releaseUser();
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'intentId'          => $result['record']->public_id,
                'payload'           => $result['payload'],
                'record'            => $result['record']->toApiResponse(),
                'estimated_receive' => $result['estimated_receive'],
                'min_receive'       => $result['min_receive'],
            ],
        ], 201);
    }

    /**
     * Step 2 of a non-custodial send: attach the device-produced signature
     * and broadcast.
     */
    #[OA\Post(
        path: '/api/v1/wallet/transactions/submit',
        operationId: 'walletTransactionSubmit',
        summary: 'Submit a signed payload',
        description: 'Attaches a Privy-produced signature (ed25519 for Solana, smart-wallet signature blob for EVM) to the matching prepared record and broadcasts via Helius / Pimlico.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['intent_id', 'signature'], properties: [
        new OA\Property(property: 'intent_id', type: 'string', example: 'pi_send_abc123', description: 'Canonical snake_case. The legacy camelCase `intentId` is also accepted.'),
        new OA\Property(property: 'signature', type: 'string', example: '0x... or base64 ed25519', description: 'For Solana: 64-byte ed25519 signature, base64-encoded. For EVM: 0x-prefixed hex signature blob from Privy smart wallet.'),
        ]))
    )]
    #[OA\Response(response: 200, description: 'Submitted (or already submitted)')]
    #[OA\Response(response: 404, description: 'Intent not found for this user')]
    #[OA\Response(response: 409, description: 'Another submit for this intent is still running (SUBMIT_IN_PROGRESS); poll the intent instead')]
    #[OA\Response(response: 422, description: 'Bad signature / state, or SEND_NOT_AVAILABLE / RECIPIENT_NOT_AVAILABLE (the send is marked failed and not broadcast)')]
    #[OA\Response(response: 429, description: 'Platform-wide daily sponsorship ceiling reached (SEND_TEMPORARILY_UNAVAILABLE); the intent stays pending')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    public function submitTransaction(Request $request): JsonResponse
    {
        // Canonical field name is snake_case (`intent_id`). camelCase
        // (`intentId`) is still accepted for compatibility with older builds.
        $request->merge([
            'intent_id' => $request->input('intent_id', $request->input('intentId')),
        ]);

        $validated = $request->validate([
            'intent_id' => ['required', 'string', 'max:64'],
            'signature' => ['required', 'string', 'min:1', 'max:8192'],
        ]);

        $user = $request->user();
        if (! $user instanceof \App\Models\User) {
            return response()->json(['success' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'Not authenticated.']], 401);
        }

        $record = WalletSendRecord::query()
            ->where('user_id', $user->id)
            ->where('public_id', (string) $validated['intent_id'])
            ->first();

        if (! $record instanceof WalletSendRecord) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INTENT_NOT_FOUND', 'message' => 'No prepared intent matches this id.'],
            ], 404);
        }

        // One submit per intent at a time. A second submit racing the first
        // (an app retry while the first still waits on the network) would
        // broadcast the same transaction again, be told it is already known,
        // and record the send as failed while the first one lands.
        $lock = Cache::lock('wallet:send:submit:' . $record->id, self::SUBMIT_LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'SUBMIT_IN_PROGRESS', 'message' => 'This transfer is already being submitted.'],
            ], 409);
        }

        try {
            // Another submit may have finished between the lookup and the lock.
            $record->refresh();

            return $this->submitUnderLock($record, (string) $validated['signature'], $user);
        } finally {
            $lock->release();
        }
    }

    /**
     * Broadcast a prepared send. Runs while the caller holds the intent's
     * submit lock.
     */
    private function submitUnderLock(WalletSendRecord $record, string $signature, \App\Models\User $user): JsonResponse
    {
        // The screening may have changed since prepare: check again before
        // the platform pays for the broadcast. A refused send never goes out.
        if ($record->status === WalletSendRecord::STATUS_PENDING) {
            $refused = $this->sanctionsRefusal(app(SanctionsWalletGuard::class), $user, (string) $record->network, (string) $record->recipient_address, (string) $record->asset, (string) $record->amount);
            if ($refused !== null) {
                $error = $refused->getData(true)['error'] ?? [];
                $record->forceFill([
                    'status'        => WalletSendRecord::STATUS_FAILED,
                    'error_code'    => is_array($error) ? (string) ($error['code'] ?? '') : '',
                    'error_message' => is_array($error) ? (string) ($error['message'] ?? '') : '',
                    'failed_at'     => now(),
                ])->save();

                return $refused;
            }
        }

        // The shared global sponsorship unit is taken here, right before the
        // platform broadcasts (and pays for) the send — not at prepare, where
        // abandoned intents from throwaway accounts could drain it for
        // everyone. Re-submits of an already-processed intent take nothing.
        $budget = new SponsorshipBudget($this->sponsorshipCostTracker);
        $tookGlobalUnit = false;

        // Only one send may carry Zelta's fee for a card top-up: a second one
        // (a retry with a new key, a repeated tap) is refused before it is
        // broadcast, so the fee and the card price are never paid twice.
        if ($record->status === WalletSendRecord::STATUS_PENDING && ! app(TopUpFeeClaims::class)->claim($record)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'TOPUP_FEE_ALREADY_SENT',
                    'message' => 'This card top-up is already on its way. Please wait for it to finish.',
                ],
            ], 409);
        }

        if ($record->status === WalletSendRecord::STATUS_PENDING) {
            if ($budget->consumeGlobal('wallet.send') !== null) {
                app(TopUpFeeClaims::class)->release($record);

                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'SEND_TEMPORARILY_UNAVAILABLE',
                        'message' => 'Sends are temporarily paused. Please try again later.',
                    ],
                ], 429);
            }

            $tookGlobalUnit = true;
        }

        try {
            if ($record->network === 'solana') {
                $record = $this->solanaSendSubmitter->submit($record, $signature);
            } else {
                $record = $this->evmUserOpSubmitter->submit($record, $signature);
            }
        } catch (NewReceiverLimitException $e) {
            if ($tookGlobalUnit) {
                $budget->releaseGlobal();
            }
            app(TopUpFeeClaims::class)->release($record);

            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NEW_RECEIVER_LIMIT_REACHED', 'message' => $e->getMessage()],
            ], 429);
        } catch (InvalidSignatureException | InvalidSendStateException $e) {
            if ($tookGlobalUnit) {
                $budget->releaseGlobal();
            }
            if ($record->status === WalletSendRecord::STATUS_PENDING) {
                app(TopUpFeeClaims::class)->release($record);
            }

            return response()->json([
                'success' => false,
                'error'   => ['code' => $this->errorCodeFor($e), 'message' => $e->getMessage()],
            ], 422);
        } catch (Throwable $e) {
            if ($tookGlobalUnit) {
                $budget->releaseGlobal();
            }
            Log::warning('wallet.submit failed', ['exception' => $e::class, 'message' => SecretRedactor::message($e)]);

            return response()->json([
                'success' => false,
                'error'   => ['code' => 'SUBMIT_FAILED', 'message' => 'Could not submit the transaction.'],
            ], 422);
        }

        // Broadcast refused (bundler / RPC rejected it): nothing was spent.
        if ($tookGlobalUnit && $record->status === WalletSendRecord::STATUS_FAILED) {
            $budget->releaseGlobal();
        }
        if ($record->status === WalletSendRecord::STATUS_FAILED) {
            app(TopUpFeeClaims::class)->release($record);
        }

        return response()->json([
            'success' => true,
            'data'    => $record->toApiResponse(),
        ]);
    }

    /**
     * Whether an EVM network is enabled for outbound sends. Solana is handled
     * separately and is not subject to this list.
     */
    private function isEvmSendNetworkEnabled(string $networkKey): bool
    {
        /** @var array<int, string> $enabled */
        $enabled = (array) config('wallet.evm.enabled_networks', []);
        $enabled = array_map('strtolower', array_map('strval', $enabled));

        return in_array($networkKey, $enabled, true);
    }

    /**
     * @return numeric-string
     */
    private function minSendAmount(): string
    {
        $configured = trim((string) config('wallet.send.min_amount', '0.01'));

        return preg_match('/^\d+(\.\d+)?$/', $configured) === 1 && is_numeric($configured) ? $configured : '0.01';
    }

    /**
     * Anti-abuse guardrail for gas-sponsored sends. Caps per-user and global
     * send volume per UTC day so a scripted account — or a viral spike —
     * cannot run up an unbounded paymaster bill. The counters (and the
     * optional USD budget) are the shared {@see SponsorshipBudget}, which
     * generic relayer sponsorship draws on as well. Prepare reserves a unit
     * of the caller's per-user count and checks the global count read-only;
     * the global unit itself is taken at submit.
     *
     * Returns a 429 response when a limit is hit, or null to proceed.
     */
    private function enforceSendRateLimit(\App\Models\User $user, SponsorshipBudget $budget): ?JsonResponse
    {
        $denied = $budget->reserveUser($user->id, 'wallet.send');

        if ($denied === null) {
            return null;
        }

        if ($denied === SponsorshipBudget::DENIED_USER_LIMIT) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'SEND_DAILY_LIMIT_REACHED',
                    'message' => "You've reached today's send limit. It resets at 00:00 UTC.",
                ],
            ], 429);
        }

        return response()->json([
            'success' => false,
            'error'   => [
                'code'    => 'SEND_TEMPORARILY_UNAVAILABLE',
                'message' => 'Sends are temporarily paused. Please try again later.',
            ],
        ], 429);
    }

    /**
     * Look up the user's registered Privy address for the given network.
     *
     * EVM smart accounts share an address across all four EVM chains (one
     * row per chain in `blockchain_addresses` with the same `address` value).
     */
    private function resolveSenderAddress(\App\Models\User $user, string $networkKey): ?string
    {
        return PrivyAddressRegistrar::receiveAddress($user, $networkKey);
    }

    /**
     * Map a Wallet domain exception to the canonical error code surfaced in
     * API responses. Falls back to the class short name uppercased.
     */
    private function errorCodeFor(Throwable $e): string
    {
        return match (true) {
            $e instanceof IdempotencyConflictException => 'IDEMPOTENCY_CONFLICT',
            $e instanceof NetworkDisabledException     => 'NETWORK_DISABLED',
            $e instanceof InvalidAssetException        => 'INVALID_ASSET',
            $e instanceof InvalidAddressException      => 'INVALID_ADDRESS',
            $e instanceof InvalidAmountException       => 'INVALID_AMOUNT',
            $e instanceof InvalidSignatureException    => 'INVALID_SIGNATURE',
            $e instanceof InvalidSendStateException    => 'INVALID_SEND_STATE',
            default                                    => 'WALLET_SEND_ERROR',
        };
    }

    /**
     * The refusal for a send by or to a customer whose sanctions screening
     * holds them, or null. The texts never name sanctions.
     */
    private function sanctionsRefusal(SanctionsWalletGuard $sanctions, \App\Models\User $user, string $network, string $recipient, string $asset, string $amount): ?JsonResponse
    {
        if ($sanctions->senderHeld($user)) {
            return $this->senderNotAvailable();
        }
        if ($sanctions->recipientHeld($user, $network, $recipient, ['network' => $network, 'asset' => $asset, 'amount' => $amount])) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => SanctionsWalletGuard::RECIPIENT_CODE, 'message' => SanctionsWalletGuard::RECIPIENT_MESSAGE],
            ], 422);
        }

        return null;
    }

    private function senderNotAvailable(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error'   => ['code' => SanctionsWalletGuard::SENDER_CODE, 'message' => SanctionsWalletGuard::SENDER_MESSAGE],
        ], 422);
    }

    /**
     * Get recent recipient addresses from send history.
     */
    #[OA\Get(
        path: '/api/v1/wallet/recent-recipients',
        operationId: 'walletRecentRecipients',
        summary: 'Get recent send recipients',
        description: 'Returns unique recipient addresses from recent send transactions, ordered by most recent.',
        tags: ['Mobile Wallet'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Number of recipients to return (max 50, default 10)', schema: new OA\Schema(type: 'integer', default: 10, maximum: 50)),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Recent recipients list',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object', properties: [
        new OA\Property(property: 'address', type: 'string', example: '0x1234...abcd'),
        new OA\Property(property: 'name', type: 'string', nullable: true, example: 'Alice Johnson'),
        new OA\Property(property: 'network', type: 'string', example: 'polygon'),
        new OA\Property(property: 'token', type: 'string', example: 'USDC'),
        new OA\Property(property: 'last_sent_at', type: 'string', format: 'date-time'),
        ])),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function recentRecipients(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $limit = min((int) $request->query('limit', '10'), 50);

        $recipients = PaymentIntent::where('user_id', $user->id)
            ->whereIn('status', [PaymentIntentStatus::CONFIRMED, PaymentIntentStatus::PENDING])
            ->whereNotNull('metadata->recipient_address')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            ->map(fn (PaymentIntent $intent) => [
                'address'      => $intent->metadata['recipient_address'] ?? '',
                'network'      => $intent->network,
                'token'        => $intent->asset,
                'last_sent_at' => $intent->created_at->toIso8601String(),
            ])
            ->filter(fn (array $r) => $r['address'] !== '')
            ->unique('address')
            ->take($limit)
            ->values();

        // Resolve recipient names from blockchain_addresses → users
        $addresses = $recipients->pluck('address')->all();
        $nameMap = BlockchainAddress::whereIn('address', $addresses)
            ->with('user:uuid,name')
            ->get()
            ->keyBy('address')
            ->map(fn (BlockchainAddress $ba) => $ba->user?->name);

        $recipients = $recipients->map(fn (array $r) => array_merge(
            ['address' => $r['address'], 'name' => $nameMap[$r['address']] ?? null],
            ['network' => $r['network'], 'token' => $r['token'], 'last_sent_at' => $r['last_sent_at']],
        ));

        return response()->json([
            'success' => true,
            'data'    => $recipients,
        ]);
    }

    /**
     * Fetch Solana SPL token and native SOL balances for a blockchain address.
     *
     * @return array<int, array{token: string, network: string, balance: string, usd_value: float}>
     */
    private function fetchSolanaBalances(BlockchainAddress $solanaAddress): array
    {
        $balances = [];

        try {
            $cacheKey = SolanaCacheKeys::balances($solanaAddress->address);
            $solanaTokens = Cache::remember($cacheKey, (int) config('relayer.balance_checking.cache_ttl_seconds', 120), function () use ($solanaAddress): array {
                try {
                    $connector = BlockchainConnectorFactory::create('solana');

                    return $connector->getTokenBalances($solanaAddress->address);
                } catch (Throwable) {
                    return [];
                }
            });

            $knownMints = SolanaTokens::KNOWN_MINTS;

            foreach ($solanaTokens as $token) {
                $mint = $token['contract'] ?? '';
                $info = $knownMints[$mint] ?? null;
                if ($info === null) {
                    continue;
                }

                $rawBalance = $token['balance'] ?? '0';
                $decimals = $info['decimals'];
                $formatted = bcdiv(
                    is_numeric($rawBalance) ? (string) $rawBalance : '0',
                    bcpow('10', (string) $decimals),
                    $decimals,
                );

                $balances[] = [
                    'token'     => $info['symbol'],
                    'network'   => 'solana',
                    'balance'   => $formatted,
                    'usd_value' => (float) $formatted, // Stablecoins pegged 1:1
                ];
            }

            // Also get native SOL balance
            $connector = BlockchainConnectorFactory::create('solana');
            $solBalance = Cache::remember(SolanaCacheKeys::balance($solanaAddress->address), (int) config('relayer.balance_checking.cache_ttl_seconds', 120), function () use ($connector, $solanaAddress): string {
                return $connector->getBalance($solanaAddress->address)->balance;
            });

            $solFormatted = bcdiv(
                is_numeric($solBalance) ? (string) $solBalance : '0',
                '1000000000',
                9,
            );
            if (bccomp($solFormatted, '0', 9) > 0) {
                $balances[] = [
                    'token'     => 'SOL',
                    'network'   => 'solana',
                    'balance'   => $solFormatted,
                    'usd_value' => $this->usdValue('SOL', $solFormatted),
                ];
            }
        } catch (Throwable) {
            // Solana balances are best-effort
        }

        return $balances;
    }

    /**
     * The USD value of a balance in whole tokens. USDC and USDT count one to
     * one. WETH is valued at the ETH price, WBTC at the BTC price and SOL at
     * the SOL price, all from Alchemy (NativeTokenUsdPrices). When a price is
     * not known the value is 0, so the app never shows a made-up number. A
     * zero balance never asks for a price.
     */
    private function usdValue(string $token, string $balance): float
    {
        if (! is_numeric($balance) || bccomp($balance, '0', 18) <= 0) {
            return 0.0;
        }

        if (in_array($token, ['USDC', 'USDT'], true)) {
            return (float) $balance;
        }

        $symbol = match ($token) {
            'WETH'  => 'ETH',
            'WBTC'  => 'BTC',
            default => $token,
        };

        if (! array_key_exists($symbol, $this->usdPriceMemo)) {
            $this->usdPriceMemo[$symbol] = $this->usdPrices->usd($symbol);
        }

        $price = $this->usdPriceMemo[$symbol];

        return $price === null ? 0.0 : round((float) bcmul($balance, $price, 8), 2);
    }

    /**
     * Format a raw balance string for display.
     */
    private function formatBalance(string $balance, string $token): string
    {
        $decimals = in_array($token, ['USDC', 'USDT'], true) ? 2 : 6;

        return number_format((float) $balance, $decimals, '.', ',');
    }
}
