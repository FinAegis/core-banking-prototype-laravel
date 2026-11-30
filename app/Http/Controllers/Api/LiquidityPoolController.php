<?php

namespace App\Http\Controllers\Api;

use App\Domain\Exchange\Services\LiquidityPoolService;
use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Tag(
    name: 'Liquidity Pool',
    description: 'Liquidity pool management endpoints'
)]
class LiquidityPoolController extends Controller
{
    public function __construct(
        private readonly LiquidityPoolService $liquidityService
    ) {
    }

        #[OA\Get(
            path: '/api/liquidity/pools',
            tags: ['Liquidity Pool'],
            summary: 'Get all active liquidity pools'
        )]
    #[OA\Response(
        response: 200,
        description: 'List of active pools',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'pools', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'pool_id', type: 'string'),
        new OA\Property(property: 'base_currency', type: 'string'),
        new OA\Property(property: 'quote_currency', type: 'string'),
        new OA\Property(property: 'tvl', type: 'string'),
        new OA\Property(property: 'apy', type: 'string'),
        ])),
        ])
    )]
    public function index(): JsonResponse
    {
        // Use optimized batch method to avoid N+1 queries
        $poolData = $this->liquidityService->getActivePoolsWithMetrics();

        return response()->json(
            [
                'pools' => $poolData,
            ]
        );
    }

        #[OA\Get(
            path: '/api/liquidity/pools/{poolId}',
            tags: ['Liquidity Pool'],
            summary: 'Get pool details',
            parameters: [
            new OA\Parameter(name: 'poolId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Pool details with metrics'
    )]
    public function show(string $poolId): JsonResponse
    {
        $pool = $this->liquidityService->getPool($poolId);

        if (! $pool) {
            return response()->json(['error' => 'Pool not found'], 404);
        }

        $metrics = $this->liquidityService->getPoolMetrics($poolId);

        return response()->json(
            [
                'pool' => array_merge($pool->toArray(), ['metrics' => $metrics]),
            ]
        );
    }

        #[OA\Post(
            path: '/api/liquidity/pools',
            tags: ['Liquidity Pool'],
            summary: 'Create a new liquidity pool',
            security: [['bearerAuth' => []]],
            requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['base_currency', 'quote_currency'], properties: [
            new OA\Property(property: 'base_currency', type: 'string', example: 'BTC'),
            new OA\Property(property: 'quote_currency', type: 'string', example: 'EUR'),
            new OA\Property(property: 'fee_rate', type: 'string', example: '0.003'),
            ]))
        )]
    #[OA\Response(
        response: 201,
        description: 'Pool created',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'pool_id', type: 'string'),
        ])
    )]
    public function create(Request $request): JsonResponse
    {
        $this->middleware('auth:sanctum');

        $validated = $request->validate(
            [
                'base_currency'  => 'required|string|size:3',
                'quote_currency' => 'required|string|size:3',
                'fee_rate'       => 'nullable|numeric|between:0.0001,0.01',
            ]
        );

        try {
            $poolId = $this->liquidityService->createPool(
                $validated['base_currency'],
                $validated['quote_currency'],
                $validated['fee_rate'] ?? '0.003'
            );

            return response()->json(
                [
                    'pool_id' => $poolId,
                    'message' => 'Liquidity pool created successfully',
                ],
                201
            );
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

        #[OA\Post(
            path: '/api/liquidity/swap',
            tags: ['Liquidity Pool'],
            summary: 'Execute a swap through liquidity pool',
            security: [['bearerAuth' => []]],
            requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['pool_id', 'input_currency', 'input_amount'], properties: [
            new OA\Property(property: 'pool_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'input_currency', type: 'string', example: 'BTC'),
            new OA\Property(property: 'input_amount', type: 'string', example: '0.1'),
            new OA\Property(property: 'min_output_amount', type: 'string', example: '4700'),
            ]))
        )]
    #[OA\Response(
        response: 200,
        description: 'Swap executed'
    )]
    public function swap(Request $request): JsonResponse
    {
        $this->middleware('auth:sanctum');

        $validated = $request->validate(
            [
                'pool_id'           => 'required|uuid',
                'input_currency'    => 'required|string|size:3',
                'input_amount'      => 'required|numeric|min:0.00000001',
                'min_output_amount' => 'nullable|numeric|min:0',
            ]
        );

        try {
            $result = $this->liquidityService->swap(
                poolId: $validated['pool_id'],
                accountId: $request->user()->account->id,
                inputCurrency: $validated['input_currency'],
                inputAmount: $validated['input_amount'],
                minOutputAmount: $validated['min_output_amount'] ?? '0'
            );

            return response()->json($result);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

        #[OA\Get(
            path: '/api/liquidity/analytics/{poolId}',
            tags: ['Liquidity Pool'],
            summary: 'Get pool analytics and performance metrics',
            parameters: [
            new OA\Parameter(name: 'poolId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Pool analytics',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'pool_id', type: 'string'),
        new OA\Property(property: 'tvl', type: 'string'),
        new OA\Property(property: 'volume_24h', type: 'string'),
        new OA\Property(property: 'fees_24h', type: 'string'),
        new OA\Property(property: 'apy', type: 'string'),
        new OA\Property(property: 'provider_count', type: 'integer'),
        new OA\Property(property: 'price_history', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'timestamp', type: 'string'),
        new OA\Property(property: 'price', type: 'string'),
        ])),
        ])
    )]
    public function getPoolAnalytics(string $poolId): JsonResponse
    {
        try {
            $metrics = $this->liquidityService->getPoolMetrics($poolId);

            // Add historical data (mock for now, would come from time-series DB)
            $metrics['price_history'] = [
                ['timestamp' => now()->subDays(7)->toIso8601String(), 'price' => $metrics['spot_price']],
                ['timestamp' => now()->subDays(6)->toIso8601String(), 'price' => $metrics['spot_price']],
                ['timestamp' => now()->subDays(5)->toIso8601String(), 'price' => $metrics['spot_price']],
                ['timestamp' => now()->subDays(4)->toIso8601String(), 'price' => $metrics['spot_price']],
                ['timestamp' => now()->subDays(3)->toIso8601String(), 'price' => $metrics['spot_price']],
                ['timestamp' => now()->subDays(2)->toIso8601String(), 'price' => $metrics['spot_price']],
                ['timestamp' => now()->subDays(1)->toIso8601String(), 'price' => $metrics['spot_price']],
                ['timestamp' => now()->toIso8601String(), 'price' => $metrics['spot_price']],
            ];

            return response()->json($metrics);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }
}
