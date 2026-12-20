<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sepa;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ErrorResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

final class SepaAccountController extends Controller
{
    public function __construct(private readonly IbanAllocator $ibans)
    {
    }

    #[OA\Get(
        path: '/api/v1/sepa/account',
        operationId: 'v1SepaAccount',
        tags: ['SEPA'],
        summary: 'The IBAN and BIC of an account',
        description: 'Returns {iban, bic, account_uuid}. Other banks send euro to this IBAN. The IBAN is given out on the first call and never changes. Answers 404 while SEPA payments are off, and 403 to a user without a completed identity check.',
        security: [['sanctum' => []]],
    )]
    #[OA\Parameter(name: 'account_uuid', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'The account IBAN')]
    #[OA\Response(response: 403, description: 'ERR_SEPA_015: the user has no completed identity check. ERR_SEPA_016: the business details of the user are not checked yet. ERR_SEPA_017: the user has not stated the country where they live. ERR_SEPA_018: European Union rules on Russia close SEPA for this user')]
    #[OA\Response(response: 404, description: 'ERR_SEPA_006: the account was not found')]
    public function show(Request $request): JsonResponse
    {
        $input = $request->validate(['account_uuid' => ['required', 'uuid']]);
        $user = $request->user();
        if (! $user instanceof User) {
            return ErrorResponse::make('ERR_SEPA_006');
        }

        $account = Account::query()->withoutGlobalScopes()->where('uuid', (string) $input['account_uuid'])->first();
        if (! $account instanceof Account || $account->user_uuid !== $user->uuid) {
            return ErrorResponse::make('ERR_SEPA_006');
        }

        return response()->json(['success' => true, 'data' => [
            'iban'         => $this->ibans->forAccount($account)->value(),
            'bic'          => (string) config('sepa.participant_bic', ''),
            'account_uuid' => $account->uuid,
        ]]);
    }
}
