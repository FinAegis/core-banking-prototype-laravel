<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sepa;

use App\Domain\Sepa\Payee\PayeeCheckGate;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ErrorResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use OpenApi\Attributes as OA;

final class PayeeCheckController extends Controller
{
    public function __construct(private readonly PayeeCheckGate $checks)
    {
    }

    #[OA\Post(
        path: '/api/v1/sepa/payee-checks',
        operationId: 'v1SepaPayeeChecksStore',
        tags: ['SEPA'],
        summary: 'Check that a payee name belongs to an IBAN',
        description: 'Verification of Payee. Returns result match, close_match, no_match or not_possible. A close match also returns the name the account is held in, as the holder\'s identity document shows it, so the payer can correct it; nothing else about the account is returned. Use it before sending a payment: a payment whose check is not a match needs payee_check_accepted. Limited to 10 checks a minute and 100 a day per user, counted together with the checks made when a payment is sent; a payment past the limits is not stopped but gets not_possible. Many checks of the same IBAN, or of IBANs whose names do not match, also answer not_possible for the rest of the day. Answers 404 while SEPA payments are off.',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['iban', 'name'],
            properties: [
                new OA\Property(property: 'iban', type: 'string', example: 'DE89370400440532013000'),
                new OA\Property(property: 'name', type: 'string', maxLength: 140, example: 'Hans Muster'),
            ],
        )),
    )]
    #[OA\Response(response: 200, description: 'The check result: {success, data: {result, suggested_name}}')]
    #[OA\Response(response: 403, description: 'ERR_SEPA_015: the user has no completed identity check. ERR_SEPA_016: the business details of the user are not checked yet. ERR_SEPA_017: the user has not stated the country where they live. ERR_SEPA_018: European Union rules on Russia close SEPA for this user')]
    #[OA\Response(response: 422, description: 'ERR_SEPA_001: the IBAN is not valid')]
    #[OA\Response(response: 429, description: 'More than 10 checks in a minute or 100 in a day')]
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $input = $request->validate([
            'iban' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:140'],
        ]);

        try {
            $iban = Iban::fromString((string) $input['iban']);
        } catch (InvalidArgumentException) {
            return ErrorResponse::make('ERR_SEPA_001');
        }

        $check = $this->checks->check($user, $iban, trim((string) $input['name']));

        return response()->json(['success' => true, 'data' => $check->toArray()]);
    }
}
