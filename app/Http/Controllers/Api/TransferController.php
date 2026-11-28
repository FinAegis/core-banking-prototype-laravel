<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\Transfer;
use App\Domain\Asset\Models\Asset;
use App\Domain\Wallet\Workflows\WalletTransferWorkflow;
use App\Http\Controllers\Concerns\ConvertsMajorUnitAmounts;
use App\Http\Controllers\Controller;
use DB;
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
        new OA\Property(property: 'transfer_uuid', type: 'string', format: 'uuid'),
        new OA\Property(property: 'from_account_uuid', type: 'string', format: 'uuid'),
        new OA\Property(property: 'to_account_uuid', type: 'string', format: 'uuid'),
        new OA\Property(property: 'amount', type: 'string', example: '25.00', description: 'The amount as sent, in major units of the asset.'),
        new OA\Property(property: 'status', type: 'string', example: 'pending'),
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

        try {
            // Use our wallet transfer workflow for all assets
            $workflow = WorkflowStub::make(WalletTransferWorkflow::class);
            $workflow->start($fromUuid, $toUuid, $validated['asset_code'], $amountInMinorUnits);
        } catch (Exception $e) {
            return response()->json(
                [
                    'message' => 'Transfer failed',
                    'error'   => 'TRANSFER_FAILED',
                ],
                422
            );
        }

        // Since we're using event sourcing, we don't have a traditional transfer record
        // Just use the provided data for the response
        $transferUuid = Str::uuid()->toString();

        return response()->json(
            [
                'data' => [
                    'uuid'         => $transferUuid,
                    'status'       => 'pending',
                    'from_account' => $fromAccountUuid,
                    'to_account'   => $toAccountUuid,
                    'amount'       => $validated['amount'],
                    'asset_code'   => $validated['asset_code'],
                    'reference'    => $validated['reference'] ?? $validated['description'] ?? null,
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
    public function show(Request $request, string $uuid): JsonResponse
    {
        // Since transfers are event sourced, we need to query stored_events
        $event = DB::table('stored_events')
            ->where('event_class', 'App\Domain\Account\Events\MoneyTransferred')
            ->where('aggregate_uuid', $uuid)
            ->first();

        // Only a party to the transfer (owner of the sending or receiving
        // account) may read it; anything else is "not found".
        if (! $event || ! $this->userOwnsAnyAccount($request, $this->partyAccountUuids($event))) {
            abort(404, 'Transfer not found');
        }

        $properties = json_decode($event->event_properties, true);

        return response()->json(
            [
                'data' => [
                    'uuid'              => $uuid,
                    'from_account_uuid' => $properties['from_uuid'] ?? null,
                    'to_account_uuid'   => $properties['to_uuid'] ?? null,
                    'amount'            => $properties['money']['amount'] ?? 0,
                    'hash'              => $properties['hash']['hash'] ?? null,
                    'created_at'        => $event->created_at,
                    'updated_at'        => $event->created_at,
                ],
            ]
        );
    }

    /**
     * Get transfer history for an account.
     */
    public function history(Request $request, string $accountUuid): JsonResponse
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

        // Since transfers are event sourced, we need to query stored_events
        $events = DB::table('stored_events')
            ->where('event_class', 'App\Domain\Account\Events\MoneyTransferred')
            ->where(
                function ($query) use ($accountUuid) {
                    // Laravel's JSON path syntax compiles per driver; the raw
                    // `->>` operator is MySQL-only and failed on MariaDB (prod).
                    $query->where('aggregate_uuid', $accountUuid)
                        ->orWhere('event_properties->to_uuid', $accountUuid)
                        ->orWhere('event_properties->from_uuid', $accountUuid);
                }
            )
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        // Transform events to transfer-like format
        $transfers = collect($events->items())->map(
            function ($event) use ($accountUuid) {
                $properties = json_decode($event->event_properties, true);

                return [
                    'uuid'              => $event->aggregate_uuid,
                    'from_account_uuid' => $properties['from_uuid'] ?? $event->aggregate_uuid,
                    'to_account_uuid'   => $properties['to_uuid'] ?? null,
                    'amount'            => $properties['money']['amount'] ?? 0,
                    'direction'         => ($properties['from_uuid'] ?? $event->aggregate_uuid) === $accountUuid ? 'outgoing' : 'incoming',
                    'created_at'        => $event->created_at,
                ];
            }
        );

        return response()->json(
            [
                'data' => $transfers,
                'meta' => [
                    'current_page' => $events->currentPage(),
                    'last_page'    => $events->lastPage(),
                    'per_page'     => $events->perPage(),
                    'total'        => $events->total(),
                ],
            ]
        );
    }

    /**
     * Account uuids that are a party to a stored transfer event: the
     * aggregate itself plus the from/to accounts.
     *
     * @return list<string>
     */
    private function partyAccountUuids(object $event): array
    {
        $properties = json_decode((string) ($event->event_properties ?? ''), true);
        $properties = is_array($properties) ? $properties : [];

        $uuids = [
            (string) ($event->aggregate_uuid ?? ''),
            (string) ($properties['from_uuid'] ?? ''),
            (string) ($properties['to_uuid'] ?? ''),
            (string) ($properties['from']['uuid'] ?? ''),
            (string) ($properties['to']['uuid'] ?? ''),
        ];

        return array_values(array_unique(array_filter($uuids, static fn (string $uuid): bool => $uuid !== '')));
    }

    /**
     * @param  list<string>  $accountUuids
     */
    private function userOwnsAnyAccount(Request $request, array $accountUuids): bool
    {
        $user = $request->user();

        foreach ($accountUuids as $uuid) {
            if (Account::findOwnedBy($uuid, $user) !== null) {
                return true;
            }
        }

        return false;
    }
}
