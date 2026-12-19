<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Finventi\Rails\DirectDebitCollection;
use App\Domain\Sepa\Finventi\Rails\FinventiDirectDebitCollections;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;
use Tests\Support\RefusalCode;

beforeEach(function (): void {
    FinventiTestKit::enable();
    config(['sepa.finventi.sdd.collections_enabled' => true]);
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 1000);
    // Monday 14 December 2026, 08:00 UTC = 10:00 in Vilnius, before the cut-off.
    $this->travelTo(now()->parse('2026-12-14 08:00:00', 'UTC'));
});

/**
 * @param array<string, mixed> $overrides
 */
function sddRequest(Account $account, array $overrides = []): DirectDebitCollection
{
    $values = array_replace([
        'accountUuid'     => $account->uuid,
        'creditorId'      => 'LT30ZZZ123456789',
        'debtorName'      => 'Hans Muster',
        'debtorIban'      => 'DE89370400440532013000',
        'amount'          => '49.99',
        'mandateId'       => 'MNDT-2026-001',
        'mandateSignedOn' => '2026-12-01',
        'sequenceType'    => 'RCUR',
        'settlementDate'  => null,
        'remittanceInfo'  => 'Monthly subscription',
        'idempotencyKey'  => 'collect-1',
    ], $overrides);

    return new DirectDebitCollection(...$values);
}

/**
 * @param array<string, mixed> $overrides
 */
function sddCollect(User $user, Account $account, array $overrides = []): SepaPayment
{
    return app(FinventiDirectDebitCollections::class)->collect($user, sddRequest($account, $overrides));
}

function sddBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

/**
 * A collection as Finventi reads it back: the money comes to us, so its
 * direction is INBOUND.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function sddDetails(array $overrides = []): array
{
    return FinventiTestKit::payment(array_replace([
        'id'               => 7001,
        'scheme'           => 'SEPA_DD',
        'direction'        => 'INBOUND',
        'status'           => 'COMPLETED',
        'instructedAmount' => 4999,
        'settlementAmount' => 4999,
        'directDebit'      => ['mandateId' => 'MNDT-2026-001', 'sequenceType' => 'RCUR', 'signatureDate' => '2026-12-01'],
    ], $overrides));
}

/**
 * @return array<string, mixed>
 */
function sddCreated(): array
{
    return ['result' => ['id' => 7001, 'amount' => 4999, 'currencyIsoCode' => 'EUR', 'settlementDate' => '2026-12-15', 'sequenceType' => 'RCUR', 'endToEndId' => 'x']];
}

it('sends a collection with its mandate and the earliest settlement date, and books nothing yet', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
    ]);

    $payment = sddCollect($this->user, $this->account);

    expect($payment->scheme)->toBe(SepaScheme::SddCore)
        ->and($payment->direction)->toBe(SepaDirection::Outgoing)
        ->and($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and($payment->amount_cents)->toBe(4999)
        ->and($payment->debtor_iban)->toBe('DE89370400440532013000')
        ->and($payment->metadata['direct_debit']['mandate_id'])->toBe('MNDT-2026-001')
        ->and($payment->metadata['direct_debit']['settlement_date'])->toBe('2026-12-15')
        ->and(sddBalance($this->account))->toBe(1000)
        ->and(SepaFinventiTransaction::query()->where('finventi_id', 7001)->value('sepa_payment_uuid'))->toBe($payment->uuid);

    Http::assertSent(function (Request $request) use ($payment): bool {
        if ($request->url() !== FinventiTestKit::API . '/v1/createSepaDDPayment') {
            return false;
        }

        return $request['amount'] === 4999
            && $request['currencyIsoCode'] === 'EUR'
            && $request['settlementDate'] === '2026-12-15'
            && $request['sequenceType'] === 'RCUR'
            && $request['creditor']['id'] === 'LT30ZZZ123456789'
            && $request['creditor']['iban'] === $payment->creditor_iban
            && $request['debtor']['iban'] === 'DE89370400440532013000'
            && $request['mandateInformation'] === ['id' => 'MNDT-2026-001', 'dateOfSignature' => '2026-12-01']
            && $request['purpose'] === ['unstructured' => 'Monthly subscription']
            && $request['endToEndId'] === $payment->end_to_end_id
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) ($request->header('Idempotency-Key')[0] ?? '')) === 1;
    });
});

it('returns the first collection for a repeated idempotency key and sends it once', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
    ]);

    $first = sddCollect($this->user, $this->account);
    $again = sddCollect($this->user, $this->account);

    expect($again->uuid)->toBe($first->uuid);
    Http::assertSentCount(2); // the token and one create call
});

