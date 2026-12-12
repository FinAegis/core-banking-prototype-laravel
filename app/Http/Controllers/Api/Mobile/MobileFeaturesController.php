<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Mobile;

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Services\AccountFlagsService;
use App\Domain\AccountProvisioning\Services\FeatureGrants;
use App\Domain\Pricing\Services\PriceList;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * Tells the mobile app, per feature, whether to run the real flow ("live"),
 * show the entry with a "being finished" screen ("preview"), or show nothing
 * ("hidden"). It reads configuration only and never calls a provider.
 */
class MobileFeaturesController extends Controller
{
    public const LIVE = 'live';

    public const PREVIEW = 'preview';

    public const HIDDEN = 'hidden';

    /** Feature keys in the response, in order. */
    public const FEATURES = ['identity_verification', 'bank_transfers', 'zelta_pro'];

    /** Features whose "live" waits for the price list's start date. */
    private const STARTS_WITH_PRICES = ['zelta_pro'];

    public function __construct(
        private readonly AccountFlagsService $accountFlags,
        private readonly PriceList $priceList,
        private readonly FeatureGrants $grants,
    ) {
    }

    #[OA\Get(
        path: '/api/v1/mobile/features',
        operationId: 'mobileFeatureStates',
        summary: 'Feature states for the signed-in user',
        description: 'Per feature: "live" when the operator switched it on (FEATURE_IDENTITY_VERIFICATION, FEATURE_BANK_TRANSFERS, FEATURE_ZELTA_PRO = live; zelta_pro only once PRICING_STARTS_AT has passed and PRICING_NOTICE_AT gave the 30 days of notice the Terms promise; zelta_pro is also live for a user an operator gave early prices, never an app review account), otherwise "preview" for a user on MOBILE_FEATURE_PREVIEW_USER_IDS (never an app review account), otherwise "hidden". Provider credentials are not consulted.',
        tags: ['Mobile'],
        security: [['sanctum' => []]],
    )]
    #[OA\Response(
        response: 200,
        description: 'Feature states',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'data',
                    properties: [
                        new OA\Property(property: 'identity_verification', type: 'string', enum: ['live', 'preview', 'hidden'], example: 'preview'),
                        new OA\Property(property: 'bank_transfers', type: 'string', enum: ['live', 'preview', 'hidden'], example: 'hidden'),
                        new OA\Property(property: 'zelta_pro', type: 'string', enum: ['live', 'preview', 'hidden'], example: 'hidden', description: 'The sale of Zelta Pro. The app treats anything but live as hidden.'),
                    ],
                    type: 'object',
                ),
            ],
        ),
    )]
    #[OA\Response(response: 401, description: 'Unauthenticated')]
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $preview = $this->onPreviewList($user);
        // Zelta Pro is sold only once the prices are in force: the Terms
        // describe it (4.5) only from a notice day that counts.
        $pricesStarted = $this->priceList->pricesInForce();
        $earlyPrices = $this->hasEarlyPrices($user);

        $states = [];
        foreach (self::FEATURES as $feature) {
            $switch = strtolower(trim((string) config("mobile.feature_states.{$feature}", '')));
            $startsWithPrices = in_array($feature, self::STARTS_WITH_PRICES, true);
            $live = ($switch === self::LIVE && ($pricesStarted || ! $startsWithPrices))
                || ($startsWithPrices && $earlyPrices);

            $states[$feature] = match (true) {
                $live    => self::LIVE,
                $preview => self::PREVIEW,
                default  => self::HIDDEN,
            };
        }

        return response()->json(['data' => $states]);
    }

    /**
     * A user an operator gave early prices sees Zelta Pro offered before the
     * start date and whatever FEATURE_ZELTA_PRO says; never an app review
     * account.
     */
    private function hasEarlyPrices(User $user): bool
    {
        return $this->grants->has($user, GrantedFeature::EarlyPrices)
            && ! $this->accountFlags->isActiveReviewAccount($user);
    }

    private function onPreviewList(User $user): bool
    {
        /** @var array<int, string|int> $ids */
        $ids = (array) config('mobile.feature_preview_user_ids', []);

        if (! in_array((string) $user->id, array_map('strval', $ids), true)) {
            return false;
        }

        // An app review account must never see an unfinished feature.
        return ! $this->accountFlags->isActiveReviewAccount($user);
    }
}
