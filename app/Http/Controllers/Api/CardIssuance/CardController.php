<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CardIssuance;

use App\Domain\CardIssuance\Enums\CardNetwork;
use App\Domain\CardIssuance\Enums\WalletType;
use App\Domain\CardIssuance\Services\CardProvisioningService;
use App\Domain\CardIssuance\ValueObjects\VirtualCard;
use App\Domain\Mobile\Services\BiometricJWTService;
use App\Models\User;
use App\Support\StaffRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;
use RuntimeException;
use Throwable;

#[OA\Tag(
    name: 'Card Issuance',
    description: 'Card-issuing integration adapter (virtual card provisioning). Adding cards to mobile wallets is planned, subject to the card-issuing partner\'s approval.'
)]
class CardController implements HasMiddleware
{
    /**
     * No controller middleware. Declaring it statically keeps Laravel from
     * building the controller (and the card issuer behind it) before the
     * route middleware runs, so `card.api:legacy` can refuse first. That is
     * also why this controller does not extend the base Controller, whose
     * middleware() is not static; it used none of its helpers.
     */
    public static function middleware(): array
    {
        return [];
    }

    public function __construct(
        private readonly CardProvisioningService $provisioningService,
        private readonly ?BiometricJWTService $biometricJWTService = null,
    ) {
    }

