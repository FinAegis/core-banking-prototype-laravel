<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Finventi\FinventiWebhookVerifier;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
});

/**
 * @param array<string, mixed>       $payload
 * @param array<string, string>|null $headers
 *
 * @return TestResponse<Illuminate\Http\Response>
 */
function finventiWebhook(mixed $test, array $payload, ?array $headers = null): TestResponse
{
    $body = (string) json_encode($payload);

    return $test->call('POST', FinventiTestKit::WEBHOOK_PATH, [], [], [], FinventiTestKit::server($headers ?? FinventiTestKit::signedHeaders($body)), $body);
}

function finventiOutgoing(User $user, Account $account, SepaScheme $scheme = SepaScheme::Sct): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: 'Invoice 7',
        idempotencyKey: 'wk-' . $scheme->value,
        scheme: $scheme,
    ));
}

function finventiWebhookBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function finventiIncoming(string $messageId): ?SepaPayment
{
    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', $messageId)->first();
}

it('keeps the raw webhook body out of Telescope', function (): void {
    expect(config('telescope.ignore_paths'))->toContain('api/v1/sepa/finventi/webhooks');
});

describe('signature', function (): void {
    it('accepts the signed example that Inventi publishes for the sandbox', function (): void {
        config(['sepa.finventi.webhook_public_key' => '', 'sepa.finventi.environment' => 'sandbox']);

        $body = '{"trx_id":10300003,"end_to_end_id":"NOTPROVIDED","type":"Payment","direction":"OUTBOUND","amount":1,"currency":"EUR","status":"Created","updated_at":"2024-09-20T13:46:32.092083Z"}';
        $signature = 'GtZFu1uNFqOir8eDkar7+d/S+FtwQpk4mPGCuByKhJG29K1u7ynbVhkrDF8c3TqyX9wYHxpOa94FsgW2I4CnLh+B24LqL7WVSuACOL6GoSjfKeXP00NSp0ps8QYbVaJ8Ys6E4FePhp+7piAACkIP5vZ91JCLQ8lz36KRJlOnByQMTBH6j924n1GwZiZfbMojOGmMhLA0h8jWgTIeuvYPswiZXZXp0vpqJfWmdoqiU1ldoausTNFyoVwFuuzkxPv1VHvWeEeWirObUv3wNpyAnLnqomDgR7pe/9dDV0bkq5r0JkRhnbPCEFE/zzHeDgZ957hv8Oq3wJkGJarZ0NvPLw==';

        $verifier = app(FinventiWebhookVerifier::class);

        expect($verifier->signatureMatches($body, 'demo1', '1726839992', $signature))->toBeTrue()
            ->and($verifier->signatureMatches($body . ' ', 'demo1', '1726839992', $signature))->toBeFalse()
            ->and($verifier->signatureMatches($body, 'demo2', '1726839992', $signature))->toBeFalse();
    });

    it('does not accept the sandbox example with the production key', function (): void {
        config(['sepa.finventi.webhook_public_key' => '', 'sepa.finventi.environment' => 'production']);

        $body = '{"trx_id":10300003,"end_to_end_id":"NOTPROVIDED","type":"Payment","direction":"OUTBOUND","amount":1,"currency":"EUR","status":"Created","updated_at":"2024-09-20T13:46:32.092083Z"}';
        $signature = 'GtZFu1uNFqOir8eDkar7+d/S+FtwQpk4mPGCuByKhJG29K1u7ynbVhkrDF8c3TqyX9wYHxpOa94FsgW2I4CnLh+B24LqL7WVSuACOL6GoSjfKeXP00NSp0ps8QYbVaJ8Ys6E4FePhp+7piAACkIP5vZ91JCLQ8lz36KRJlOnByQMTBH6j924n1GwZiZfbMojOGmMhLA0h8jWgTIeuvYPswiZXZXp0vpqJfWmdoqiU1ldoausTNFyoVwFuuzkxPv1VHvWeEeWirObUv3wNpyAnLnqomDgR7pe/9dDV0bkq5r0JkRhnbPCEFE/zzHeDgZ957hv8Oq3wJkGJarZ0NvPLw==';

        expect(app(FinventiWebhookVerifier::class)->signatureMatches($body, 'demo1', '1726839992', $signature))->toBeFalse();
    });

    it('refuses a webhook whose body was changed after signing', function (): void {
        $payload = FinventiTestKit::notification(['status' => 'Completed']);
        $headers = FinventiTestKit::signedHeaders((string) json_encode(FinventiTestKit::notification(['status' => 'Rejected'])));

        finventiWebhook($this, $payload, $headers)->assertStatus(401);

        expect(SepaFinventiTransaction::query()->count())->toBe(0);
    });

    it('refuses a webhook signed for another tenant', function (): void {
        $payload = FinventiTestKit::notification();
        $body = (string) json_encode($payload);

        finventiWebhook($this, $payload, FinventiTestKit::signedHeaders($body, tenant: 'other-tenant'))->assertStatus(401);
    });

    it('refuses a webhook signed too long ago', function (): void {
        $payload = FinventiTestKit::notification();
        $body = (string) json_encode($payload);

        finventiWebhook($this, $payload, FinventiTestKit::signedHeaders($body, time() - 301))->assertStatus(401);
    });

    it('refuses a webhook without the signature headers', function (): void {
        finventiWebhook($this, FinventiTestKit::notification(), [])->assertStatus(401);
    });
});

