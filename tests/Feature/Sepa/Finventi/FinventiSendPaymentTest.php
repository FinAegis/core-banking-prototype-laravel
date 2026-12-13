<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Finventi\FinventiTransport;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
});

function finventiSend(User $user, Account $account, SepaScheme $scheme = SepaScheme::Sct, string $key = 'fk-1'): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89 3704 0044 0532 0130 00',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: 'Invoice 7',
        idempotencyKey: $key,
        scheme: $scheme,
    ));
}

function finventiBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function finventiCreateRequests(): int
{
    return Http::recorded(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/sepa')->count();
}

it('is the transport when SEPA_TRANSPORT is finventi', function (): void {
    expect(app(SepaTransport::class))->toBeInstanceOf(FinventiTransport::class);
});

it('sends an ordinary transfer as a SEPA payment and keeps the Finventi id', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(['id' => 555, 'status' => 'CREATED']), 201),
    ]);

    $payment = finventiSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(finventiBalance($this->account))->toBe(7500);

    $debtorIban = app(IbanAllocator::class)->forAccount($this->account)->value();
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/sepa'
        && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer tok-1')
        && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $request->header('Idempotency-Key')[0] ?? '') === 1
        && $request['amount'] === 2500
        && $request['currencyCode'] === 'EUR'
        && $request['instant'] === false
        && $request['endToEndId'] === $payment->end_to_end_id
        && $request['purpose'] === 'Invoice 7'
        && $request['debtor'] === ['name' => 'Ona Onaite', 'account' => ['iban' => $debtorIban]]
        && $request['creditor'] === ['name' => 'Hans Muster', 'account' => ['iban' => 'DE89370400440532013000']]);

    $link = SepaFinventiTransaction::query()->where('finventi_id', 555)->first();
    expect($link)->not->toBeNull()
        ->and($link?->sepa_payment_uuid)->toBe($payment->uuid)
        ->and($link?->status)->toBe('CREATED');
});

it('sends an instant payment with the instant flag', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(['scheme' => 'SEPA_INST']), 201),
    ]);

    $payment = finventiSend($this->user, $this->account, SepaScheme::SctInst);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/sepa') && $request['instant'] === true);
});

it('names the creditor bank when the customer gave its BIC', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(), 201),
    ]);

    app(SepaPaymentService::class)->send($this->user, new OutgoingPayment(
        accountUuid: $this->account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: 'COBADEFFXXX',
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: 'fk-bic',
    ));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/sepa')
        && $request['creditor']['agent'] === ['bic' => 'COBADEFFXXX']
        && ! isset($request['purpose']));
});

it('settles at once when Finventi answers that the payment completed', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(['status' => 'COMPLETED', 'scheme' => 'SEPA_INST']), 201),
    ]);

    $payment = finventiSend($this->user, $this->account, SepaScheme::SctInst);

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(finventiBalance($this->account))->toBe(7500);
});

it('rejects and refunds a payment that Finventi refuses at creation', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(['code' => 'INVALID_BIC', 'message' => 'Bank BIC is required'], 400),
    ]);

    $payment = finventiSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('NOT_SENT')
        ->and(finventiBalance($this->account))->toBe(10000);
});

it('rejects and refunds without sending anything when no token can be had', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL => Http::response('down', 503),
    ]);

    $payment = finventiSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('NOT_SENT')
        ->and(finventiBalance($this->account))->toBe(10000)
        ->and(finventiCreateRequests())->toBe(0);
});

it('keeps the payment submitted and debited when the answer times out', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    ]);

    $payment = finventiSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and($payment->reason_code)->toBeNull()
        ->and(finventiBalance($this->account))->toBe(7500)
        ->and(LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}:refund")->exists())->toBeFalse();
});

it('keeps the payment submitted when Finventi answers with a server error', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response('Bad gateway', 502),
    ]);

    $payment = finventiSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(finventiBalance($this->account))->toBe(7500);
});

it('keeps the payment submitted when the payment was created but the answer cannot be read', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response('not json', 201),
    ]);

    $payment = finventiSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(SepaFinventiTransaction::query()->count())->toBe(0);
});

it('never pays twice when the customer repeats the request', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(), 201),
    ]);

    $first = finventiSend($this->user, $this->account, key: 'same-key');
    $second = finventiSend($this->user, $this->account, key: 'same-key');

    expect($second->uuid)->toBe($first->uuid)
        ->and(finventiCreateRequests())->toBe(1)
        ->and(finventiBalance($this->account))->toBe(7500);
});

it('sends the same idempotency key when the same message goes out again', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::sequence()
            ->push('timeout', 504)
            ->push(FinventiTestKit::payment(['id' => 556]), 201),
    ]);

    $payment = finventiSend($this->user, $this->account);
    $messageXml = (new App\Domain\ISO20022\ValueObjects\Pacs008(
        messageId: $payment->message_id,
        creationDateTime: new DateTimeImmutable(),
        numberOfTransactions: 1,
        settlementMethod: 'CLRG',
        instructingAgentBic: 'FINALT21XXX',
        instructedAgentBic: 'NOTPROVIDED',
        endToEndId: $payment->end_to_end_id,
        uetr: $payment->uetr,
        amount: '25.00',
        currency: 'EUR',
        debtorName: $payment->debtor_name,
        debtorIban: $payment->debtor_iban,
        creditorName: $payment->creditor_name,
        creditorIban: $payment->creditor_iban,
        remittanceInfo: $payment->remittance_info,
    ))->toXml();
    app(SepaTransport::class)->submit($messageXml, SepaScheme::Sct);

    $keys = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/sepa'))
        ->map(fn (array $pair): string => (string) ($pair[0]->header('Idempotency-Key')[0] ?? ''))
        ->unique()
        ->values();

    expect(finventiCreateRequests())->toBe(2)
        ->and($keys)->toHaveCount(1)
        ->and(SepaFinventiTransaction::query()->where('finventi_id', 556)->value('sepa_payment_uuid'))->toBe($payment->uuid);
});