it('refuses a collection while the switch is off', function (): void {
    config(['sepa.finventi.sdd.collections_enabled' => false]);

    expect(RefusalCode::of(fn () => sddCollect($this->user, $this->account)))->toBe('ERR_FINVENTI_001');
    expect(SepaPayment::query()->count())->toBe(0);
});

it('refuses details that cannot make a valid collection', function (array $overrides, string $code): void {
    expect(RefusalCode::of(fn () => sddCollect($this->user, $this->account, $overrides)))->toBe($code);
    expect(SepaPayment::query()->count())->toBe(0);
})->with([
    'a creditor identifier with wrong check digits' => [['creditorId' => 'LT11ZZZ123456789'], 'ERR_FINVENTI_002'],
    'a debtor IBAN that is not valid'               => [['debtorIban' => 'DE00370400440532013000'], 'ERR_SEPA_001'],
    'an amount with three decimals'                 => [['amount' => '1.005'], 'ERR_SEPA_002'],
    'an unknown sequence type'                      => [['sequenceType' => 'NEXT'], 'ERR_FINVENTI_003'],
    'a mandate signed in the future'                => [['mandateSignedOn' => '2026-12-20'], 'ERR_FINVENTI_003'],
    'a mandate reference that is too long'          => [['mandateId' => str_repeat('M', 36)], 'ERR_FINVENTI_003'],
    'a settlement date today'                       => [['settlementDate' => '2026-12-14'], 'ERR_FINVENTI_004'],
    'a settlement date on a Saturday'               => [['settlementDate' => '2026-12-19'], 'ERR_FINVENTI_004'],
    'a settlement date beyond 14 days'              => [['settlementDate' => '2026-12-29'], 'ERR_FINVENTI_004'],
]);

it('refuses to collect from a name on the sanctions list and opens a case', function (): void {
    expect(RefusalCode::of(fn () => sddCollect($this->user, $this->account, ['debtorName' => 'Sanctioned Person'])))->toBe('ERR_SEPA_010');

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(SepaException::query()->where('type', 'screening_hit')->count())->toBe(1);
});

it('rejects a collection Finventi refuses at creation, with nothing booked', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(['code' => 'VALIDATION_ERROR'], 400),
    ]);

    $payment = sddCollect($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('NOT_SENT')
        ->and(sddBalance($this->account))->toBe(1000);
});

it('keeps a collection without an answer submitted, never rejected', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => fn () => throw new ConnectionException('timed out'),
    ]);

    $payment = sddCollect($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(SepaFinventiTransaction::query()->count())->toBe(0);
});

it('credits the customer once when the collection settles, and never as a received transfer', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails()),
    ]);
    $payment = sddCollect($this->user, $this->account);

    $notice = FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD', 'amount' => 4999]));
    app(FinventiStatusSync::class)->apply($notice);
    app(FinventiStatusSync::class)->apply($notice);

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sddBalance($this->account))->toBe(5999)
        ->and(LedgerPosting::query()->where('reference', "finventi:sdd:{$payment->uuid}")->count())->toBe(1)
        ->and(SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->count())->toBe(0);
});

it('freezes the money of a collection whose debtor was listed before settlement, until an operator releases it', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails()),
    ]);
    $payment = sddCollect($this->user, $this->account);
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD', 'HANS MUSTER']]);

    $notice = FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD', 'amount' => 4999]));
    app(FinventiStatusSync::class)->apply($notice);
    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sddBalance($this->account))->toBe(1000)
        ->and(SepaException::query()->where('type', 'screening_hit')->where('sepa_payment_id', $payment->id)->count())->toBe(1);

    $operator = User::factory()->create();
    $operator->assignRole('admin');
    app(FinventiDirectDebitCollections::class)->release($payment, $operator, 'Another person: compliance compared the birth dates.');
    app(FinventiDirectDebitCollections::class)->finishBookings($payment->refresh());

    expect(sddBalance($this->account))->toBe(5999)
        ->and(LedgerPosting::query()->where('reference', "finventi:sdd:{$payment->uuid}")->count())->toBe(1);
});

