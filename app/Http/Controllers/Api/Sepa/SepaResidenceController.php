<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sepa;

use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Services\RussiaMeasures;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ErrorResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * The customer states the country where they live, once, before SEPA opens
 * (Council Regulation (EU) No 833/2014, Article 5b; RussiaMeasures).
 */
final class SepaResidenceController extends Controller
{
    public function __construct(private readonly RussiaMeasures $russia)
    {
    }

    #[OA\Post(
        path: '/api/v1/sepa/residence',
        operationId: 'v1SepaResidence',
        tags: ['SEPA'],
        summary: 'State the country where the customer lives',
        description: 'SEPA answers 403 with ERR_SEPA_017 until the customer has stated the country where they live. Send it once as a two-letter code. The same country again succeeds. Another country is refused with ERR_SEPA_019, and support changes it. Answers 404 while SEPA payments are off.',
        security: [['sanctum' => []]],
    )]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['country'], properties: [
        new OA\Property(property: 'country', type: 'string', example: 'LT', description: 'The two-letter code of the country where the customer lives'),
    ]))]
    #[OA\Response(response: 200, description: 'The country on record: {residence_country}')]
    #[OA\Response(response: 422, description: 'The country is not a two-letter code, or ERR_SEPA_019 when another country is already on record')]
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate(['country' => ['required', 'string', 'regex:/^[A-Za-z]{2}$/']]);
        $user = $request->user();
        if (! $user instanceof User) {
            return ErrorResponse::make('ERR_SEPA_006');
        }

        try {
            $declaration = $this->russia->declare($user, (string) $input['country']);
        } catch (SepaPaymentRefused $e) {
            return ErrorResponse::make($e->errorCode);
        }

        return response()->json(['success' => true, 'data' => ['residence_country' => $declaration->residence_country]]);
    }
}
