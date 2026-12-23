<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BIAN;

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Ledger\MoneyHistory;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Workflows\AssetTransferWorkflow;
use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Workflow\WorkflowStub;

/**
 * BIAN-compliant Payment Initiation Service Domain Controller.
 *
 * Service Domain: Payment Initiation
 * Functional Pattern: Transact
 * Asset Type: Payment Transaction
 */
#[OA\Tag(
    name: 'BIAN',
    description: 'BIAN-compliant banking service operations'
)]
class PaymentInitiationController extends Controller
{
    /**
     * Initiate a new payment transaction.
     *
     * BIAN Operation: Initiate
     * HTTP Method: POST
     * Path: /payment-initiation/{cr-reference-id}/initiate
     */
    #[OA\Post(
        path: '/api/bian/payment-initiation/initiate',
        operationId: 'initiatePayment',
        tags: ['BIAN'],
        summary: 'Initiate new payment transaction',
        description: 'Creates a new payment transaction following BIAN Payment Initiation standards',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['payerReference', 'payeeReference', 'paymentAmount', 'paymentType'], properties: [
        new OA\Property(property: 'payerReference', type: 'string', format: 'uuid', description: 'Payer account UUID'),
        new OA\Property(property: 'payeeReference', type: 'string', format: 'uuid', description: 'Payee account UUID'),
        new OA\Property(property: 'paymentAmount', type: 'integer', minimum: 1, description: 'Payment amount in cents'),
        new OA\Property(property: 'paymentCurrency', type: 'string', pattern: '^[A-Z]{3}$', default: 'USD'),
        new OA\Property(property: 'paymentPurpose', type: 'string', maxLength: 500),
        new OA\Property(property: 'paymentType', type: 'string', enum: ['internal', 'external', 'instant', 'scheduled']),
        new OA\Property(property: 'valueDate', type: 'string', format: 'date', description: 'For scheduled payments'),
        ]))
    )]
    #[OA\Response(
        response: 201,
        description: 'Payment initiated successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'paymentInitiationTransaction', type: 'object', properties: [
        new OA\Property(property: 'crReferenceId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'paymentStatus', type: 'string', enum: ['completed', 'scheduled', 'failed']),
        new OA\Property(property: 'paymentDetails', type: 'object', properties: [
        new OA\Property(property: 'payerReference', type: 'string'),
        new OA\Property(property: 'payerName', type: 'string'),
        new OA\Property(property: 'payeeReference', type: 'string'),
        new OA\Property(property: 'payeeName', type: 'string'),
        new OA\Property(property: 'paymentAmount', type: 'integer'),
        new OA\Property(property: 'paymentCurrency', type: 'string'),
        new OA\Property(property: 'paymentPurpose', type: 'string', nullable: true),
        new OA\Property(property: 'paymentType', type: 'string'),
        ]),
        new OA\Property(property: 'paymentSchedule', type: 'object', properties: [
        new OA\Property(property: 'initiationDate', type: 'string', format: 'date-time'),
        new OA\Property(property: 'valueDate', type: 'string', format: 'date'),
        ]),
        new OA\Property(property: 'balanceAfterPayment', type: 'object', properties: [
        new OA\Property(property: 'payerBalance', type: 'integer'),
        new OA\Property(property: 'payeeBalance', type: 'integer'),
        ]),
        ]),
        ])
    )]
    #[OA\Response(
        response: 422,
        description: 'Insufficient funds or validation error',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'paymentInitiationTransaction', type: 'object', properties: [
        new OA\Property(property: 'paymentStatus', type: 'string', example: 'rejected'),
        new OA\Property(property: 'statusReason', type: 'string'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function initiate(Request $request): JsonResponse
    {
        $validated = $request->validate(
            [
                'payerReference'  => 'required|uuid|exists:accounts,uuid',
                'payeeReference'  => 'required|uuid|exists:accounts,uuid|different:payerReference',
                'paymentAmount'   => 'required|integer|min:1',
                'paymentCurrency' => 'sometimes|string|size:3',
                'paymentPurpose'  => 'sometimes|string|max:500',
                'paymentType'     => 'required|in:internal,external,instant,scheduled',
                'valueDate'       => 'sometimes|date|after_or_equal:today',
            ]
        );

        // Validate payer has sufficient funds
        $payerAccount = Account::where('uuid', $validated['payerReference'])->first();
        $payeeAccount = Account::where('uuid', $validated['payeeReference'])->first();

        // Only the owner of the payer account may initiate a payment from it.
        if ($payerAccount === null || ! $payerAccount->isOwnedBy(Auth::user())) {
            return $this->forbidden();
        }

        // For backward compatibility, use USD balance
        $payerBalance = $payerAccount->getBalance('USD');

        if ($payerBalance < $validated['paymentAmount']) {
            return response()->json(
                [
                    'paymentInitiationTransaction' => [
                        'crReferenceId'         => Str::uuid()->toString(),
                        'paymentStatus'         => 'rejected',
                        'statusReason'          => 'Insufficient funds',
                        'payerAvailableBalance' => $payerBalance,
                        'requestedAmount'       => $validated['paymentAmount'],
                    ],
                ],
                422
            );
        }

        // Generate Control Record Reference ID
        $crReferenceId = Str::uuid()->toString();

        // Execute payment if immediate
        if ($validated['paymentType'] !== 'scheduled' || ! isset($validated['valueDate'])) {
            $fromUuid = new AccountUuid($validated['payerReference']);
            $toUuid = new AccountUuid($validated['payeeReference']);
            $money = new Money($validated['paymentAmount']);

            try {
                $workflow = WorkflowStub::make(AssetTransferWorkflow::class);
                $workflow->start(
                    $fromUuid,
                    $toUuid,
                    'USD', // assetCode
                    $validated['paymentAmount'], // amount as integer
                    $validated['paymentPurpose'] ?? 'BIAN Payment Initiation',
                    $crReferenceId
                );
                $status = 'completed';
            } catch (Exception $e) {
                $status = 'failed';
            }
        } else {
            $status = 'scheduled';
        }

        $payerAccount->refresh();
        $payeeAccount->refresh();

        return response()->json(
            [
                'paymentInitiationTransaction' => [
                    'crReferenceId'  => $crReferenceId,
                    'paymentStatus'  => $status,
                    'paymentDetails' => [
                        'payerReference'  => $validated['payerReference'],
                        'payerName'       => $payerAccount->name,
                        'payeeReference'  => $validated['payeeReference'],
                        'payeeName'       => $payeeAccount->name,
                        'paymentAmount'   => $validated['paymentAmount'],
                        'paymentCurrency' => $validated['paymentCurrency'] ?? 'USD',
                        'paymentPurpose'  => $validated['paymentPurpose'] ?? null,
                        'paymentType'     => $validated['paymentType'],
                    ],
                    'paymentSchedule' => [
                        'initiationDate' => now()->toIso8601String(),
                        'valueDate'      => $validated['valueDate'] ?? now()->toDateString(),
                    ],
                    'balanceAfterPayment' => [
                        'payerBalance' => $payerAccount->getBalance('USD'),
                        'payeeBalance' => $payeeAccount->getBalance('USD'),
                    ],
                ],
            ],
            201
        );
    }

    /**
     * Update a payment transaction.
     *
     * BIAN Operation: Update
     * HTTP Method: PUT
     * Path: /payment-initiation/{cr-reference-id}/update
     */
    #[OA\Put(
        path: '/api/bian/payment-initiation/{crReferenceId}/update',
        operationId: 'updatePayment',
        tags: ['BIAN'],
        summary: 'Update payment transaction',
        description: 'Updates the status of a payment transaction (cancel, suspend, resume)',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'crReferenceId', in: 'path', required: true, description: 'Control Record Reference ID', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['paymentStatus', 'statusReason'], properties: [
        new OA\Property(property: 'paymentStatus', type: 'string', enum: ['cancelled', 'suspended', 'resumed']),
        new OA\Property(property: 'statusReason', type: 'string', maxLength: 500),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Payment updated successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'paymentInitiationTransaction', type: 'object', properties: [
        new OA\Property(property: 'crReferenceId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'updateAction', type: 'string'),
        new OA\Property(property: 'updateReason', type: 'string'),
        new OA\Property(property: 'updateStatus', type: 'string', example: 'successful'),
        new OA\Property(property: 'updateDateTime', type: 'string', format: 'date-time'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Payment transaction not found'
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation error'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function update(Request $request, string $crReferenceId): JsonResponse
    {
        $validated = $request->validate(
            [
                'paymentStatus' => 'required|in:cancelled,suspended,resumed',
                'statusReason'  => 'required|string|max:500',
            ]
        );

        // In a real implementation, this would update the payment record
        // For now, we'll return a simulated response
        return response()->json(
            [
                'paymentInitiationTransaction' => [
                    'crReferenceId'  => $crReferenceId,
                    'updateAction'   => $validated['paymentStatus'],
                    'updateReason'   => $validated['statusReason'],
                    'updateStatus'   => 'successful',
                    'updateDateTime' => now()->toIso8601String(),
                ],
            ]
        );
    }

    /**
     * Retrieve payment transaction details.
     *
     * BIAN Operation: Retrieve
     * HTTP Method: GET
     * Path: /payment-initiation/{cr-reference-id}/retrieve
     */
    #[OA\Get(
        path: '/api/bian/payment-initiation/{crReferenceId}/retrieve',
        operationId: 'retrievePayment',
        tags: ['BIAN'],
        summary: 'Retrieve payment details',
        description: 'Retrieves the details of a specific payment transaction',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'crReferenceId', in: 'path', required: true, description: 'Control Record Reference ID', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Payment details retrieved successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'paymentInitiationTransaction', type: 'object', properties: [
        new OA\Property(property: 'crReferenceId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'paymentStatus', type: 'string'),
        new OA\Property(property: 'paymentDetails', type: 'object', properties: [
        new OA\Property(property: 'payerReference', type: 'string'),
        new OA\Property(property: 'payeeReference', type: 'string'),
        new OA\Property(property: 'paymentAmount', type: 'integer'),
        new OA\Property(property: 'paymentCurrency', type: 'string'),
        ]),
        new OA\Property(property: 'paymentSchedule', type: 'object', properties: [
        new OA\Property(property: 'initiationDate', type: 'string', format: 'date-time'),
        new OA\Property(property: 'completionDate', type: 'string', format: 'date-time'),
        ]),
        new OA\Property(property: 'paymentReference', type: 'string', nullable: true),
        ]),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Payment transaction not found'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function retrieve(MoneyHistory $history, string $crReferenceId): JsonResponse
    {
        $payment = $history->transfer($crReferenceId);

        // Only parties to the payment may read it; anything else is "not found".
        if ($payment === null || ! $this->userIsParty($payment)) {
            abort(404, 'Payment transaction not found');
        }

        return response()->json(
            [
                'paymentInitiationTransaction' => [
                    'crReferenceId'  => $crReferenceId,
                    'paymentStatus'  => 'completed',
                    'paymentDetails' => [
                        'payerReference'  => MoneyHistory::payerUuid($payment),
                        'payeeReference'  => MoneyHistory::payeeUuid($payment),
                        'paymentAmount'   => $payment->amount,
                        'paymentCurrency' => $payment->asset_code,
                    ],
                    'paymentSchedule' => [
                        'initiationDate' => $payment->created_at?->toIso8601String(),
                        'completionDate' => $payment->created_at?->toIso8601String(),
                    ],
                    'paymentReference' => $payment->hash,
                ],
            ]
        );
    }

    /**
     * Execute payment transaction.
     *
     * BIAN Operation: Execute
     * HTTP Method: POST
     * Path: /payment-initiation/{cr-reference-id}/execute
     */
    #[OA\Post(
        path: '/api/bian/payment-initiation/{crReferenceId}/execute',
        operationId: 'executePayment',
        tags: ['BIAN'],
        summary: 'Execute payment transaction',
        description: 'Executes a scheduled or pending payment transaction',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'crReferenceId', in: 'path', required: true, description: 'Control Record Reference ID', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['executionMode'], properties: [
        new OA\Property(property: 'executionMode', type: 'string', enum: ['immediate', 'retry', 'force']),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Payment executed successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'paymentExecutionRecord', type: 'object', properties: [
        new OA\Property(property: 'crReferenceId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'executionMode', type: 'string'),
        new OA\Property(property: 'executionStatus', type: 'string', example: 'completed'),
        new OA\Property(property: 'executionDateTime', type: 'string', format: 'date-time'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Payment transaction not found'
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation error'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function execute(Request $request, string $crReferenceId): JsonResponse
    {
        $validated = $request->validate(
            [
                'executionMode' => 'required|in:immediate,retry,force',
            ]
        );

        // In a real implementation, this would execute a scheduled/pending payment
        return response()->json(
            [
                'paymentExecutionRecord' => [
                    'crReferenceId'     => $crReferenceId,
                    'executionMode'     => $validated['executionMode'],
                    'executionStatus'   => 'completed',
                    'executionDateTime' => now()->toIso8601String(),
                ],
            ]
        );
    }

    /**
     * Request payment status.
     *
     * BIAN Operation: Request
     * Behavior Qualifier: PaymentStatus
     * HTTP Method: POST
     * Path: /payment-initiation/{cr-reference-id}/payment-status/{bq-reference-id}/request
     */
    #[OA\Post(
        path: '/api/bian/payment-initiation/{crReferenceId}/payment-status/request',
        operationId: 'requestPaymentStatus',
        tags: ['BIAN'],
        summary: 'Request payment status',
        description: 'Requests the current status of a payment transaction',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'crReferenceId', in: 'path', required: true, description: 'Control Record Reference ID', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Payment status retrieved successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'paymentStatusRecord', type: 'object', properties: [
        new OA\Property(property: 'crReferenceId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'bqReferenceId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'paymentStatus', type: 'string', enum: ['not_found', 'completed']),
        new OA\Property(property: 'statusCheckDateTime', type: 'string', format: 'date-time'),
        new OA\Property(property: 'eventCount', type: 'integer'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function requestPaymentStatus(MoneyHistory $history, string $crReferenceId): JsonResponse
    {
        // A payment between accounts the caller does not own is reported
        // exactly like an unknown reference.
        $payment = $history->transfer($crReferenceId);
        $booked = $payment !== null && $this->userIsParty($payment);
        $status = $booked ? 'completed' : 'not_found';

        return response()->json(
            [
                'paymentStatusRecord' => [
                    'crReferenceId'       => $crReferenceId,
                    'bqReferenceId'       => Str::uuid()->toString(),
                    'paymentStatus'       => $status,
                    'statusCheckDateTime' => now()->toIso8601String(),
                    'eventCount'          => $booked ? 1 : 0,
                ],
            ]
        );
    }

    /**
     * Retrieve payment history.
     *
     * BIAN Operation: Retrieve
     * Behavior Qualifier: PaymentHistory
     * HTTP Method: GET
     * Path: /payment-initiation/{cr-reference-id}/payment-history/{bq-reference-id}/retrieve
     */
    #[OA\Get(
        path: '/api/bian/payment-initiation/{accountReference}/payment-history/retrieve',
        operationId: 'retrievePaymentHistory',
        tags: ['BIAN'],
        summary: 'Retrieve payment history',
        description: 'Retrieves the payment history for a specific account',
        security: [['sanctum' => []]],
        parameters: [
        new OA\Parameter(name: 'accountReference', in: 'path', required: true, description: 'Account UUID reference', schema: new OA\Schema(type: 'string', format: 'uuid')),
        new OA\Parameter(name: 'fromDate', in: 'query', required: false, description: 'Start date for payment history', schema: new OA\Schema(type: 'string', format: 'date')),
        new OA\Parameter(name: 'toDate', in: 'query', required: false, description: 'End date for payment history', schema: new OA\Schema(type: 'string', format: 'date')),
        new OA\Parameter(name: 'paymentDirection', in: 'query', required: false, description: 'Filter by payment direction', schema: new OA\Schema(type: 'string', enum: ['sent', 'received', 'all'])),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Payment history retrieved successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'paymentHistoryRecord', type: 'object', properties: [
        new OA\Property(property: 'accountReference', type: 'string', format: 'uuid'),
        new OA\Property(property: 'bqReferenceId', type: 'string', format: 'uuid'),
        new OA\Property(property: 'historyPeriod', type: 'object', properties: [
        new OA\Property(property: 'fromDate', type: 'string', format: 'date'),
        new OA\Property(property: 'toDate', type: 'string', format: 'date'),
        ]),
        new OA\Property(property: 'payments', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'paymentReference', type: 'string'),
        new OA\Property(property: 'paymentDirection', type: 'string', enum: ['sent', 'received']),
        new OA\Property(property: 'payerReference', type: 'string'),
        new OA\Property(property: 'payeeReference', type: 'string'),
        new OA\Property(property: 'paymentAmount', type: 'integer'),
        new OA\Property(property: 'paymentCurrency', type: 'string'),
        new OA\Property(property: 'paymentDateTime', type: 'string', format: 'date-time'),
        new OA\Property(property: 'paymentHash', type: 'string', nullable: true),
        ])),
        new OA\Property(property: 'paymentCount', type: 'integer'),
        new OA\Property(property: 'retrievalDateTime', type: 'string', format: 'date-time'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 404,
        description: 'Account not found'
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation error'
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated'
    )]
    public function retrievePaymentHistory(Request $request, MoneyHistory $history, string $accountReference): JsonResponse
    {
        $account = Account::where('uuid', $accountReference)->firstOrFail();

        if (! $account->isOwnedBy(Auth::user())) {
            return $this->forbidden();
        }

        $validated = $request->validate(
            [
                'fromDate'         => 'sometimes|date',
                'toDate'           => 'sometimes|date|after_or_equal:fromDate',
                'paymentDirection' => 'sometimes|in:sent,received,all',
            ]
        );

        $query = MoneyHistory::between(
            $history->transfersOf($account->uuid),
            $validated['fromDate'] ?? null,
            $validated['toDate'] ?? null
        );

        $direction = $validated['paymentDirection'] ?? 'all';
        if ($direction !== 'all') {
            $query->where('type', $direction === 'sent' ? 'transfer_out' : 'transfer_in');
        }

        $payments = $query->get()->map(
            fn (TransactionProjection $row): array => [
                'paymentReference' => $row->transaction_group_uuid,
                'paymentDirection' => $row->type === 'transfer_out' ? 'sent' : 'received',
                'payerReference'   => MoneyHistory::payerUuid($row),
                'payeeReference'   => MoneyHistory::payeeUuid($row),
                'paymentAmount'    => $row->amount,
                'paymentCurrency'  => $row->asset_code,
                'paymentDateTime'  => $row->created_at?->toIso8601String(),
                'paymentHash'      => $row->hash,
            ]
        );

        return response()->json(
            [
                'paymentHistoryRecord' => [
                    'accountReference' => $accountReference,
                    'bqReferenceId'    => Str::uuid()->toString(),
                    'historyPeriod'    => [
                        'fromDate' => $validated['fromDate'] ?? $account->created_at->toDateString(),
                        'toDate'   => $validated['toDate'] ?? now()->toDateString(),
                    ],
                    'payments'          => $payments->values(),
                    'paymentCount'      => $payments->count(),
                    'retrievalDateTime' => now()->toIso8601String(),
                ],
            ]
        );
    }

    private function userIsParty(TransactionProjection $payment): bool
    {
        foreach ([$payment->account_uuid, $payment->related_account_uuid] as $uuid) {
            if ($uuid !== null && Account::findOwnedBy($uuid, Auth::user()) !== null) {
                return true;
            }
        }

        return false;
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(
            [
                'message' => 'Access denied to this account',
                'error'   => 'FORBIDDEN',
            ],
            403
        );
    }
}