it('releases the frozen money of a collection only after a second approval while four eyes are on', function (): void {
    config(['sepa.four_eyes_required' => true]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails()),
    ]);
    $payment = sddCollect($this->user, $this->account);
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD', 'HANS MUSTER']]);
    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD', 'amount' => 4999])));
    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();
    $maker = User::factory()->create();
    $maker->assignRole('admin');
    $checker = User::factory()->create();
    $checker->assignRole('admin');
    $checker->assignRole('compliance_officer');

    expect(fn () => app(FinventiDirectDebitCollections::class)->release($payment->refresh(), $checker, 'Directly.'))
        ->toThrow(SepaOperatorRefused::class, 'second approval');

    $approval = app(App\Domain\Sepa\Services\SepaApprovals::class)->request(App\Domain\Sepa\Services\SepaApprovals::RELEASE_FROZEN, $payment->refresh(), 'Another person: birth dates differ.', $maker, 'panel');
    app(App\Domain\Sepa\Services\SepaApprovals::class)->approve($approval, $checker, 'Agreed.');
    app(FinventiDirectDebitCollections::class)->finishBookings($payment->refresh());

    expect(sddBalance($this->account))->toBe(5999)
        ->and($payment->refresh()->metadata['credit_hold']['released_by'])->toBe($checker->id);
});

it('does not credit a settled collection to a frozen account, and opens a case', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails()),
    ]);
    $payment = sddCollect($this->user, $this->account);
    Account::query()->where('uuid', $this->account->uuid)->update(['frozen' => true]);

    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD', 'amount' => 4999])));

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sddBalance($this->account))->toBe(1000)
        ->and(SepaException::query()->where('type', 'finventi_collection_unbooked')->where('sepa_payment_id', $payment->id)->count())->toBe(1);
});

it('rejects a collection the debtor bank refuses, with its reason and nothing booked', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails(['status' => 'REJECTED', 'statusReason' => ['code' => 'AM04', 'message' => 'Insufficient funds']])),
    ]);
    $payment = sddCollect($this->user, $this->account);

    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD', 'status' => 'Rejected'])));

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('AM04')
        ->and(sddBalance($this->account))->toBe(1000);
});

it('takes the money back once when the debtor bank returns a settled collection', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails()),
        FinventiTestKit::API . '/v3/payments/7002'       => Http::response(sddDetails([
            'id' => 7002, 'type' => 'PAYMENT_RETURN', 'direction' => 'OUTBOUND', 'parentPaymentId' => 7001, 'originReasonCode' => 'MD06',
        ])),
    ]);
    $payment = sddCollect($this->user, $this->account);
    $sync = app(FinventiStatusSync::class);
    $sync->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD'])));

    $return = FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7002, 'type' => 'Payment return', 'direction' => 'OUTBOUND', 'method' => 'SDD', 'amount' => 4999]));
    $sync->apply($return);
    $sync->apply($return);

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Returned)
        ->and($payment->reason_code)->toBe('MD06')
        ->and(sddBalance($this->account))->toBe(1000)
        ->and(LedgerPosting::query()->where('reference', "finventi:sdd:{$payment->uuid}:return")->count())->toBe(1);
});

it('opens a case when the money of a returned collection is no longer in the account', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails()),
        FinventiTestKit::API . '/v3/payments/7002'       => Http::response(sddDetails([
            'id' => 7002, 'type' => 'PAYMENT_RETURN', 'direction' => 'OUTBOUND', 'parentPaymentId' => 7001, 'originReasonCode' => 'MD01',
        ])),
    ]);
    $payment = sddCollect($this->user, $this->account);
    $sync = app(FinventiStatusSync::class);
    $sync->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD'])));
    LedgerBalances::seed($this->account->uuid, 'EUR', 100);

    $sync->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7002, 'type' => 'Payment return', 'direction' => 'OUTBOUND', 'method' => 'SDD', 'amount' => 4999])));

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Returned)
        ->and(sddBalance($this->account))->toBe(100)
        ->and(SepaException::query()->where('type', 'finventi_return_unbooked')->where('sepa_payment_id', $payment->id)->count())->toBe(1);
});

it('reverses a settled collection for an operator, taking the money from the customer first', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    Http::fake([
        FinventiTestKit::TOKEN_URL                                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment'           => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'                 => Http::response(sddDetails()),
        FinventiTestKit::API . '/v1/transactions/sdd/7001:reverse' => Http::response(['id' => 7003, 'cr_amount' => 4999]),
        FinventiTestKit::API . '/v3/payments/7003'                 => Http::response(sddDetails(['id' => 7003, 'type' => 'REVERSE_PAYMENT', 'direction' => 'OUTBOUND', 'parentPaymentId' => 7001])),
    ]);
    $payment = sddCollect($this->user, $this->account);
    $sync = app(FinventiStatusSync::class);
    $sync->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD'])));

    app(FinventiDirectDebitCollections::class)->reverse($payment->refresh(), 'MS02', $operator);
    expect(sddBalance($this->account))->toBe(1000)
        ->and($payment->refresh()->metadata['reversal']['state'])->toBe('sent');

    $sync->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7003, 'type' => 'Reverse payment', 'direction' => 'OUTBOUND', 'method' => 'SDD'])));

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Returned)
        ->and($payment->reason_code)->toBe('MS02')
        ->and(sddBalance($this->account))->toBe(1000);
});

