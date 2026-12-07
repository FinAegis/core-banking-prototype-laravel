<?php

/**
 * SubscriptionController — Plan B Slice 1 endpoints.
 *
 * GET    /api/v1/subscription/me           — null-safe; returns free-tier shape on no sub
 * POST   /api/v1/subscription/checkout     — Stripe SetupIntent → Subscription
 * POST   /api/v1/subscription/change-plan  — Stripe-only Cashier swap
 * POST   /api/v1/subscription/cancel       — cancel-at-period-end
 * POST   /api/v1/subscription/reactivate   — clear cancel-at-period-end
 *
 * @see docs/archive/BACKEND_HANDOVER_PLAN_B_REVIEW_DELTAS.md
 */

declare(strict_types=1);

namespace App\Domain\Subscription\Http\Controllers;

use App\Domain\Subscription\Http\Requests\ChangePlanRequest;
use App\Domain\Subscription\Http\Requests\CheckoutRequest;
use App\Domain\Subscription\Services\SubscriptionService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ErrorResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SubscriptionRecord',
    description: 'A Zelta Pro subscription as the app reads it. null means the free plan.',
    properties: [
        new OA\Property(property: 'id', type: 'string', example: '9b2f6c1e-2d0a-4f7e-9a51-3c8d2e7f1a40'),
        new OA\Property(property: 'plan', type: 'string', enum: ['pro_monthly', 'pro_semiannual', 'pro_annual']),
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'cancelled_at_period_end', 'paused', 'payment_failed_in_grace']),
        new OA\Property(property: 'source', type: 'string', enum: ['apple_iap', 'google_play', 'stripe_web']),
        new OA\Property(property: 'current_period_ends_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'cancelled_at_period_end', type: 'boolean', example: false),
        new OA\Property(property: 'paused_until', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'grace_end_date', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'trial_ends_at', type: 'string', format: 'date-time', nullable: true),
    ],
    type: 'object',
    nullable: true,
)]
final class SubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/subscription/me',
        operationId: 'v1SubscriptionMe',
        summary: 'The Zelta Pro subscription of the signed-in user',
        description: 'data is the subscription record (plan pro_monthly|pro_semiannual|pro_annual, status active|cancelled_at_period_end|paused|payment_failed_in_grace, source apple_iap|google_play|stripe_web), or null on the free plan.',
        tags: ['Subscription'],
        security: [['sanctum' => []]],
    )]
    #[OA\Response(
        response: 200,
        description: 'Subscription record, or data null on the free plan',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'data', ref: '#/components/schemas/SubscriptionRecord'),
        ]),
    )]
    #[OA\Response(response: 401, description: 'Unauthenticated')]
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED']], 401);
        }

        return response()->json(['data' => $this->service->read($user)]);
    }

    public function checkout(CheckoutRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED']], 401);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var array{
         *     plan: string,
         *     withdrawalConsent: array{
         *         given: bool, shownAt: string, acceptedAt: string,
         *         consentText: string, version: int
         *     },
         *     successUrl?: string|null,
         *     cancelUrl?: string|null
         * } $input
         */
        $input = $validated;

        $result = $this->service->startCheckout(
            $user,
            $input,
            (string) ($request->ip() ?? '0.0.0.0'),
            $request->userAgent(),
        );

        return $this->renderResult($result, successStatus: 200);
    }

    public function changePlan(ChangePlanRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED']], 401);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $result = $this->service->changePlan($user, ChangePlanRequest::stripePlan((string) $validated['plan']));

        return $this->renderResult($result);
    }

    public function cancel(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED']], 401);
        }

        $result = $this->service->cancel($user);

        return $this->renderResult($result);
    }

    public function reactivate(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED']], 401);
        }

        $result = $this->service->reactivate($user);

        return $this->renderResult($result);
    }

    /**
     * @param array{code?: string, context?: array<string, mixed>, success?: array<string, mixed>} $result
     */
    private function renderResult(array $result, int $successStatus = 200): JsonResponse
    {
        if (isset($result['code'])) {
            $context = $result['context'] ?? [];

            return ErrorResponse::make($result['code'], null, $context);
        }

        $body = $result['success'] ?? [];

        return response()->json($body, $successStatus);
    }
}
