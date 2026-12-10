<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sepa;

use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ErrorResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

final class SepaPaymentController extends Controller
{
    public function __construct(private readonly SepaPaymentService $payments)
    {
    }

    #[OA\Get(
        path: '/api/v1/sepa/payments',
        operationId: 'v1SepaPaymentsIndex',
        tags: ['SEPA'],
        summary: 'List SEPA payments',
        description: 'The user\'s sent and received SEPA credit transfers, newest first, 20 per page. Each has id, direction (outgoing or incoming), scheme, status (pending, submitted, settled, rejected, received, credited), amount (euro decimal string), currency, creditor_name, creditor_iban, debtor_name, debtor_iban, remittance_info, reason_code and created_at.',
        security: [['sanctum' => []]],
    )]
    #[OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Response(response: 200, description: 'Payments')]
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return ErrorResponse::make('ERR_SEPA_005');
        }

        $page = SepaPayment::query()->where('user_id', $user->id)->orderByDesc('id')->paginate(20);

        return response()->json([
            'success' => true,
            'data'    => array_map(fn (SepaPayment $p): array => $this->present($p), $page->items()),
            'meta'    => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    #[OA\Get(
        path: '/api/v1/sepa/payments/{payment}',
        operationId: 'v1SepaPaymentsShow',
        tags: ['SEPA'],
        summary: 'One SEPA payment',
        security: [['sanctum' => []]],
    )]
    #[OA\Parameter(name: 'payment', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'The payment')]
    #[OA\Response(response: 404, description: 'ERR_SEPA_005: the payment was not found')]
    public function show(Request $request, string $payment): JsonResponse
    {
        $user = $request->user();
        $found = $user instanceof User
            ? SepaPayment::query()->where('user_id', $user->id)->where('uuid', $payment)->first()
            : null;

        if (! $found instanceof SepaPayment) {
            return ErrorResponse::make('ERR_SEPA_005');
        }

        return response()->json(['success' => true, 'data' => $this->present($found)]);
    }

    #[OA\Post(
        path: '/api/v1/sepa/payments',
        operationId: 'v1SepaPaymentsStore',
        tags: ['SEPA'],
        summary: 'Send a SEPA credit transfer',
        description: 'Sends euro from one of the user\'s accounts to an IBAN in a SEPA country. The money leaves the account at once and comes back if the payment is rejected. Needs the Idempotency-Key header; the same key returns the same payment.',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['account_uuid', 'creditor_name', 'creditor_iban', 'amount'],
            properties: [
                new OA\Property(property: 'account_uuid', type: 'string', format: 'uuid'),
                new OA\Property(property: 'creditor_name', type: 'string', maxLength: 70),
                new OA\Property(property: 'creditor_iban', type: 'string', example: 'DE89370400440532013000'),
                new OA\Property(property: 'creditor_bic', type: 'string', nullable: true),
                new OA\Property(property: 'amount', type: 'string', example: '25.00'),
                new OA\Property(property: 'remittance_info', type: 'string', maxLength: 140, nullable: true),
            ],
        )),
    )]
    #[OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 201, description: 'The payment')]
    #[OA\Response(response: 404, description: 'ERR_SEPA_006: the account was not found')]
    #[OA\Response(response: 422, description: 'ERR_SEPA_001: IBAN not valid; ERR_SEPA_002: amount not valid; ERR_SEPA_003: not enough money; ERR_SEPA_004: the account holds no euro; ERR_SEPA_007: the account is frozen')]
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'account_uuid'    => ['required', 'uuid'],
            'creditor_name'   => ['required', 'string', 'max:70'],
            'creditor_iban'   => ['required', 'string', 'max:50'],
            'creditor_bic'    => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{8}([A-Za-z0-9]{3})?$/'],
            'amount'          => ['required', 'max:20'],
            'remittance_info' => ['nullable', 'string', 'max:140'],
        ]);

        $user = $request->user();
        if (! $user instanceof User) {
            return ErrorResponse::make('ERR_SEPA_006');
        }

        try {
            $payment = $this->payments->send($user, new OutgoingPayment(
                accountUuid: (string) $input['account_uuid'],
                creditorName: (string) $input['creditor_name'],
                creditorIban: (string) $input['creditor_iban'],
                creditorBic: isset($input['creditor_bic']) ? (string) $input['creditor_bic'] : null,
                amount: is_scalar($input['amount']) ? (string) $input['amount'] : '',
                remittanceInfo: isset($input['remittance_info']) ? (string) $input['remittance_info'] : null,
                idempotencyKey: (string) $request->header('Idempotency-Key'),
            ));
        } catch (SepaPaymentRefused $refused) {
            return ErrorResponse::make($refused->errorCode);
        }

        return response()->json(['success' => true, 'data' => $this->present($payment)], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SepaPayment $payment): array
    {
        return [
            'id'              => $payment->uuid,
            'direction'       => $payment->direction->value,
            'scheme'          => $payment->scheme->value,
            'status'          => $payment->status->value,
            'amount'          => bcdiv((string) $payment->amount_cents, '100', 2),
            'currency'        => $payment->currency,
            'creditor_name'   => $payment->creditor_name,
            'creditor_iban'   => $payment->creditor_iban,
            'debtor_name'     => $payment->debtor_name,
            'debtor_iban'     => $payment->debtor_iban,
            'remittance_info' => $payment->remittance_info,
            'reason_code'     => $payment->reason_code,
            'created_at'      => $payment->created_at->toIso8601String(),
        ];
    }
}