it('gives the money back when Finventi refuses a reversal', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    Http::fake([
        FinventiTestKit::TOKEN_URL                                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment'           => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'                 => Http::response(sddDetails()),
        FinventiTestKit::API . '/v1/transactions/sdd/7001:reverse' => Http::response(['code' => 'REVERSAL_WINDOW_CLOSED'], 400),
    ]);
    $payment = sddCollect($this->user, $this->account);
    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD'])));

    expect(fn () => app(FinventiDirectDebitCollections::class)->reverse($payment->refresh(), 'MS02', $operator))->toThrow(SepaPaymentRefused::class);

    expect(sddBalance($this->account))->toBe(5999)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled);
});

it('gives the money back once when an operator closes a reversal with an unclear answer that Finventi does not have', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    Http::fake([
        FinventiTestKit::TOKEN_URL                                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment'           => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'                 => Http::response(sddDetails()),
        FinventiTestKit::API . '/v1/transactions/sdd/7001:reverse' => fn () => throw new ConnectionException('timed out'),
    ]);
    $payment = sddCollect($this->user, $this->account);
    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD'])));
    app(FinventiDirectDebitCollections::class)->reverse($payment->refresh(), 'MS02', $operator);
    expect(sddBalance($this->account))->toBe(1000)
        ->and($payment->refresh()->metadata['reversal']['state'])->toBe('unknown');

    app(FinventiDirectDebitCollections::class)->reject($payment, $operator, 'No reversal in the Finventi dashboard.');
    app(FinventiDirectDebitCollections::class)->finishBookings($payment->refresh());

    expect(sddBalance($this->account))->toBe(5999)
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(SepaException::query()->where('type', 'finventi_reversal_unclear')->where('status', SepaException::OPEN)->count())->toBe(0);
});

it('never holds a collection for a second signature, because Finventi does not sign direct debits', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails(['status' => 'TO_SIGN'])),
    ]);
    $payment = sddCollect($this->user, $this->account);
    $before = $payment->refresh()->status;

    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD', 'status' => 'TO_SIGN', 'amount' => 4999])));

    expect($payment->refresh()->metadata['awaiting_signature'] ?? null)->toBeNull()
        ->and($payment->status)->toBe($before)
        ->and(SepaException::query()->where('type', 'finventi_awaiting_signature')->count())->toBe(0)
        ->and(sddBalance($this->account))->toBe(1000);
});

it('refuses a collection for a customer without a completed identity check', function (): void {
    config(['sepa.identity_check_required' => true]);

    expect(fn () => sddCollect($this->user, $this->account))->toThrow(SepaPaymentRefused::class, 'Complete the identity check')
        ->and(SepaPayment::query()->count())->toBe(0)
        ->and(App\Domain\Sepa\Models\SepaAccountIban::query()->count())->toBe(0);
});

it('releases a held collection only to a customer who is clear now', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => Http::response(sddCreated()),
        FinventiTestKit::API . '/v3/payments/7001'       => Http::response(sddDetails()),
    ]);
    $payment = sddCollect($this->user, $this->account);
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD', 'HANS MUSTER']]);
    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 7001, 'direction' => 'INBOUND', 'method' => 'SDD', 'amount' => 4999])));
    $this->artisan('sepa:finventi-rails-sync')->assertSuccessful();
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    config(['sepa.screening.simulated_names' => ['HANS MUSTER', 'ONA ONAITE']]);
    app(CustomerScreening::class)->screen($this->user);

    expect(fn () => app(FinventiDirectDebitCollections::class)->release($payment->refresh(), $operator, 'The debtor is another person.'))
        ->toThrow(SepaOperatorRefused::class, 'not cleared by the sanctions check')
        ->and(sddBalance($this->account))->toBe(1000);

    app(CustomerScreening::class)->decide($this->user, 'cleared', $operator, 'Another person: other birth date.');
    app(FinventiDirectDebitCollections::class)->release($payment->refresh(), $operator, 'The debtor is another person.');
    app(FinventiDirectDebitCollections::class)->finishBookings($payment->refresh());

    expect(sddBalance($this->account))->toBe(5999);
});
