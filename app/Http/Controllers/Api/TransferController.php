<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\Ledger\MoneyHistory;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Models\Asset;
use App\Domain\Wallet\Workflows\WalletTransferWorkflow;
use App\Http\Controllers\Concerns\ConvertsMajorUnitAmounts;
use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Workflow\WorkflowStub;

class TransferController extends Controller
{
    use ConvertsMajorUnitAmounts;

        #[OA\Post(
            path: '/api/transfers',
            operationId: 'createTransfer',
            tags: ['Transfers'],
            summary: 'Create a money transfer',
            description: 'Transfers money from one account to another. Send an Idempotency-Key header to make a retry safe: a repeat with the same key and the same body returns the first response and does not move money again.',
            security: [['sanctum' => []]],
            parameters: [
                new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: false, description: 'A key you choose for this transfer, such as a UUID. Send the same key when you retry the same transfer. The server keeps it for 24 hours.', schema: new OA\Schema(type: 'string', minLength: 16, maxLength: 64, example: '7f1c2a9e-4b1d-4c8e-9a51-2d3f6b7e8c90')),
            ],
            requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['from_account_uuid', 'to_account_uuid', 'amount', 'asset_code'], properties: [
            new OA\Property(property: 'from_account_uuid', type: 'string', format: 'uuid', example: '550e8400-e29b-41d4-a716-446655440000'),
            new OA\Property(property: 'to_account_uuid', type: 'string', format: 'uuid', example: '660e8400-e29b-41d4-a716-446655440000'),
            new OA\Property(property: 'amount', type: 'string', format: 'decimal', example: '25.00', description: 'Amount in major units of the asset, for example 25.00 for 25 US dollars. It can have at most as many decimals as the asset has; an amount with more decimals is refused with 422.'),
            new OA\Property(property: 'asset_code', type: 'string', example: 'USD'),
            new OA\Property(property: 'description', type: 'string', example: 'Payment for services', maxLength: 255),
            ]))
        )]
    #[OA\Response(
        response: 201,
        description: 'Transfer initiated successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'uuid', type: 'string', format: 'uuid', description: 'The identifier of the transfer. GET /api/transfers/{uuid} finds the transfer as soon as it is booked, and answers 404 until then.'),
        new OA\Property(property: 'status', type: 'string', example: 'pending'),
        new OA\Property(property: 'from_account', type: 'string', format: 'uuid'),
        new OA\Property(property: 'to_account', type: 'string', format: 'uuid'),
        new OA\Property(property: 'amount', type: 'string', example: '25.00', description: 'The amount as sent, in major units of the asset.'),
        new OA\Property(property: 'asset_code', type: 'string', example: 'USD'),
        new OA\Property(property: 'reference', type: 'string', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        ]),
        new OA\Property(property: 'message', type: 'string', example: 'Transfer initiated successfully'),
        ])
    )]
    #[OA\Response(
        response: 400,
        description: 'The Idempotency-Key header has an invalid format. It must be a UUID or 16 to 64 letters, digits, dashes or underscores.'
    )]
    #[OA\Response(
        response: 409,
        description: 'The Idempotency-Key was already used with a different body, or a request with the same key is still running.'
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation error or business rule violation, for example an amount with more decimals than the asset has',
        content: new OA\JsonContent(ref: '#/components/schemas/Error')
    )]
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(
            [
                'from_account_uuid' => 'sometimes|uuid|exists:accounts,uuid',
                'to_account_uuid'   => 'sometimes|uuid|exists:accounts,uuid|different:from_account_uuid',
                'from_account'      => 'sometimes|uuid|exists:accounts,uuid',
                'to_account'        => 'sometimes|uuid|exists:accounts,uuid|different:from_account',
                'amount'            => 'required|numeric|min:0.01',
                'asset_code'        => 'required|string|exists:assets,code',
                'reference'         => 'sometimes|string|max:255',
                'description'       => 'sometimes|string|max:255',
            ]
        );

        // Support both field name formats for backward compatibility
        $fromAccountUuid = $validated['from_account_uuid'] ?? $validated['from_account'] ?? null;
        $toAccountUuid = $validated['to_account_uuid'] ?? $validated['to_account'] ?? null;

        if (! $fromAccountUuid || ! $toAccountUuid) {
            return response()->json(
                [
                    'message' => 'Both from and to account UUIDs are required',
                    'errors'  => [
                        'from_account_uuid' => $fromAccountUuid ? [] : ['The from account uuid field is required.'],
                        'to_account_uuid'   => $toAccountUuid ? [] : ['The to account uuid field is required.'],
                    ],
                ],
                422
            );
        }

        $fromAccount = Account::where('uuid', $fromAccountUuid)->first();
        $toAccount = Account::where('uuid', $toAccountUuid)->first();

        // Check authorization - user must own the from account
        if ($fromAccount && $fromAccount->user_uuid !== $request->user()->uuid) {
            return response()->json(
                [
                    'message' => 'Unauthorized: You can only transfer from your own accounts',
                    'error'   => 'UNAUTHORIZED_TRANSFER',
                ],
                403
            );
        }

        if ($fromAccount && $fromAccount->frozen) {
            return response()->json(
                [
                    'message' => 'Cannot transfer from frozen account',
                    'error'   => 'SOURCE_ACCOUNT_FROZEN',
                ],
                422
            );
        }

        if ($toAccount && $toAccount->frozen) {
            return response()->json(
                [
                    'message' => 'Cannot transfer to frozen account',
                    'error'   => 'DESTINATION_ACCOUNT_FROZEN',
                ],
                422
            );
        }

        $asset = Asset::where('code', $validated['asset_code'])->firstOrFail();
        $amountInMinorUnits = $this->minorUnitsOrFail($validated['amount'], $asset);

        // The account's stream is the truth for what it holds; the transfer
        // itself checks again when it posts.
        $fromBalance = AssetTransactionAggregate::retrieve($fromAccountUuid)->getBalance($validated['asset_code']);

        if ($fromBalance < $amountInMinorUnits) {
            return response()->json(
                [
                    'message'          => 'Insufficient funds',
                    'error'            => 'INSUFFICIENT_FUNDS',
                    'current_balance'  => $fromBalance,
                    'requested_amount' => $amountInMinorUnits,
                ],
                422
            );
        }

        $fromUuid = new AccountUuid($fromAccountUuid);
        $toUuid = new AccountUuid($toAccountUuid);

        // The transfer is booked under this identifier, so the caller can read it.
        $transferUuid = Str::uuid()->toString();
        $reference = $validated['reference'] ?? $validated['description'] ?? null;

        try {
            // Use our wallet transfer workflow for all assets
            $workflow = WorkflowStub::make(WalletTransferWorkflow::class);
            $workflow->start($fromUuid, $toUuid, $validated['asset_code'], $amountInMinorUnits, $reference, $transferUuid);
        } catch (Exception $e) {
            return response()->json(
                [
                    'message' => 'Transfer failed',
                    'error'   => 'TRANSFER_FAILED',
                ],
                422
            );
        }

        return response()->json(
            [
                'data' => [
                    'uuid'         => $transferUuid,
                    'status'       => 'pending',
                    'from_account' => $fromAccountUuid,
                    'to_account'   => $toAccountUuid,
                    'amount'       => $validated['amount'],
                    'asset_code'   => $validated['asset_code'],
                    'reference'    => $reference,
                    'created_at'   => now()->toISOString(),
                ],
                'message' => 'Transfer initiated successfully',
            ],
            201
        );
    }

    /**
     * Get transfer details.
     */
    public function show(Request $request, MoneyHistory $history, string $uuid): JsonResponse
    {
        $transfer = $history->transfer($uuid);

        // Only a party to the transfer (owner of the sending or receiving
        // account) may read it; anything else is "not found".
        if ($transfer === null || ! $this->userIsParty($request, $transfer)) {
            abort(404, 'Transfer not found');
        }

        return response()->json(
            [
                'data' => [
                    'uuid'              => $uuid,
                    'from_account_uuid' => MoneyHistory::payerUuid($transfer),
                    'to_account_uuid'   => MoneyHistory::payeeUuid($transfer),
                    'amount'            => $transfer->amount,
                    'asset_code'        => $transfer->asset_code,
                    'hash'              => $transfer->hash,
                    'created_at'        => $transfer->created_at?->toIso8601String(),
                    'updated_at'        => $transfer->created_at?->toIso8601String(),
                ],
            ]
        );
    }

    /**
     * Get transfer history for an account.
     */
    public function history(Request $request, MoneyHistory $history, string $accountUuid): JsonResponse
    {
        $account = Account::where('uuid', $accountUuid)->firstOrFail();

        // Only the account owner may read its transfer history.
        if (! $account->isOwnedBy($request->user())) {
            return response()->json(
                [
                    'message' => 'Access denied to this account',
                    'error'   => 'FORBIDDEN',
                ],
                403
            );
        }

        $rows = $history->transfersOf($account->uuid)->paginate(50);

        $transfers = collect($rows->items())->map(
            fn (TransactionProjection $row): array => [
                'uuid'              => $row->transaction_group_uuid,
                'from_account_uuid' => MoneyHistory::payerUuid($row),
                'to_account_uuid'   => MoneyHistory::payeeUuid($row),
                'amount'            => $row->amount,
                'asset_code'        => $row->asset_code,
                'direction'         => $row->type === 'transfer_out' ? 'outgoing' : 'incoming',
                'created_at'        => $row->created_at?->toIso8601String(),
            ]
        );

        return response()->json(
            [
                'data' => $transfers,
                'meta' => [
                    'current_page' => $rows->currentPage(),
                    'last_page'    => $rows->lastPage(),
                    'per_page'     => $rows->perPage(),
                    'total'        => $rows->total(),
                ],
            ]
        );
    }

    private function userIsParty(Request $request, TransactionProjection $transfer): bool
    {
        foreach ([$transfer->account_uuid, $transfer->related_account_uuid] as $uuid) {
            if ($uuid !== null && Account::findOwnedBy($uuid, $request->user()) !== null) {
                return true;
            }
        }

        return false;
    }
}