    /**
     * Provision a virtual card to a mobile wallet (planned; subject to the card-issuing partner's approval).
     */
    #[OA\Post(
        path: '/api/v1/cards/provision',
        summary: 'Provision virtual card for mobile wallet',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['device_id', 'wallet_type'], properties: [
        new OA\Property(property: 'device_id', type: 'string', example: 'device_abc123'),
        new OA\Property(property: 'wallet_type', type: 'string', enum: ['apple_pay', 'google_pay']),
        new OA\Property(property: 'cardholder_name', type: 'string', example: 'John Doe'),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Provisioning data for mobile wallet',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'card_id', type: 'string'),
        new OA\Property(property: 'encrypted_pass_data', type: 'string'),
        new OA\Property(property: 'activation_data', type: 'string'),
        new OA\Property(property: 'ephemeral_public_key', type: 'string'),
        new OA\Property(property: 'certificate_chain', type: 'array', items: new OA\Items(type: 'string')),
        ]),
        ])
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid request'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    public function provision(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_id'       => 'required|string|max:255',
            'wallet_type'     => 'required|string|in:apple_pay,google_pay',
            'cardholder_name' => 'nullable|string|max:255',
        ]);

        try {
            $user = $request->user();
            if ($user === null) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'ERR_AUTH_001',
                        'message' => 'Authentication required',
                    ],
                ], 401);
            }

            $walletType = WalletType::from($validated['wallet_type']);
            $cardholderName = $validated['cardholder_name'] ?? $user->name ?? 'FinAegis User';

            // Create card if user doesn't have one
            $card = $this->provisioningService->createCard(
                userId: (string) $user->id,
                cardholderName: $cardholderName,
            );

            // Get provisioning data for the wallet
            $provisioningData = $this->provisioningService->getProvisioningData(
                userId: (string) $user->id,
                cardToken: $card->cardToken,
                walletType: $walletType,
                deviceId: $validated['device_id'],
            );

            return response()->json([
                'success' => true,
                'data'    => $provisioningData->toArray(),
            ]);
        } catch (Throwable $e) {
            Log::error('Card provisioning failed', [
                'error'   => $e->getMessage(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_CARD_001',
                    'message' => 'The card could not be provisioned right now. Please try again later.',
                ],
            ], 400);
        }
    }

    /**
     * Get user's virtual cards.
     */
    #[OA\Get(
        path: '/api/v1/cards',
        summary: 'List user\'s virtual cards',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'List of cards',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'card_id', type: 'string'),
        new OA\Property(property: 'last4', type: 'string', example: '4242'),
        new OA\Property(property: 'network', type: 'string', example: 'visa'),
        new OA\Property(property: 'status', type: 'string', example: 'active'),
        ])),
        ])
    )]
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_AUTH_001',
                    'message' => 'Authentication required',
                ],
            ], 401);
        }

        $cards = $this->provisioningService->listUserCards((string) $user->id);

        return response()->json([
            'success' => true,
            'data'    => array_map(fn ($card) => [
                'card_token' => $card->cardToken,
                'last4'      => $card->last4,
                'network'    => $card->network->value,
                'status'     => $card->status->value,
                'label'      => $card->label,
                'expires_at' => $card->expiresAt->format('Y-m-d'),
            ], $cards),
        ]);
    }

    /**
     * Create a new virtual card.
     */
    #[OA\Post(
        path: '/api/v1/cards',
        summary: 'Create a new virtual card',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
        new OA\Property(property: 'cardholder_name', type: 'string', example: 'John Doe'),
        new OA\Property(property: 'currency', type: 'string', example: 'USD'),
        new OA\Property(property: 'network', type: 'string', enum: ['visa', 'mastercard'], example: 'visa'),
        new OA\Property(property: 'label', type: 'string', example: 'My Travel Card', maxLength: 50),
        ]))
    )]
    #[OA\Response(
        response: 201,
        description: 'Card created',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'card_token', type: 'string'),
        new OA\Property(property: 'last4', type: 'string'),
        new OA\Property(property: 'network', type: 'string'),
        new OA\Property(property: 'status', type: 'string'),
        new OA\Property(property: 'label', type: 'string', nullable: true),
        ]),
        ])
    )]
    #[OA\Response(
        response: 400,
        description: 'Card creation failed'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized'
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation error'
    )]
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cardholder_name' => 'nullable|string|max:255',
            'currency'        => 'nullable|string|max:10',
            'network'         => 'nullable|string|in:visa,mastercard',
            'label'           => 'nullable|string|max:50',
        ]);

        try {
            $user = $request->user();
            if ($user === null) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'ERR_AUTH_001',
                        'message' => 'Authentication required',
                    ],
                ], 401);
            }

            $cardholderName = $validated['cardholder_name'] ?? $user->name ?? 'FinAegis User';
            $network = isset($validated['network']) ? CardNetwork::from($validated['network']) : null;

            $card = $this->provisioningService->createCard(
                userId: (string) $user->id,
                cardholderName: $cardholderName,
                network: $network,
                label: $validated['label'] ?? null,
            );

            $data = $card->toArray();
            $data['currency'] = $validated['currency'] ?? 'USD';

            return response()->json([
                'success' => true,
                'data'    => $data,
            ], 201);
        } catch (Throwable $e) {
            Log::error('Card creation failed', [
                'error'   => $e->getMessage(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_CARD_005',
                    'message' => 'The card could not be created right now. Please try again later.',
                ],
            ], 400);
        }
    }

    /**
     * Update card settings.
     */
    #[OA\Patch(
        path: '/api/v1/cards/{cardId}',
        summary: 'Update card settings (nickname, network preference, notifications)',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'cardId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
        new OA\Property(property: 'network_preference', type: 'string', enum: ['visa', 'mastercard']),
        new OA\Property(property: 'nickname', type: 'string', maxLength: 50, example: 'Travel Card'),
        new OA\Property(property: 'notifications_enabled', type: 'boolean', example: true),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Card settings updated',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object'),
        new OA\Property(property: 'message', type: 'string', example: 'Card settings updated'),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Card not found'
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation error'
    )]
    public function update(Request $request, string $cardId): JsonResponse
    {
        $validated = $request->validate([
            'network_preference'    => ['sometimes', 'string', 'in:visa,mastercard'],
            'nickname'              => ['sometimes', 'string', 'max:50'],
            'notifications_enabled' => ['sometimes', 'boolean'],
        ]);

        if ($this->accessibleCard($request, $cardId) === null) {
            return $this->cardNotFound();
        }

        // In production, update via card issuer API
        return response()->json([
            'success' => true,
            'data'    => array_merge(['id' => $cardId], $validated),
            'message' => 'Card settings updated',
        ]);
    }

    /**
     * Get a specific card.
     */
    #[OA\Get(
        path: '/api/v1/cards/{cardId}',
        summary: 'Get a specific virtual card',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'cardId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Card details',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object'),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Card not found'
    )]
    public function show(Request $request, string $cardId): JsonResponse
    {
        try {
            $card = $this->accessibleCard($request, $cardId);

            if ($card === null) {
                return $this->cardNotFound();
            }

            return response()->json([
                'success' => true,
                'data'    => $card->toArray(),
            ]);
        } catch (Throwable $e) {
            // The issuer's text stays in the log; the person gets a plain message.
            Log::warning('Card update failed', ['error' => $e->getMessage(), 'user_id' => $request->user()?->id]);

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_CARD_006',
                    'message' => 'The card could not be updated right now. Please try again later.',
                ],
            ], 400);
        }
    }

    /**
     * Get transactions for a card.
     */
    #[OA\Get(
        path: '/api/v1/cards/{cardId}/transactions',
        summary: 'Get transactions for a virtual card',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'cardId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 20, maximum: 100)),
        new OA\Parameter(name: 'cursor', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Card transactions',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'amount', type: 'number'),
        new OA\Property(property: 'currency', type: 'string'),
        new OA\Property(property: 'merchant', type: 'string'),
        new OA\Property(property: 'category', type: 'string'),
        new OA\Property(property: 'status', type: 'string'),
        new OA\Property(property: 'timestamp', type: 'string', format: 'date-time'),
        ])),
        new OA\Property(property: 'pagination', type: 'object', properties: [
        new OA\Property(property: 'next_cursor', type: 'string', nullable: true),
        new OA\Property(property: 'has_more', type: 'boolean'),
        new OA\Property(property: 'total', type: 'integer'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Card not found'
    )]
    public function transactions(Request $request, string $cardId): JsonResponse
    {
        if ($this->accessibleCard($request, $cardId) === null) {
            return $this->cardNotFound();
        }

        $limit = min((int) $request->query('limit', '20'), 100);
        $cursor = $request->query('cursor');

        $result = $this->provisioningService->getTransactions(
            $cardId,
            $limit,
            is_string($cursor) ? $cursor : null,
        );

        $transactions = array_map(
            fn ($tx) => $tx->toArray(),
            $result['transactions'],
        );

        return response()->json([
            'success'    => true,
            'data'       => $transactions,
            'pagination' => [
                'next_cursor' => $result['next_cursor'],
                'has_more'    => $result['next_cursor'] !== null,
                'total'       => count($transactions),
            ],
        ]);
    }

    /**
     * Freeze a virtual card.
     */
    #[OA\Post(
        path: '/api/v1/cards/{cardId}/freeze',
        summary: 'Freeze a virtual card',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'cardId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Card frozen'
    )]
    #[OA\Response(
        response: 404,
        description: 'Card not found'
    )]
    public function freeze(Request $request, string $cardId): JsonResponse
    {
        try {
            if ($this->accessibleCard($request, $cardId) === null) {
                return $this->cardNotFound();
            }

            $result = $this->provisioningService->freezeCard($cardId, $request->user());

            return response()->json([
                'success' => $result,
                'message' => $result ? 'Card frozen successfully' : 'Failed to freeze card',
            ]);
        } catch (Throwable $e) {
            // The issuer's text stays in the log; the person gets a plain message.
            Log::warning('Card freeze failed', ['error' => $e->getMessage(), 'user_id' => $request->user()?->id]);

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_CARD_002',
                    'message' => 'The card could not be frozen right now. Please try again later.',
                ],
            ], 400);
        }
    }

    /**
     * Unfreeze a virtual card.
     */
    #[OA\Delete(
        path: '/api/v1/cards/{cardId}/freeze',
        summary: 'Unfreeze a virtual card',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'cardId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Card unfrozen'
    )]
    #[OA\Response(
        response: 403,
        description: 'The card was frozen by staff; only staff can unfreeze it (ERR_CARD_007)'
    )]
    #[OA\Response(
        response: 404,
        description: 'Card not found'
    )]
    public function unfreeze(Request $request, string $cardId): JsonResponse
    {
        try {
            if ($this->accessibleCard($request, $cardId) === null) {
                return $this->cardNotFound();
            }

            // The owner may lift only a freeze they placed; a staff or
            // issuer freeze needs staff.
            if (! $this->provisioningService->mayUnfreeze($cardId, $request->user())) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'ERR_CARD_007',
                        'message' => 'This card was frozen by our support team. Only they can unfreeze it.',
                    ],
                ], 403);
            }

            $result = $this->provisioningService->unfreezeCard($cardId);

            return response()->json([
                'success' => $result,
                'message' => $result ? 'Card unfrozen successfully' : 'Failed to unfreeze card',
            ]);
        } catch (Throwable $e) {
            // The issuer's text stays in the log; the person gets a plain message.
            Log::warning('Card unfreeze failed', ['error' => $e->getMessage(), 'user_id' => $request->user()?->id]);

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_CARD_003',
                    'message' => 'The card could not be unfrozen right now. Please try again later.',
                ],
            ], 400);
        }
    }

    /**
     * Cancel a virtual card (requires biometric authentication).
     */
    #[OA\Delete(
        path: '/api/v1/cards/{cardId}',
        summary: 'Cancel a virtual card permanently (requires biometric auth)',
        tags: ['Card Issuance'],
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'cardId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['biometric_token'], properties: [
        new OA\Property(property: 'biometric_token', type: 'string', minLength: 32, maxLength: 2048, description: 'Biometric JWT or demo HMAC token'),
        new OA\Property(property: 'reason', type: 'string', example: 'User requested cancellation'),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Card cancelled'
    )]
    #[OA\Response(
        response: 403,
        description: 'Biometric verification failed'
    )]
    #[OA\Response(
        response: 404,
        description: 'Card not found'
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation error'
    )]
    #[OA\Response(
        response: 503,
        description: 'Biometric service unavailable'
    )]
    public function cancel(Request $request, string $cardId): JsonResponse
    {
        $validated = $request->validate([
            'biometric_token' => 'required|string|min:32|max:2048',
            'reason'          => 'nullable|string|max:500',
        ]);

        $user = $request->user();
        if ($user === null) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_AUTH_001',
                    'message' => 'Authentication required',
                ],
            ], 401);
        }

        if ($this->accessibleCard($request, $cardId) === null) {
            return $this->cardNotFound();
        }

        // Verify biometric token
        if (! $this->verifyBiometricToken($user, $validated['biometric_token'])) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_BIOMETRIC_001',
                    'message' => 'Biometric verification failed',
                ],
            ], 403);
        }

        try {
            $result = $this->provisioningService->cancelCard(
                $cardId,
                $validated['reason'] ?? 'User requested cancellation'
            );

            return response()->json([
                'success' => $result,
                'message' => $result ? 'Card cancelled successfully' : 'Failed to cancel card',
            ]);
        } catch (Throwable $e) {
            // The issuer's text stays in the log; the person gets a plain message.
            Log::warning('Card cancel failed', ['error' => $e->getMessage(), 'user_id' => $request->user()?->id]);

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ERR_CARD_004',
                    'message' => 'The card could not be cancelled right now. Please try again later.',
                ],
            ], 400);
        }
    }

    /**
     * The card, when the caller owns it or is an operator. A card the caller
     * may not see is reported like an unknown one (null).
     */
    private function accessibleCard(Request $request, string $cardId): ?VirtualCard
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        $mayAccess = StaffRoles::userHasAny($user, StaffRoles::OPERATORS)
            || $this->provisioningService->isOwnedBy($cardId, (string) $user->id);

        return $mayAccess ? $this->provisioningService->getCard($cardId) : null;
    }

    private function cardNotFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error'   => [
                'code'    => 'ERR_CARD_NOT_FOUND',
                'message' => 'Card not found',
            ],
        ], 404);
    }

    /**
     * Verify biometric token using BiometricJWTService or demo fallback.
     *
     * @param User $user
     */
    private function verifyBiometricToken($user, string $biometricToken): bool
    {
        if (empty($biometricToken)) {
            return false;
        }

        // Production mode: Use JWT verification
        if ($this->biometricJWTService !== null) {
            return $this->biometricJWTService->verifyToken($user, $biometricToken);
        }

        // Reject in production environment without JWT service
        if (app()->environment('production')) {
            Log::critical('BiometricJWTService not configured in production for card cancellation', [
                'user_id' => $user->id,
            ]);

            throw new RuntimeException('Biometric verification unavailable.');
        }

        // Demo mode: Verify using HMAC signature with app key
        Log::warning('Using demo biometric verification for card cancellation', [
            'user_id'     => $user->id,
            'environment' => app()->environment(),
        ]);

        $expectedToken = hash_hmac('sha256', 'demo_biometric:' . $user->id, (string) config('app.key'));

        return hash_equals($expectedToken, $biometricToken);
    }
}
