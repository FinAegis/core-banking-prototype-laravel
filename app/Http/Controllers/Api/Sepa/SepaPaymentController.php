<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sepa;

use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Support\SepaPaymentPresenter;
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
        description: 'The user\'s sent and received SEPA credit transfers, newest first, 20 per page. Each has id, direction (outgoing or incoming), scheme, status (pending, held, submitted, unknown, settled, returned, rejected, received, credited, frozen; unknown means an instant payment whose outcome the payment system has not given yet, held means an ordinary payment kept for a compliance check until a decision, and frozen means an incoming payment kept for a compliance check until a decision; a compliance check may concern sanctions or fraud, and its reason is not given while it is open), amount (euro decimal string), currency, creditor_name, creditor_iban, debtor_name, debtor_iban, remittance_info, reason_code and created_at.',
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
            'data'    => array_map(fn (SepaPayment $p): array => SepaPaymentPresenter::toArray($p), $page->items()),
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

        return response()->json(['success' => true, 'data' => SepaPaymentPresenter::toArray($found)]);
    }

    #[OA\Post(
        path: '/api/v1/sepa/payments',
        operationId: 'v1SepaPaymentsStore',
        tags: ['SEPA'],
        summary: 'Send a SEPA credit transfer or a SEPA instant payment',
        description: 'Sends euro from one of the user\'s accounts to an IBAN in a SEPA country. The money leaves the account at once and comes back if the payment is rejected or returned. With scheme sct_inst the payment is answered within seconds, usually in this response; if no answer comes in time its status is unknown until the payment system decides, and it is never shown as failed while it may still settle. An ordinary payment that needs a compliance check, which may concern sanctions or fraud, is debited and held (status held) until a decision sends it or refunds it. Needs the Idempotency-Key header; the same key returns the same payment.',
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
                new OA\Property(property: 'scheme', type: 'string', enum: ['sct', 'sct_inst'], default: 'sct', description: 'sct for an ordinary transfer, sct_inst for an instant payment'),
                new OA\Property(property: 'payee_check_accepted', type: 'boolean', default: false, description: 'Set to true to send the payment after the payee name check did not give a match. Without it such a payment is refused with ERR_SEPA_009 and the check result.'),
            ],
        )),
    )]
    #[OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 201, description: 'The payment')]
    #[OA\Response(response: 403, description: 'ERR_SEPA_015: the user has no completed identity check. ERR_SEPA_016: the business details of the user are not checked yet. ERR_SEPA_017: the user has not stated the country where they live. ERR_SEPA_018: European Union rules on Russia close SEPA for this user')]
    #[OA\Response(response: 404, description: 'ERR_SEPA_006: the account was not found')]
    #[OA\Response(response: 422, description: 'ERR_SEPA_001: IBAN not valid; ERR_SEPA_002: amount not valid; ERR_SEPA_003: not enough money; ERR_SEPA_004: the account holds no euro; ERR_SEPA_007: the account is frozen; ERR_SEPA_008: above the limit for instant payments; ERR_SEPA_009: the payee name does not match (error.payee_check holds the result); ERR_SEPA_010: this payment cannot be sent (an instant payment refused for legal reasons); ERR_SEPA_011: payments cannot be checked right now; ERR_SEPA_014: SEPA payments are stopped for this account while a compliance check is open')]
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'account_uuid'         => ['required', 'uuid'],
            'creditor_name'        => ['required', 'string', 'max:70'],
            'creditor_iban'        => ['required', 'string', 'max:50'],
            'creditor_bic'         => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{8}([A-Za-z0-9]{3})?$/'],
            'amount'               => ['required', 'max:20'],
            'remittance_info'      => ['nullable', 'string', 'max:140'],
            'scheme'               => ['nullable', 'string', 'in:sct,sct_inst'],
            'payee_check_accepted' => ['nullable', 'boolean'],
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
                scheme: ($input['scheme'] ?? 'sct') === 'sct_inst' ? SepaScheme::SctInst : SepaScheme::Sct,
                payeeCheckAccepted: (bool) ($input['payee_check_accepted'] ?? false),
            ));
        } catch (SepaPaymentRefused $refused) {
            return ErrorResponse::make($refused->errorCode, null, $refused->context);
        }

        return response()->json(['success' => true, 'data' => SepaPaymentPresenter::toArray($payment)], 201);
    }
}
