<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Privacy;

use App\Domain\Privacy\Contracts\MerkleTreeServiceInterface;
use App\Domain\Privacy\Exceptions\CommitmentNotFoundException;
use App\Domain\Privacy\Models\PrivacyTransaction;
use App\Domain\Privacy\Services\SrsManifestService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use RuntimeException;

/**
 * Privacy API Controller.
 *
 * Handles privacy pool Merkle tree operations for mobile clients.
 */
#[OA\Tag(
    name: 'Privacy',
    description: 'Privacy pool Merkle tree and proof endpoints'
)]
class PrivacyController extends Controller
{
    public function __construct(
        private readonly MerkleTreeServiceInterface $merkleService,
        private readonly SrsManifestService $srsManifestService,
    ) {
    }

    /**
     * Get the current Merkle root for a network.
     */
    #[OA\Get(
        path: '/api/v1/privacy/merkle-root',
        operationId: 'getMerkleRoot',
        tags: ['Privacy'],
        summary: 'Get the current Merkle root for a privacy pool',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'network', in: 'query', required: true, description: 'RAILGUN-supported network. GET /networks is the runtime source of truth; RAILGUN does NOT support Base.', schema: new OA\Schema(type: 'string', enum: ['ethereum', 'polygon', 'arbitrum', 'bsc'])),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Current Merkle root',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'root', type: 'string', example: '0x1234...'),
        new OA\Property(property: 'network', type: 'string', example: 'polygon'),
        new OA\Property(property: 'leaf_count', type: 'integer', example: 1000),
        new OA\Property(property: 'tree_depth', type: 'integer', example: 32),
        new OA\Property(property: 'block_number', type: 'integer', example: 55000000),
        new OA\Property(property: 'synced_at', type: 'string', format: 'date-time'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid network'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    #[OA\Response(
        response: 503,
        description: 'Privacy pool not available'
    )]
    public function getMerkleRoot(Request $request): JsonResponse
    {
        // Accept both ?network= and ?chain_id= for mobile compatibility
        $network = $request->query('network') ?? $request->query('chain_id');

        if (empty($network) || ! is_string($network)) {
            return response()->json([
                'error' => [
                    'code'    => 'ERR_PRIVACY_306',
                    'message' => 'Network parameter is required (use ?network= or ?chain_id=)',
                ],
            ], 400);
        }

        try {
            $root = $this->merkleService->getMerkleRoot($network);

            return response()->json([
                'data' => $root->toArray(),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => [
                    'code'               => 'ERR_PRIVACY_307',
                    'message'            => $e->getMessage(),
                    'supported_networks' => $this->merkleService->getSupportedNetworks(),
                ],
            ], 400);
        } catch (RuntimeException $e) {
            return response()->json([
                'error' => [
                    'code'    => 'ERR_PRIVACY_310',
                    'message' => 'Privacy pool is not available on this deployment.',
                ],
            ], 503);
        }
    }

    /**
     * Get the Merkle proof path for a commitment.
     */
    #[OA\Post(
        path: '/api/v1/privacy/merkle-path',
        operationId: 'getMerklePath',
        tags: ['Privacy'],
        summary: 'Get Merkle proof path for a commitment',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['commitment', 'network'], properties: [
        new OA\Property(property: 'commitment', type: 'string', description: '32-byte hex commitment with 0x prefix'),
        new OA\Property(property: 'network', type: 'string', enum: ['ethereum', 'polygon', 'arbitrum', 'bsc']),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Merkle proof path',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'commitment', type: 'string'),
        new OA\Property(property: 'root', type: 'string'),
        new OA\Property(property: 'network', type: 'string'),
        new OA\Property(property: 'leaf_index', type: 'integer'),
        new OA\Property(property: 'siblings', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'path_indices', type: 'array', items: new OA\Items(type: 'integer')),
        new OA\Property(property: 'proof_depth', type: 'integer'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid parameters'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    #[OA\Response(
        response: 404,
        description: 'Commitment not found in tree'
    )]
    public function getMerklePath(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'commitment' => 'required|string|regex:/^(0x)?[a-fA-F0-9]{64}$/',
            'network'    => 'required|string',
        ]);

        try {
            $path = $this->merkleService->getMerklePath(
                $validated['commitment'],
                $validated['network']
            );

            return response()->json([
                'data' => $path->toArray(),
            ]);
        } catch (CommitmentNotFoundException $e) {
            return response()->json([
                'error' => [
                    'code'       => $e->getErrorCode(),
                    'message'    => $e->getMessage(),
                    'commitment' => $e->commitment,
                    'network'    => $e->network,
                ],
            ], $e->getHttpStatusCode());
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => [
                    'code'               => 'ERR_PRIVACY_307',
                    'message'            => $e->getMessage(),
                    'supported_networks' => $this->merkleService->getSupportedNetworks(),
                ],
            ], 400);
        }
    }

    /**
     * Verify a commitment against a Merkle proof.
     */
    #[OA\Post(
        path: '/api/v1/privacy/verify-commitment',
        operationId: 'verifyCommitment',
        tags: ['Privacy'],
        summary: 'Verify a commitment exists in the tree',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['commitment', 'network', 'siblings', 'path_indices'], properties: [
        new OA\Property(property: 'commitment', type: 'string'),
        new OA\Property(property: 'network', type: 'string'),
        new OA\Property(property: 'root', type: 'string'),
        new OA\Property(property: 'leaf_index', type: 'integer'),
        new OA\Property(property: 'siblings', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'path_indices', type: 'array', items: new OA\Items(type: 'integer')),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Verification result',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'valid', type: 'boolean'),
        new OA\Property(property: 'commitment', type: 'string'),
        new OA\Property(property: 'network', type: 'string'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid parameters'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function verifyCommitment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'commitment'     => 'required|string|regex:/^(0x)?[a-fA-F0-9]{64}$/',
            'network'        => 'required|string',
            'root'           => 'required|string|regex:/^(0x)?[a-fA-F0-9]{64}$/',
            'leaf_index'     => 'required|integer|min:0',
            'siblings'       => 'required|array',
            'siblings.*'     => 'required|string|regex:/^(0x)?[a-fA-F0-9]{64}$/',
            'path_indices'   => 'required|array',
            'path_indices.*' => 'required|integer|min:0|max:1',
        ]);

        try {
            $path = \App\Domain\Privacy\ValueObjects\MerklePath::fromArray([
                'commitment'   => $validated['commitment'],
                'root'         => $validated['root'],
                'network'      => $validated['network'],
                'leaf_index'   => $validated['leaf_index'],
                'siblings'     => $validated['siblings'],
                'path_indices' => $validated['path_indices'],
            ]);

            $isValid = $this->merkleService->verifyCommitment($validated['commitment'], $path);

            return response()->json([
                'data' => [
                    'valid'      => $isValid,
                    'commitment' => $validated['commitment'],
                    'network'    => $validated['network'],
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => [
                    'code'    => 'ERR_PRIVACY_308',
                    'message' => $e->getMessage(),
                ],
            ], 400);
        }
    }

    /**
     * Get supported networks.
     */
    #[OA\Get(
        path: '/api/v1/privacy/networks',
        operationId: 'getPrivacyNetworks',
        tags: ['Privacy'],
        summary: 'Get supported privacy pool networks'
    )]
    #[OA\Response(
        response: 200,
        description: 'Supported networks',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'networks', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'tree_depth', type: 'integer'),
        new OA\Property(property: 'provider', type: 'string'),
        ]),
        ])
    )]
    public function getNetworks(): JsonResponse
    {
        return response()->json([
            'data' => [
                'networks'   => $this->merkleService->getSupportedNetworks(),
                'tree_depth' => $this->merkleService->getTreeDepth(),
                'provider'   => $this->merkleService->getProviderName(),
            ],
        ]);
    }

    /**
     * Trigger a Merkle tree sync.
     */
    #[OA\Post(
        path: '/api/v1/privacy/sync',
        operationId: 'syncMerkleTree',
        tags: ['Privacy'],
        summary: 'Trigger a Merkle tree sync from the blockchain',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['network'], properties: [
        new OA\Property(property: 'network', type: 'string', enum: ['ethereum', 'polygon', 'arbitrum', 'bsc']),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Sync completed',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'root', type: 'string'),
        new OA\Property(property: 'network', type: 'string'),
        new OA\Property(property: 'synced_at', type: 'string', format: 'date-time'),
        ]),
        new OA\Property(property: 'message', type: 'string'),
        ])
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid network'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function syncTree(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'network' => 'required|string',
        ]);

        try {
            $root = $this->merkleService->syncTree($validated['network']);

            return response()->json([
                'data'    => $root->toArray(),
                'message' => 'Merkle tree synced successfully',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => [
                    'code'               => 'ERR_PRIVACY_307',
                    'message'            => $e->getMessage(),
                    'supported_networks' => $this->merkleService->getSupportedNetworks(),
                ],
            ], 400);
        }
    }

    /**
     * Get the SRS manifest for mobile ZK proof generation.
     */
    #[OA\Get(
        path: '/api/v1/privacy/srs-manifest',
        operationId: 'getSrsManifest',
        tags: ['Privacy'],
        summary: 'Get SRS (Structured Reference String) manifest for ZK circuits',
        description: 'Returns the manifest of SRS files required for mobile ZK proof generation. Mobile clients use this to download the required cryptographic parameters.'
    )]
    #[OA\Response(
        response: 200,
        description: 'SRS manifest',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'version', type: 'string', example: '1.0.0'),
        new OA\Property(property: 'cdn_base_url', type: 'string', example: 'https://cdn.finaegis.com/srs'),
        new OA\Property(property: 'total_size', type: 'integer', example: 47000000),
        new OA\Property(property: 'required_size', type: 'integer', example: 27000000),
        new OA\Property(property: 'required_count', type: 'integer', example: 2),
        new OA\Property(property: 'total_count', type: 'integer', example: 3),
        new OA\Property(property: 'circuits', type: 'array', items: new OA\Items(type: 'object', properties: [
        new OA\Property(property: 'name', type: 'string', example: 'shield_1_1'),
        new OA\Property(property: 'version', type: 'string', example: '1.0.0'),
        new OA\Property(property: 'size', type: 'integer', example: 15000000),
        new OA\Property(property: 'size_human', type: 'string', example: '14.31 MB'),
        new OA\Property(property: 'required', type: 'boolean', example: true),
        new OA\Property(property: 'download_url', type: 'string', example: 'https://cdn.finaegis.com/srs/1.0.0/shield_1_1.srs'),
        new OA\Property(property: 'checksum', type: 'string', example: 'abc123...'),
        new OA\Property(property: 'checksum_algorithm', type: 'string', example: 'sha256'),
        ])),
        ]),
        ])
    )]
    public function getSrsManifest(): JsonResponse
    {
        return response()->json([
            'data' => $this->srsManifestService->getManifest(),
        ]);
    }

    /**
     * Track SRS download for analytics.
     */
    #[OA\Post(
        path: '/api/v1/privacy/srs-downloaded',
        operationId: 'trackSrsDownload',
        tags: ['Privacy'],
        summary: 'Track SRS file download completion',
        description: 'Allows mobile clients to report successful SRS downloads for analytics and capability tracking.',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['circuits'], properties: [
        new OA\Property(property: 'circuits', type: 'array', description: 'Names of the circuits that were downloaded', items: new OA\Items(type: 'string', example: 'shield_1_1')),
        new OA\Property(property: 'device_info', type: 'string', description: 'Optional device information for analytics', example: 'iPhone 14 Pro / iOS 17.2'),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Download tracked successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'tracked', type: 'boolean', example: true),
        new OA\Property(property: 'circuits', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'srs_version', type: 'string', example: '1.0.0'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid circuits'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function trackSrsDownload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'circuits'    => 'required|array|min:1',
            'circuits.*'  => 'required|string|max:50',
            'device_info' => 'nullable|string|max:255',
        ]);

        // Validate that all circuits exist in the manifest
        $validCircuits = [];
        foreach ($validated['circuits'] as $circuitName) {
            $circuit = $this->srsManifestService->getCircuit($circuitName);
            if ($circuit === null) {
                return response()->json([
                    'error' => [
                        'code'               => 'ERR_PRIVACY_309',
                        'message'            => "Unknown circuit: {$circuitName}",
                        'available_circuits' => $this->srsManifestService->getCircuits()
                            ->map(fn ($c) => $c->name)
                            ->toArray(),
                    ],
                ], 400);
            }
            $validCircuits[] = $circuitName;
        }

        /** @var User $user */
        $user = $request->user();

        $this->srsManifestService->trackDownload(
            $user,
            $validCircuits,
            $validated['device_info'] ?? ''
        );

        return response()->json([
            'data' => [
                'tracked'     => true,
                'circuits'    => $validCircuits,
                'srs_version' => $this->srsManifestService->getVersion(),
            ],
        ]);
    }

    /**
     * Get privacy pool statistics.
     */
    #[OA\Get(
        path: '/api/v1/privacy/pool-stats',
        operationId: 'getPrivacyPoolStats',
        tags: ['Privacy'],
        summary: 'Get privacy pool statistics',
        description: 'Returns aggregate statistics about the privacy pool including participant count and anonymity strength.'
    )]
    #[OA\Response(
        response: 200,
        description: 'Pool statistics',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'totalPoolSize', type: 'number', example: 67630),
        new OA\Property(property: 'poolSizeCurrency', type: 'string', example: 'USD'),
        new OA\Property(property: 'participantCount', type: 'integer', example: 10),
        new OA\Property(property: 'privacyStrength', type: 'string', example: 'weak'),
        new OA\Property(property: 'lastUpdated', type: 'string', format: 'date-time'),
        ]),
        ])
    )]
    public function getPoolStats(): JsonResponse
    {
        $networks = $this->merkleService->getSupportedNetworks();
        $totalParticipants = 0;

        foreach ($networks as $network) {
            $root = $this->merkleService->getMerkleRoot($network);
            $totalParticipants += $root->leafCount;
        }

        // Demo values — in production these would aggregate on-chain TVL
        $totalPoolSize = $totalParticipants * 6763;

        $strength = match (true) {
            $totalParticipants >= 1000 => 'strong',
            $totalParticipants >= 100  => 'moderate',
            default                    => 'weak',
        };

        return response()->json([
            'data' => [
                'totalPoolSize'    => $totalPoolSize,
                'poolSizeCurrency' => 'USD',
                'participantCount' => $totalParticipants,
                'privacyStrength'  => $strength,
                'lastUpdated'      => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Get shielded balances per token.
     */
    #[OA\Get(
        path: '/api/v1/privacy/balances',
        operationId: 'getShieldedBalances',
        tags: ['Privacy'],
        summary: 'Get shielded balances per token',
        security: [['sanctum' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'Shielded balances',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object', properties: [
        new OA\Property(property: 'token', type: 'object', properties: [
        new OA\Property(property: 'symbol', type: 'string', example: 'USDC'),
        new OA\Property(property: 'name', type: 'string', example: 'USD Coin'),
        new OA\Property(property: 'address', type: 'string', example: '0x...'),
        new OA\Property(property: 'decimals', type: 'integer', example: 6),
        new OA\Property(property: 'chain_id', type: 'integer', example: 137),
        new OA\Property(property: 'is_stablecoin', type: 'boolean', example: true),
        ]),
        new OA\Property(property: 'balance', type: 'string', example: '0.00'),
        new OA\Property(property: 'network', type: 'string', example: 'polygon'),
        ])),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function getShieldedBalances(Request $request): JsonResponse
    {
        // The server holds no viewing key, so it cannot see shielded balances.
        // The device decrypts its own balances. This endpoint returns zero
        // placeholders so the app can build its screens against it.
        $networks = $this->merkleService->getSupportedNetworks();
        $balances = [];

        $tokenMeta = [
            'USDC' => ['name' => 'USD Coin', 'decimals' => 6, 'is_stablecoin' => true],
            'USDT' => ['name' => 'Tether USD', 'decimals' => 6, 'is_stablecoin' => true],
            'WETH' => ['name' => 'Wrapped Ether', 'decimals' => 18, 'is_stablecoin' => false],
        ];

        $chainIds = [
            'ethereum' => 1,
            'polygon'  => 137,
            'arbitrum' => 42161,
            'bsc'      => 56,
        ];

        foreach ($networks as $network) {
            $chainId = $chainIds[$network] ?? 0;
            foreach (['USDC', 'USDT', 'WETH'] as $symbol) {
                $meta = $tokenMeta[$symbol];
                $balances[] = [
                    'token' => [
                        'symbol'        => $symbol,
                        'name'          => $meta['name'],
                        'address'       => '0x0000000000000000000000000000000000000000',
                        'decimals'      => $meta['decimals'],
                        'chain_id'      => $chainId,
                        'is_stablecoin' => $meta['is_stablecoin'],
                    ],
                    'balance' => '0.00',
                    'network' => $network,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'data'    => $balances,
        ]);
    }

    /**
     * Get total shielded balance aggregated across tokens.
     */
    #[OA\Get(
        path: '/api/v1/privacy/total-balance',
        operationId: 'getTotalShieldedBalance',
        tags: ['Privacy'],
        summary: 'Get total shielded balance in USD',
        security: [['sanctum' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'Total shielded balance',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'total_balance', type: 'string', example: '0.00'),
        new OA\Property(property: 'currency', type: 'string', example: 'USD'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function getTotalShieldedBalance(Request $request): JsonResponse
    {
        // Placeholder, see getShieldedBalances(): the device holds the viewing key.
        return response()->json([
            'success' => true,
            'data'    => [
                'total_balance' => '0.00',
                'currency'      => 'USD',
            ],
        ]);
    }

    /**
     * Get privacy transactions for the authenticated user.
     */
    #[OA\Get(
        path: '/api/v1/privacy/transactions',
        operationId: 'getPrivacyTransactions',
        tags: ['Privacy'],
        summary: 'Get privacy transaction history',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', default: 20)),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Privacy transactions',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object')),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function getPrivacyTransactions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $limit = min((int) $request->query('limit', '20'), 100);

        $transactions = PrivacyTransaction::query()
            ->forUser($user->id)
            ->orderByDesc('created_at')
            ->limit(max($limit, 1))
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $transactions->map(fn (PrivacyTransaction $tx) => $tx->toApiResponse())->values(),
        ]);
    }

    /**
     * Get the SRS download URL for a specific chain.
     */
    #[OA\Get(
        path: '/api/v1/privacy/srs-url',
        operationId: 'getSrsUrl',
        tags: ['Privacy'],
        summary: 'Get the SRS download URL for a chain',
        parameters: [
        new OA\Parameter(name: 'chain_id', in: 'query', schema: new OA\Schema(type: 'string')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'SRS URL',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'url', type: 'string'),
        new OA\Property(property: 'version', type: 'string'),
        new OA\Property(property: 'circuits', type: 'array', items: new OA\Items(type: 'object')),
        ]),
        ])
    )]
    public function getSrsUrl(Request $request): JsonResponse
    {
        $chainId = $request->query('chain_id');
        $baseUrl = $this->srsManifestService->getCdnBaseUrl();
        $version = $this->srsManifestService->getVersion();

        $circuits = $this->srsManifestService->getCircuits()->map(fn ($circuit) => [
            'name'         => $circuit->name,
            'download_url' => $baseUrl . '/' . $version . '/' . $circuit->name . '.srs',
            'size'         => $circuit->size,
            'required'     => $circuit->required,
        ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'url'      => $baseUrl,
                'version'  => $version,
                'chain_id' => $chainId,
                'circuits' => $circuits->toArray(),
            ],
        ]);
    }

    /**
     * Get the SRS download status for the authenticated user.
     */
    #[OA\Get(
        path: '/api/v1/privacy/srs-status',
        operationId: 'getSrsStatus',
        tags: ['Privacy'],
        summary: 'Get SRS download status for the current user',
        security: [['sanctum' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'SRS status',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'has_required', type: 'boolean'),
        new OA\Property(property: 'version', type: 'string'),
        new OA\Property(property: 'required_circuits', type: 'array', items: new OA\Items(type: 'string')),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function getSrsStatus(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $hasRequired = $this->srsManifestService->hasRequiredSrs($user);
        $requiredCircuits = $this->srsManifestService->getRequiredCircuits()
            ->map(fn ($circuit) => $circuit->name)
            ->toArray();

        return response()->json([
            'success' => true,
            'data'    => [
                'has_required'      => $hasRequired,
                'version'           => $this->srsManifestService->getVersion(),
                'required_circuits' => $requiredCircuits,
            ],
        ]);
    }

    /**
     * Get transaction calldata for a privacy transaction.
     */
    #[OA\Get(
        path: '/api/v1/privacy/transaction-calldata/{txHash}',
        operationId: 'getTransactionCalldata',
        tags: ['Privacy'],
        summary: 'Get demo calldata for a privacy transaction',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'txHash', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Transaction calldata retrieved'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function getTransactionCalldata(Request $request, string $txHash): JsonResponse
    {
        // Demo response. The server no longer builds calldata for private
        // transactions: the device builds and proves them itself.
        return response()->json([
            'success' => true,
            'data'    => [
                'id'           => $txHash,
                'tx_hash'      => $txHash,
                'operation'    => 'shield',
                'token'        => 'USDC',
                'amount'       => '100.00',
                'network'      => 'polygon',
                'to_address'   => '0x' . str_repeat('ab', 20),
                'calldata'     => '0x' . bin2hex(random_bytes(64)),
                'value'        => '0',
                'gas_estimate' => '150000',
                'status'       => 'pending',
                'recipient'    => null,
                'created_at'   => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Update the on-chain tx hash for a privacy transaction.
     */
    #[OA\Put(
        path: '/api/v1/privacy/transactions/{transactionId}/tx-hash',
        operationId: 'updateTransactionHash',
        tags: ['Privacy'],
        summary: 'Record the on-chain tx hash after mobile submits the transaction',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'transactionId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['tx_hash'], properties: [
        new OA\Property(property: 'tx_hash', type: 'string', example: '0x1234...'),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Transaction hash updated'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation error'
    )]
    public function updateTransactionHash(Request $request, string $transactionId): JsonResponse
    {
        $request->validate([
            'tx_hash' => 'required|string|max:66',
        ]);

        // Demo response: always succeeds.
        return response()->json([
            'success' => true,
            'message' => 'Transaction hash updated.',
        ]);
    }
}
