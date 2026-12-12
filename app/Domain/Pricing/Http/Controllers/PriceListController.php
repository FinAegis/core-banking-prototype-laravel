<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Http\Controllers;

use App\Domain\Pricing\Services\PriceList;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * GET /api/v1/pricing: the public price list for the free plan and Zelta Pro.
 * No sign-in; caches may keep it for ten minutes.
 */
final class PriceListController extends Controller
{
    public function __construct(private readonly PriceList $priceList)
    {
    }

    #[OA\Get(
        path: '/api/v1/pricing',
        operationId: 'v1PricingPriceList',
        summary: 'Public price list for the free plan and Zelta Pro',
        description: 'The prices the app shows, in US dollars. Money fields are decimal strings with two decimals ("0.20"); percent fields are strings with one or two decimals ("2.0", "1.75"). free_transfers_per_month is null when transfers are unlimited. topup_fee_percent is what the person pays on a card top-up, and topup_partner_percent is what the card partner takes. On Pro the person pays topup_fee_percent up to topup_fee_cap_monthly in top-ups each calendar month (UTC) and topup_fee_percent_above_cap above it; Zelta pays the card partner the difference. starts_at is the day the prices and the sale of Zelta Pro start (ISO 8601), or null when no date is set. notice_at is the notice day (ISO 8601): from it the Terms show the new prices and zelta.app/prices is served. It is null while unset, or while starts_at is less than 30 days after it. Public; Cache-Control allows ten minutes.',
        tags: ['Pricing'],
    )]
    #[OA\Response(
        response: 200,
        description: 'Price list',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'data', type: 'object', properties: [
                new OA\Property(property: 'version', type: 'integer', example: 1),
                new OA\Property(property: 'currency', type: 'string', example: 'USD'),
                new OA\Property(property: 'free', ref: '#/components/schemas/PriceListPlan'),
                new OA\Property(property: 'pro', ref: '#/components/schemas/PriceListPlan'),
                new OA\Property(property: 'starts_at', type: 'string', format: 'date-time', nullable: true, example: null),
                new OA\Property(property: 'notice_at', type: 'string', format: 'date-time', nullable: true, example: null),
            ]),
        ]),
    )]
    #[OA\Schema(
        schema: 'PriceListPlan',
        properties: [
            new OA\Property(property: 'free_transfers_per_month', type: 'integer', nullable: true, example: 10),
            new OA\Property(property: 'transfer_fee', type: 'string', example: '0.20'),
            new OA\Property(property: 'card_price', type: 'string', example: '9.00'),
            new OA\Property(property: 'card_monthly_fee', type: 'string', example: '1.00'),
            new OA\Property(property: 'topup_fee_percent', type: 'string', example: '2.0'),
            new OA\Property(property: 'topup_partner_percent', type: 'string', example: '1.5'),
            new OA\Property(property: 'topup_fee_cap_monthly', type: 'string', nullable: true, example: '500.00', description: 'Pro: top-ups per month at topup_fee_percent; null on free'),
            new OA\Property(property: 'topup_fee_percent_above_cap', type: 'string', nullable: true, example: '1.5', description: 'Pro: the percent above the monthly cap; null on free'),
            new OA\Property(property: 'bank_fee_percent', type: 'string', example: '1.0'),
        ],
        type: 'object',
    )]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    public function __invoke(): JsonResponse
    {
        return response()
            ->json(['data' => $this->priceList->current()])
            ->setPublic()
            ->setMaxAge(600);
    }
}
