<?php

/**
 * IapVerifyController — POST /api/v1/subscription/iap/verify.
 *
 * Thin entry point: extracts the authenticated user, delegates to
 * IapSubscriptionService::verify(), and renders the result via the same
 * ErrorResponse / success-envelope convention used by SubscriptionController.
 *
 * Idempotency is handled by the `idempotency.required` middleware applied to
 * the route — no body field needed.
 *
 * @see docs/superpowers/specs/2026-05-10-slice-2-iap-design.md §5.1
 */

declare(strict_types=1);

namespace App\Domain\Subscription\Http\Controllers;

use App\Domain\Subscription\Http\Requests\IapVerifyRequest;
use App\Domain\Subscription\Iap\IapSubscriptionService;
use App\Http\Controllers\Controller;
use App\Http\Middleware\IdempotencyKey;
use App\Models\User;
use App\Support\ErrorResponse;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

final class IapVerifyController extends Controller
{
    public function __construct(private readonly IapSubscriptionService $service)
    {
    }

    #[OA\Post(
        path: '/api/v1/subscription/iap/verify',
        operationId: 'v1SubscriptionIapVerify',
        summary: 'Verify an Apple App Store / Google Play purchase and store the Zelta Pro subscription',
        description: 'Server-side validation of a store purchase (Apple JWS StoreKit 2 transaction or Google Play purchase token). The plan (pro_monthly, pro_semiannual, pro_annual) is read from the verified purchase: the Apple product id, or the Google product id and base plan. productId is optional; when sent it must match the purchase (ERR_SUB_001 otherwise, nothing stored). Body keys may be snake_case (original_transaction_id, product_id, app_version, withdrawal_consent) or camelCase. Stores charge in the buyer\'s currency; any ISO 4217 currency is accepted. A Google purchase whose token links to an earlier one (plan switch, resubscribe) updates the same subscription. A 2xx always means the subscription is stored. Idempotent via the required Idempotency-Key header (16-255 of A-Z a-z 0-9 _ - . :).',
        tags: ['Subscription'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['platform', 'receipt'], properties: [
        new OA\Property(property: 'platform', type: 'string', enum: ['apple_iap', 'google_play'], example: 'apple_iap'),
        new OA\Property(property: 'receipt', type: 'string', example: 'eyJhbGciOiJFUzI1NiIs...', description: 'Apple: signed JWS transaction (StoreKit 2). Google: purchase token.'),
        new OA\Property(property: 'original_transaction_id', type: 'string', nullable: true, example: '2000000123456789', description: 'Apple: StoreKit 2 original transaction id, checked against the JWS. Google: the order id, not used. Also accepted as originalTransactionId.'),
        new OA\Property(property: 'product_id', type: 'string', nullable: true, example: 'zelta_pro_monthly', description: 'Optional. Must match the verified purchase when sent. Also accepted as productId.'),
        new OA\Property(property: 'app_version', type: 'string', nullable: true, example: '1.3.0'),
        new OA\Property(property: 'currency', type: 'string', nullable: true, example: 'USD', description: 'ISO 4217, 3 chars. Informational.'),
        new OA\Property(property: 'withdrawal_consent', type: 'object', nullable: true, description: 'Optional. Also accepted as withdrawalConsent with camelCase keys.', properties: [
        new OA\Property(property: 'given', type: 'boolean'),
        new OA\Property(property: 'shown_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'accepted_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'consent_text', type: 'string'),
        new OA\Property(property: 'version', type: 'integer', minimum: 1),
        ]),
        ]))
    )]
    #[OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 255), description: 'Required by the idempotency.required middleware, e.g. iap-verify:<original transaction id>. Same key + same body replays the original response; same key + different body → 409 IDEMPOTENCY_CONFLICT.')]
    #[OA\Response(
        response: 200,
        description: 'Purchase verified and stored. data is the subscription record (same shape as GET /api/v1/subscription/me); meta.reactivated is true when an ended or cancelled subscription came back.',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', ref: '#/components/schemas/SubscriptionRecord'),
        new OA\Property(property: 'meta', type: 'object', properties: [
        new OA\Property(property: 'reactivated', type: 'boolean', example: false),
        ]),
        ])
    )]
    #[OA\Response(
        response: 409,
        description: 'ERR_SUB_002 — IAP subscription conflict. Mobile branches on error.conflict.kind; existingSubscription is always present. two_stores_active is not kept for replay (it changes once the other subscription ends); the other kinds are.',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'error', type: 'object', properties: [
        new OA\Property(property: 'code', type: 'string', example: 'ERR_SUB_002'),
        new OA\Property(property: 'message', type: 'string', example: 'Already subscribed via different store.'),
        new OA\Property(property: 'conflict', type: 'object', properties: [
        new OA\Property(property: 'kind', type: 'string', enum: ['two_stores_active', 'different_zelta_user', 'family_sharing_unsupported', 'stale_receipt']),
        new OA\Property(property: 'attemptedSource', type: 'string', enum: ['apple_iap', 'google_play']),
        new OA\Property(property: 'existingSubscription', type: 'object', properties: [
        new OA\Property(property: 'source', type: 'string', example: 'google_play'),
        new OA\Property(property: 'currentPeriodEndsAt', type: 'string', format: 'date-time', nullable: true),
        ]),
        ]),
        ]),
        ])
    )]
    #[OA\Response(
        response: 422,
        description: 'ERR_SUB_001 — invalid receipt (store rejected the receipt / unknown product id); also returned for request validation failures',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'error', type: 'object', properties: [
        new OA\Property(property: 'code', type: 'string', example: 'ERR_SUB_001'),
        new OA\Property(property: 'message', type: 'string', example: 'Invalid receipt.'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 503,
        description: 'SERVICE_UNAVAILABLE — the store could not be asked (Google Play outage, 5xx or 429). Says nothing about the purchase; retry with the same Idempotency-Key (never stored). Sent with Retry-After.',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'error', type: 'object', properties: [
        new OA\Property(property: 'code', type: 'string', example: 'SERVICE_UNAVAILABLE'),
        new OA\Property(property: 'message', type: 'string', example: 'The store could not be reached. Try again in a moment.'),
        ]),
        ])
    )]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    #[OA\Response(response: 401, description: 'Unauthenticated')]
    public function verify(IapVerifyRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED']], 401);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var array{
         *     platform: string,
         *     receipt: string,
         *     originalTransactionId?: string|null,
         *     productId?: string|null,
         *     appVersion?: string|null,
         *     currency?: string|null,
         *     withdrawalConsent?: array{
         *         given: bool, shownAt: string, acceptedAt: string,
         *         consentText: string, version: int
         *     }|null
         * } $input
         */
        $input = $validated;

        $result = $this->service->verify(
            user: $user,
            input: $input,
            remoteIp: (string) ($request->ip() ?? '0.0.0.0'),
            userAgent: $request->userAgent(),
        );

        if (($result['code'] ?? null) === IapSubscriptionService::STORE_UNAVAILABLE) {
            // The store could not be asked. Not a registered ERR_* code (the
            // registry holds answers about the request); the open-banking
            // deposit endpoints send the same code. A 5xx is never stored by
            // the idempotency layer, so the app's retry runs again.
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => IapSubscriptionService::STORE_UNAVAILABLE,
                    'message' => 'The store could not be reached. Try again in a moment.',
                ],
            ], 503, ['Retry-After' => '30']);
        }

        if (isset($result['code'])) {
            $context = $result['context'] ?? [];

            $response = ErrorResponse::make($result['code'], null, $context);
            if (($result['noStore'] ?? false) === true) {
                // two_stores_active changes once the other subscription ends.
                $response->headers->set(IdempotencyKey::SKIP_STORE_HEADER, '1');
            }

            return $response;
        }

        /** @var array<string, mixed> $body */
        $body = $result['success'] ?? [];

        return response()->json($body, 200);
    }
}