describe('outgoing payments', function (): void {
    beforeEach(function (): void {
        Http::fake([
            FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
            FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(['id' => 555]), 201),
            FinventiTestKit::API . '/v3/payments/555'  => Http::response(FinventiTestKit::payment([
                'id'           => 555,
                'status'       => 'REJECTED',
                'statusReason' => ['code' => null, 'message' => 'AC04'],
            ])),
        ]);
        $this->payment = finventiOutgoing($this->user, $this->account);
    });

    it('settles the payment when Finventi reports it completed', function (): void {
        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 555, 'end_to_end_id' => $this->payment->end_to_end_id, 'status' => 'Completed']))
            ->assertOk();

        expect($this->payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
            ->and(finventiWebhookBalance($this->account))->toBe(7500)
            ->and(SepaFinventiTransaction::query()->where('finventi_id', 555)->value('status'))->toBe('COMPLETED');
    });

    it('changes nothing for a status that is not final', function (): void {
        foreach (['Sent to clear', 'Accepted', 'To sign'] as $status) {
            finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 555, 'end_to_end_id' => $this->payment->end_to_end_id, 'status' => $status]))
                ->assertOk();
        }

        expect($this->payment->fresh()?->status)->toBe(SepaPaymentStatus::Submitted)
            ->and(finventiWebhookBalance($this->account))->toBe(7500);
    });

    it('rejects and refunds once with the reason that Finventi gives', function (): void {
        $payload = FinventiTestKit::notification(['trx_id' => 555, 'end_to_end_id' => $this->payment->end_to_end_id, 'status' => 'Rejected']);

        finventiWebhook($this, $payload)->assertOk();
        finventiWebhook($this, $payload)->assertOk();

        $payment = $this->payment->fresh();
        expect($payment?->status)->toBe(SepaPaymentStatus::Rejected)
            ->and($payment?->reason_code)->toBe('AC04')
            ->and(finventiWebhookBalance($this->account))->toBe(10000)
            ->and(LedgerPosting::query()->where('reference', "sepa:out:{$this->payment->uuid}:refund")->count())->toBe(1);
    });

    it('rejects and refunds a payment that was cancelled', function (): void {
        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 555, 'end_to_end_id' => $this->payment->end_to_end_id, 'status' => 'Cancelled']))
            ->assertOk();

        $payment = $this->payment->fresh();
        expect($payment?->status)->toBe(SepaPaymentStatus::Rejected)
            ->and($payment?->reason_code)->toBe('CANCELLED')
            ->and(finventiWebhookBalance($this->account))->toBe(10000);
    });

    it('does not undo a settled payment when an older status arrives late', function (): void {
        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 555, 'end_to_end_id' => $this->payment->end_to_end_id, 'status' => 'Completed']))->assertOk();
        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 555, 'end_to_end_id' => $this->payment->end_to_end_id, 'status' => 'Sent to clear']))->assertOk();

        expect($this->payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
            ->and(SepaFinventiTransaction::query()->where('finventi_id', 555)->value('status'))->toBe('COMPLETED');
    });

    it('books the money back once when the payment is returned', function (): void {
        Http::fake([
            FinventiTestKit::API . '/v3/payments/600' => Http::response(FinventiTestKit::payment([
                'id'               => 600,
                'type'             => 'PAYMENT_RETURN',
                'direction'        => 'INBOUND',
                'status'           => 'COMPLETED',
                'parentPaymentId'  => 555,
                'originReasonCode' => 'AC04',
            ])),
        ]);
        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 555, 'end_to_end_id' => $this->payment->end_to_end_id, 'status' => 'Completed']))->assertOk();

        $return = FinventiTestKit::notification(['trx_id' => 600, 'type' => 'Payment return', 'direction' => 'INBOUND', 'status' => 'Completed']);
        finventiWebhook($this, $return)->assertOk();
        finventiWebhook($this, $return)->assertOk();

        $payment = $this->payment->fresh();
        expect($payment?->status)->toBe(SepaPaymentStatus::Returned)
            ->and($payment?->reason_code)->toBe('AC04')
            ->and(finventiWebhookBalance($this->account))->toBe(10000)
            ->and(LedgerPosting::query()->where('reference', "sepa:out:{$this->payment->uuid}:refund")->count())->toBe(1);
    });

    it('ignores a payment that was not sent by us', function (): void {
        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 999, 'end_to_end_id' => 'SOMEONE-ELSE', 'status' => 'Completed']))
            ->assertOk();

        expect($this->payment->fresh()?->status)->toBe(SepaPaymentStatus::Submitted);
    });
});

