<?php

declare(strict_types=1);

namespace App\Domain\Subscription\Http\Controllers;

use App\Domain\Subscription\Projections\SubscriptionProjection;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * GET /api/v1/me/entitlements: who is on Zelta Pro and what it unlocks.
 */
final class EntitlementsController extends Controller
{
    public function __construct(private readonly SubscriptionProjection $projection)
    {
    }

    #[OA\Get(
        path: '/api/v1/me/entitlements',
        operationId: 'v1MeEntitlements',
        summary: 'Zelta Pro entitlements of the signed-in user',
        description: 'version (1, additive changes only), tier (free|pro), features {analytics_export, priority_support} (both true on Pro), trial_eligible (false once the user had any subscription or their card had a trial), expires_at (period end on Pro, else null), period (monthly|semiannual|annual|null), auto_renew (bool, null on the free plan).',
        tags: ['Subscription'],
        security: [['sanctum' => []]],
    )]
    #[OA\Response(
        response: 200,
        description: 'Entitlements',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'data', type: 'object', properties: [
                new OA\Property(property: 'version', type: 'integer', example: 1),
                new OA\Property(property: 'tier', type: 'string', enum: ['free', 'pro']),
                new OA\Property(property: 'features', type: 'object', properties: [
                    new OA\Property(property: 'analytics_export', type: 'boolean'),
                    new OA\Property(property: 'priority_support', type: 'boolean'),
                ]),
                new OA\Property(property: 'trial_eligible', type: 'boolean'),
                new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true),
                new OA\Property(property: 'period', type: 'string', enum: ['monthly', 'semiannual', 'annual'], nullable: true),
                new OA\Property(property: 'auto_renew', type: 'boolean', nullable: true),
            ]),
        ]),
    )]
    #[OA\Response(response: 401, description: 'Unauthenticated')]
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED']], 401);
        }

        return response()->json(['data' => $this->projection->entitlements($user)]);
    }
}
