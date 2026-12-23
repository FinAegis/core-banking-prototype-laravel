<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Ledger\MoneyHistory;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Account\Workflows\DepositAccountWorkflow;
use App\Domain\Account\Workflows\WithdrawAccountWorkflow;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Workflows\AssetDepositWorkflow;
use App\Domain\Asset\Workflows\AssetWithdrawWorkflow;
use App\Http\Controllers\Concerns\ConvertsMajorUnitAmounts;
use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Workflow\WorkflowStub;

class TransactionController extends Controller
{
    use ConvertsMajorUnitAmounts;

        #[OA\Post(
            path: '/api/accounts/{uuid}/deposit',
            operationId: 'depositToAccount',
            tags: ['Transactions'],
            summary: 'Deposit money to an account',
            description: 'Deposits money into a specified account',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', description: 'Account UUID', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            ],
            requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['amount', 'asset_code'], properties: [
            new OA\Property(property: 'amount', type: 'string', format: 'decimal', example: '100.00', description: 'Amount in major units of the asset, for example 100.00 for 100 US dollars. It can have at most as many decimals as the asset has; an amount with more decimals is refused with 422.'),
            new OA\Property(property: 'asset_code', type: 'string', example: 'USD'),
            new OA\Property(property: 'description', type: 'string', example: 'Monthly salary', maxLength: 255),
            ]))
        )]
    #[OA\Response(
        response: 200,
        description: 'Deposit successful',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'account_uuid', type: 'string', format: 'uuid'),
        new OA\Property(property: 'new_balance', type: 'integer', example: 60000),
        new OA\Property(property: 'amount_deposited', type: 'integer', example: 10000),
        new OA\Property(property: 'transaction_type', type: 'string', example: 'deposit'),
        ]),
        new OA\Property(property: 'message', type: 'string', example: 'Deposit successful'),
        ])
    )]
    #[OA\Response(
        response: 422,
        description: 'The account is frozen, or the amount has more decimals than the asset has',
        content: new OA\JsonContent(ref: '#/components/schemas/Error')
    )]
    #[OA\Response(
        response: 404,
        description: 'Account not found',
        content: new OA\JsonContent(ref: '#/components/schemas/Error')
    )]
    public function deposit(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate(
            [
                'amount'      => 'required|numeric|min:0.01',
                'asset_code'  => 'required|string|exists:assets,code',
                'description' => 'sometimes|string|max:255',
            ]
        );

        $account = Account::where('uuid', $uuid)->firstOrFail();

        // Check if user owns this account
        if ($account->user_uuid !== auth()->user()->uuid) {
            return response()->json(
                [
                    'message' => 'Access denied to this account',
                    'error'   => 'FORBIDDEN',
                ],
                403
            );
        }

        if ($account->frozen) {
            return response()->json(
                [
                    'message' => 'Cannot deposit to frozen account',
                    'error'   => 'ACCOUNT_FROZEN',
                ],
                422
            );
        }

        $asset = Asset::where('code', $validated['asset_code'])->firstOrFail();
        $amountInMinorUnits = $this->minorUnitsOrFail($validated['amount'], $asset);

        $accountUuid = new AccountUuid($uuid);

        // Determine which workflow to use based on asset type
        if ($validated['asset_code'] === 'USD') {
            // Legacy workflow for USD
            $money = new Money($amountInMinorUnits);
            $workflow = WorkflowStub::make(DepositAccountWorkflow::class);
            $workflow->start($accountUuid, $money);
        } else {
            // Multi-asset workflow for other assets
            $workflow = WorkflowStub::make(AssetDepositWorkflow::class);
            $workflow->start($accountUuid, $validated['asset_code'], $amountInMinorUnits);
        }

        return response()->json(
            [
                'message' => 'Deposit initiated successfully',
            ]
        );
    }

        #[OA\Post(
            path: '/api/accounts/{uuid}/withdraw',
            operationId: 'withdrawFromAccount',
            tags: ['Transactions'],
            summary: 'Withdraw money from an account',
            description: 'Withdraws money from a specified account',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', description: 'Account UUID', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            ],
            requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['amount', 'asset_code'], properties: [
            new OA\Property(property: 'amount', type: 'string', format: 'decimal', example: '50.00', description: 'Amount in major units of the asset, for example 50.00 for 50 US dollars. It can have at most as many decimals as the asset has; an amount with more decimals is refused with 422.'),
            new OA\Property(property: 'asset_code', type: 'string', example: 'USD'),
            new OA\Property(property: 'description', type: 'string', example: 'ATM withdrawal', maxLength: 255),
            ]))
        )]
    #[OA\Response(
        response: 200,
        description: 'Withdrawal successful',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'account_uuid', type: 'string', format: 'uuid'),
        new OA\Property(property: 'new_balance', type: 'integer', example: 45000),
        new OA\Property(property: 'amount_withdrawn', type: 'integer', example: 5000),
        new OA\Property(property: 'transaction_type', type: 'string', example: 'withdrawal'),
        ]),
        new OA\Property(property: 'message', type: 'string', example: 'Withdrawal successful'),
        ])
    )]
    #[OA\Response(
        response: 422,
        description: 'Insufficient balance, a frozen account, or an amount with more decimals than the asset has',
        content: new OA\JsonContent(ref: '#/components/schemas/Error')
    )]
    #[OA\Response(
        response: 404,
        description: 'Account not found',
        content: new OA\JsonContent(ref: '#/components/schemas/Error')
    )]
    public function withdraw(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate(
            [
                'amount'      => 'required|numeric|min:0.01',
                'asset_code'  => 'required|string|exists:assets,code',
                'description' => 'sometimes|string|max:255',
            ]
        );

        $account = Account::where('uuid', $uuid)->firstOrFail();

        // Check if user owns this account
        if ($account->user_uuid !== auth()->user()->uuid) {
            return response()->json(
                [
                    'message' => 'Access denied to this account',
                    'error'   => 'FORBIDDEN',
                ],
                403
            );
        }

        if ($account->frozen) {
            return response()->json(
                [
                    'message' => 'Cannot withdraw from frozen account',
                    'error'   => 'ACCOUNT_FROZEN',
                ],
                422
            );
        }

        $asset = Asset::where('code', $validated['asset_code'])->firstOrFail();
        $amountInMinorUnits = $this->minorUnitsOrFail($validated['amount'], $asset);

        // Check sufficient balance
        $balance = $account->getBalance($validated['asset_code']);

        if ($balance < $amountInMinorUnits) {
            return response()->json(
                [
                    'message' => 'Insufficient balance',
                    'errors'  => [
                        'amount' => ['Insufficient balance'],
                    ],
                ],
                422
            );
        }

        $accountUuid = new AccountUuid($uuid);

        try {
            // Determine which workflow to use based on asset type
            if ($validated['asset_code'] === 'USD') {
                // Legacy workflow for USD
                $money = new Money($amountInMinorUnits);
                $workflow = WorkflowStub::make(WithdrawAccountWorkflow::class);
                $workflow->start($accountUuid, $money);
            } else {
                // Multi-asset workflow for other assets
                $workflow = WorkflowStub::make(AssetWithdrawWorkflow::class);
                $workflow->start($accountUuid, $validated['asset_code'], $amountInMinorUnits);
            }
        } catch (Exception $e) {
            return response()->json(
                [
                    'message' => 'Withdrawal failed',
                    'error'   => 'WITHDRAWAL_FAILED',
                ],
                422
            );
        }

        return response()->json(
            [
                'message' => 'Withdrawal initiated successfully',
            ]
        );
    }

        #[OA\Get(
            path: '/api/accounts/{uuid}/transactions',
            operationId: 'getAccountTransactions',
            tags: ['Transactions'],
            summary: 'Get transaction history for an account',
            description: 'Returns the movements of money on the account, newest first',
            security: [['sanctum' => []]],
            parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', description: 'Account UUID', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'type', in: 'query', description: 'Filter by transaction type', required: false, schema: new OA\Schema(type: 'string', enum: ['credit', 'debit'])),
            new OA\Parameter(name: 'asset_code', in: 'query', description: 'Filter by asset code', required: false, schema: new OA\Schema(type: 'string', example: 'USD')),
            new OA\Parameter(name: 'per_page', in: 'query', description: 'Items per page', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
            ]
        )]
    #[OA\Response(
        response: 200,
        description: 'Transaction history retrieved successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Transaction')),
        new OA\Property(property: 'meta', type: 'object'),
        ])
    )]
    #[OA\Response(
        response: 403,
        description: 'The account belongs to another user',
        content: new OA\JsonContent(ref: '#/components/schemas/Error')
    )]
    #[OA\Response(
        response: 404,
        description: 'Account not found',
        content: new OA\JsonContent(ref: '#/components/schemas/Error')
    )]
    public function history(Request $request, MoneyHistory $history, string $uuid): JsonResponse
    {
        $validated = $request->validate(
            [
                'type'       => 'sometimes|string|in:credit,debit',
                'asset_code' => 'sometimes|string|max:10',
                'per_page'   => 'sometimes|integer|min:1|max:100',
            ]
        );

        $account = Account::where('uuid', $uuid)->firstOrFail();

        // Only the account owner may read its history (same response as
        // deposit/withdraw).
        if (! $account->isOwnedBy($request->user())) {
            return response()->json(
                [
                    'message' => 'Access denied to this account',
                    'error'   => 'FORBIDDEN',
                ],
                403
            );
        }

        $query = $history->ofAccount($account->uuid);

        if (isset($validated['type'])) {
            $query->whereIn('type', $validated['type'] === 'credit' ? MoneyHistory::INCOMING : MoneyHistory::OUTGOING);
        }

        if (isset($validated['asset_code'])) {
            $query->where('asset_code', $validated['asset_code']);
        }

        $rows = $query->paginate($validated['per_page'] ?? 50);

        $transactions = collect($rows->items())->map(
            fn (TransactionProjection $row): array => [
                'id'           => $row->uuid,
                'account_uuid' => $row->account_uuid,
                'type'         => in_array($row->type, MoneyHistory::INCOMING, true) ? 'credit' : 'debit',
                'amount'       => $row->amount,
                'asset_code'   => $row->asset_code,
                'description'  => $this->historyLabel($row),
                'hash'         => $row->hash,
                'created_at'   => $row->created_at?->toIso8601String(),
                'metadata'     => $row->related_account_uuid === null ? [] : [
                    'to_account'   => MoneyHistory::payeeUuid($row),
                    'from_account' => MoneyHistory::payerUuid($row),
                ],
            ]
        );

        return response()->json(
            [
                'data' => $transactions,
                'meta' => [
                    'current_page' => $rows->currentPage(),
                    'last_page'    => $rows->lastPage(),
                    'per_page'     => $rows->perPage(),
                    'total'        => $rows->total(),
                    'account_uuid' => $uuid,
                ],
            ]
        );
    }

    private function historyLabel(TransactionProjection $row): string
    {
        return match (true) {
            $row->type === 'deposit'            => 'Deposit',
            $row->type === 'withdrawal'         => 'Withdrawal',
            $row->related_account_uuid === null => 'Conversion',
            default                             => 'Transfer',
        };
    }
}