it('finds a payment whose create answer was lost by its end-to-end id', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    ]);
    $payment = finventiOutgoing($this->user, $this->account);
    expect($payment->status)->toBe(SepaPaymentStatus::Submitted);

    finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 777, 'end_to_end_id' => $payment->end_to_end_id, 'status' => 'Completed']))
        ->assertOk();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(SepaFinventiTransaction::query()->where('finventi_id', 777)->value('sepa_payment_uuid'))->toBe($payment->uuid);
});

describe('incoming payments', function (): void {
    it('credits a received transfer once', function (): void {
        Http::fake([
            FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
            FinventiTestKit::API . '/v3/payments/900' => Http::response(FinventiTestKit::payment([
                'id'               => 900,
                'direction'        => 'INBOUND',
                'status'           => 'COMPLETED',
                'instructedAmount' => 1234,
                'endToEndId'       => 'THEIR-E2E-1',
                'purpose'          => 'Rent December',
                'debtor'           => ['name' => 'Jonas Jonaitis', 'account' => ['iban' => 'DE89370400440532013000'], 'agent' => ['bic' => 'COBADEFFXXX']],
                'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $this->iban], 'agent' => ['bic' => 'FINALT21XXX']],
            ])),
        ]);
        $payload = FinventiTestKit::notification(['trx_id' => 900, 'direction' => 'INBOUND', 'status' => 'Completed', 'amount' => 1234, 'end_to_end_id' => 'THEIR-E2E-1']);

        finventiWebhook($this, $payload)->assertOk();
        finventiWebhook($this, $payload)->assertOk();

        $incoming = finventiIncoming('FNV900');
        expect($incoming?->status)->toBe(SepaPaymentStatus::Credited)
            ->and($incoming?->debtor_name)->toBe('Jonas Jonaitis')
            ->and($incoming?->remittance_info)->toBe('Rent December')
            ->and($incoming?->end_to_end_id)->toBe('THEIR-E2E-1')
            ->and(finventiWebhookBalance($this->account))->toBe(11234);

        // A completed payment needs no answer: nothing was posted to Finventi.
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_starts_with($request->url(), FinventiTestKit::API));
    });

    it('accepts an instant payment waiting for confirmation and credits it', function (): void {
        Http::fake([
            FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
            FinventiTestKit::API . '/v3/payments/901' => Http::response(FinventiTestKit::payment([
                'id'               => 901,
                'direction'        => 'INBOUND',
                'scheme'           => 'SEPA_INST',
                'status'           => 'PENDING_CONFIRMATION',
                'instructedAmount' => 500,
                'endToEndId'       => 'THEIR-E2E-2',
                'debtor'           => ['name' => 'Jonas Jonaitis', 'account' => ['iban' => 'DE89370400440532013000'], 'agent' => ['bic' => 'COBADEFFXXX']],
                'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $this->iban], 'agent' => ['bic' => 'FINALT21XXX']],
            ])),
            FinventiTestKit::API . '/v1/transactions/901/response' => Http::response(null, 200),
        ]);

        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 901, 'direction' => 'INBOUND', 'method' => 'INST', 'status' => 'Pending confirmation', 'amount' => 500, 'end_to_end_id' => 'THEIR-E2E-2']))
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v1/transactions/901/response'
            && $request->data() === ['response' => 'ACCEPT']);
        expect(finventiIncoming('FNV901')?->status)->toBe(SepaPaymentStatus::Credited)
            ->and(finventiIncoming('FNV901')?->scheme)->toBe(SepaScheme::SctInst)
            ->and(finventiWebhookBalance($this->account))->toBe(10500);

        // The later "Completed" notice books nothing more.
        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 901, 'direction' => 'INBOUND', 'method' => 'INST', 'status' => 'Completed', 'amount' => 500, 'end_to_end_id' => 'THEIR-E2E-2']))
            ->assertOk();
        expect(finventiWebhookBalance($this->account))->toBe(10500);
    });

    it('refuses an instant payment to an IBAN we do not know', function (): void {
        Http::fake([
            FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
            FinventiTestKit::API . '/v3/payments/902' => Http::response(FinventiTestKit::payment([
                'id'               => 902,
                'direction'        => 'INBOUND',
                'scheme'           => 'SEPA_INST',
                'status'           => 'PENDING_CONFIRMATION',
                'instructedAmount' => 500,
                'endToEndId'       => 'THEIR-E2E-3',
                'creditor'         => ['name' => 'Nobody', 'account' => ['iban' => 'LT121234599999999999'], 'agent' => ['bic' => 'FINALT21XXX']],
            ])),
            FinventiTestKit::API . '/v1/transactions/902/response' => Http::response(null, 200),
        ]);

        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 902, 'direction' => 'INBOUND', 'method' => 'INST', 'status' => 'Pending confirmation', 'amount' => 500]))
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v1/transactions/902/response'
            && $request->data() === ['response' => 'REJECT', 'rejectReason' => 'AC01']);
        expect(finventiIncoming('FNV902')?->status)->toBe(SepaPaymentStatus::Rejected)
            ->and(finventiWebhookBalance($this->account))->toBe(10000);
    });

    it('returns a settled transfer to an IBAN we do not know', function (): void {
        Http::fake([
            FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
            FinventiTestKit::API . '/v3/payments/903' => Http::response(FinventiTestKit::payment([
                'id'               => 903,
                'direction'        => 'INBOUND',
                'status'           => 'COMPLETED',
                'instructedAmount' => 700,
                'endToEndId'       => 'THEIR-E2E-4',
                'creditor'         => ['name' => 'Nobody', 'account' => ['iban' => 'LT121234599999999999'], 'agent' => ['bic' => 'FINALT21XXX']],
            ])),
            FinventiTestKit::API . '/v3/payments/903/returns' => Http::response(FinventiTestKit::payment(['id' => 904, 'type' => 'PAYMENT_RETURN']), 201),
        ]);
        $payload = FinventiTestKit::notification(['trx_id' => 903, 'direction' => 'INBOUND', 'status' => 'Completed', 'amount' => 700]);

        finventiWebhook($this, $payload)->assertOk();
        finventiWebhook($this, $payload)->assertOk();

        $returns = Http::recorded(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/903/returns');
        expect($returns)->toHaveCount(1);
        $request = $returns->first()[0] ?? null;
        assert($request instanceof Request);
        expect($request->data())->toBe(['reason' => 'AC01'])
            ->and($request->header('Idempotency-Key')[0] ?? '')->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
            ->and(finventiIncoming('FNV903')?->status)->toBe(SepaPaymentStatus::Rejected)
            ->and(finventiWebhookBalance($this->account))->toBe(10000);
    });

    it('marks a received payment rejected when Finventi rejects it before we answered', function (): void {
        Http::fake([
            FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
            FinventiTestKit::API . '/v3/payments/905' => Http::response(FinventiTestKit::payment([
                'id'               => 905,
                'direction'        => 'INBOUND',
                'scheme'           => 'SEPA_INST',
                'status'           => 'PENDING_CONFIRMATION',
                'instructedAmount' => 500,
                'endToEndId'       => 'THEIR-E2E-5',
                'creditor'         => ['name' => 'Ona Onaite', 'account' => ['iban' => $this->iban], 'agent' => ['bic' => 'FINALT21XXX']],
            ])),
            // The answer timed out, so it is not known whether it arrived.
            FinventiTestKit::API . '/v1/transactions/905/response' => fn () => throw new ConnectionException('timed out'),
        ]);

        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 905, 'direction' => 'INBOUND', 'method' => 'INST', 'status' => 'Pending confirmation', 'amount' => 500]))
            ->assertOk();
        expect(finventiIncoming('FNV905')?->status)->toBe(SepaPaymentStatus::Received)
            ->and(finventiWebhookBalance($this->account))->toBe(10000);

        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 905, 'direction' => 'INBOUND', 'method' => 'INST', 'status' => 'Rejected', 'amount' => 500]))
            ->assertOk();
        expect(finventiIncoming('FNV905')?->status)->toBe(SepaPaymentStatus::Rejected)
            ->and(finventiWebhookBalance($this->account))->toBe(10000);
    });

    it('answers with an error so that Finventi tries again when the payment details cannot be read', function (): void {
        Http::fake([
            FinventiTestKit::TOKEN_URL                => FinventiTestKit::token(),
            FinventiTestKit::API . '/v3/payments/906' => Http::response('unavailable', 503),
        ]);

        finventiWebhook($this, FinventiTestKit::notification(['trx_id' => 906, 'direction' => 'INBOUND', 'status' => 'Completed', 'amount' => 500]))
            ->assertStatus(500);

        expect(finventiIncoming('FNV906'))->toBeNull()
            ->and(finventiWebhookBalance($this->account))->toBe(10000);
    });
});
