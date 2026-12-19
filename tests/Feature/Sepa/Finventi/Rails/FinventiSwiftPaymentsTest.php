<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Exceptions\SepaRecallRefused;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiSigning;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Finventi\Rails\FinventiSwiftPayments;
use App\Domain\Sepa\Finventi\Rails\SwiftTransfer;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;
use Tests\Support\RefusalCode;

beforeEach(function (): void {
    FinventiTestKit::enable();
    config([
        'sepa.finventi.swift.enabled'         => true,
        'sepa.finventi.swift.currencies'      => 'EUR,USD',
        'sepa.finventi.swift.settlement_iban' => 'LT111000011101001000',
    ]);
    Http::preventStrayRequests();
    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(8, 0));
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'USD', 500000);
    KycVerification::create([
        'user_id'           => $this->user->id,
        'type'              => KycVerification::TYPE_IDENTITY,
        'status'            => KycVerification::STATUS_COMPLETED,
        'provider'          => 'ondato',
        'verification_data' => [],
        'city'              => 'Vilnius',
        'country'           => 'LT',
    ]);
});

/**
 * @param array<string, mixed> $overrides
 */
function swiftSend(User $user, Account $account, array $overrides = []): SepaPayment
{
    $input = array_replace([
        'accountUuid'     => $account->uuid,
        'currency'        => 'USD',
        'amount'          => '1250.50',
        'creditorName'    => 'Recipient Ltd',
        'creditorAccount' => 'GB82WEST12345698765432',
        'creditorBic'     => null,
        'creditorCountry' => 'GB',
        'creditorTown'    => 'London',
        'remittanceInfo'  => 'Invoice INV-2026-001',
        'idempotencyKey'  => 'swift-key-1',
    ], $overrides);

    return app(FinventiSwiftPayments::class)->send($user, new SwiftTransfer(...$input));
}

function swiftBalance(Account $account, string $asset = 'USD'): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance($asset);
}

/**
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function swiftDetails(SepaPayment $payment, array $overrides = []): array
{
    return FinventiTestKit::payment(array_replace([
        'id'                 => 9001,
        'scheme'             => 'SWIFT',
        'direction'          => 'OUTBOUND',
        'endToEndId'         => $payment->end_to_end_id,
        'instructedAmount'   => 125050,
        'settlementAmount'   => 125050,
        'instructedCurrency' => 'USD',
        'settlementCurrency' => 'USD',
    ], $overrides));
}

function swiftNotice(int $id, string $status, string $type = 'Payment', string $direction = 'OUTBOUND', string $endToEndId = 'E2E'): FinventiNotice
{
    return FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => $id, 'type' => $type, 'direction' => $direction, 'status' => $status, 'method' => 'SWIFT', 'end_to_end_id' => $endToEndId, 'currency' => 'USD', 'amount' => 125050]));
}

it('debits the customer once and sends the transfer with its address, settlement and charges', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);

    $payment = swiftSend($this->user, $this->account);

    expect($payment->scheme)->toBe(SepaScheme::Swift)
        ->and($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and($payment->currency)->toBe('USD')
        ->and($payment->amount_cents)->toBe(125050)
        ->and(swiftBalance($this->account))->toBe(374950)
        ->and(LedgerPosting::query()->where('reference', "finventi:swift:{$payment->uuid}")->count())->toBe(1);

    Http::assertSent(function (Request $request) use ($payment): bool {
        if (! str_ends_with($request->url(), '/v2/transactions/swift')) {
            return false;
        }

        return $request['amount'] === 125050
            && $request['currency'] === 'USD'
            && $request['priority'] === 'NORM'
            && $request['endToEndId'] === $payment->end_to_end_id
            && $request['debtor']['name'] === 'Ona Onaite'
            && $request['debtor']['address'] === ['townName' => 'Vilnius', 'country' => 'LT']
            && $request['creditor']['iban'] === 'GB82WEST12345698765432'
            && $request['creditor']['address'] === ['townName' => 'London', 'country' => 'GB']
            && $request['settlement'] === ['method' => 'INDA', 'date' => '2026-12-14', 'iban' => 'LT111000011101001000']
            && $request['charges'] === ['bearer' => 'SHAR']
            && $request['remittance'] === 'Invoice INV-2026-001'
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $request->header('Idempotency-Key')[0] ?? '') === 1;
    });
});

it('returns the first transfer for a repeated idempotency key and sends nothing more', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);

    $first = swiftSend($this->user, $this->account);
    $second = swiftSend($this->user, $this->account);

    expect($second->uuid)->toBe($first->uuid)
        ->and(swiftBalance($this->account))->toBe(374950);
    Http::assertSentCount(2);
});

it('sends to an account that is not an IBAN with the bank BIC', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);

    swiftSend($this->user, $this->account, ['creditorAccount' => '0012345678', 'creditorBic' => 'CHASUS33XXX', 'creditorCountry' => 'US', 'creditorTown' => 'New York']);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v2/transactions/swift')
        && $request['creditor']['otherAccount'] === ['id' => '0012345678']
        && $request['creditor']['agentBic'] === 'CHASUS33XXX'
        && ! isset($request['creditor']['iban']));
});

it('refuses details that cannot make a valid transfer', function (array $overrides, string $code): void {
    expect(RefusalCode::of(fn () => swiftSend($this->user, $this->account, $overrides)))->toBe($code);
    expect(SepaPayment::query()->count())->toBe(0)
        ->and(swiftBalance($this->account))->toBe(500000);
})->with([
    'a currency that is not offered'      => [['currency' => 'GBP'], 'ERR_FINVENTI_005'],
    'a currency that is not an asset'     => [['currency' => 'usd'], 'ERR_FINVENTI_005'],
    'more decimals than the currency has' => [['amount' => '1.505'], 'ERR_SEPA_002'],
    'a zero amount'                       => [['amount' => '0.00'], 'ERR_SEPA_002'],
    'no payee name'                       => [['creditorName' => ' '], 'ERR_FINVENTI_006'],
    'no payee town'                       => [['creditorTown' => ''], 'ERR_FINVENTI_006'],
    'a payee country that is not a code'  => [['creditorCountry' => 'Britain'], 'ERR_FINVENTI_006'],
    'a non-IBAN account without a BIC'    => [['creditorAccount' => '0012345678'], 'ERR_FINVENTI_006'],
    'a bad BIC'                           => [['creditorAccount' => '0012345678', 'creditorBic' => 'CHASE'], 'ERR_FINVENTI_006'],
]);

it('refuses a transfer while the switch is off', function (): void {
    config(['sepa.finventi.swift.enabled' => false]);

    expect(RefusalCode::of(fn () => swiftSend($this->user, $this->account)))->toBe('ERR_FINVENTI_001');
});

it('refuses a transfer when the customer has no address from the identity check', function (): void {
    KycVerification::query()->where('user_id', $this->user->id)->delete();

    expect(RefusalCode::of(fn () => swiftSend($this->user, $this->account)))->toBe('ERR_FINVENTI_007');
});

it('refuses a transfer larger than the balance and books nothing', function (): void {
    expect(RefusalCode::of(fn () => swiftSend($this->user, $this->account, ['amount' => '6000.00'])))->toBe('ERR_SEPA_003');
    expect(SepaPayment::query()->count())->toBe(0);
});

it('holds a transfer to a listed name, and an operator can send it or refuse it', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);
    $operator = User::factory()->create();
    $operator->assignRole('admin');

    $held = swiftSend($this->user, $this->account, ['creditorName' => 'Sanctioned Person']);
    expect($held->status)->toBe(SepaPaymentStatus::Held)
        ->and(swiftBalance($this->account))->toBe(374950)
        ->and(SepaException::query()->where('type', 'screening_hit')->where('sepa_payment_id', $held->id)->count())->toBe(1)
        ->and(SepaOperatorActions::outcomesFor($held))->toBe([]);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v2/transactions/swift'));

    app(FinventiSwiftPayments::class)->decideHeld($held, 'sent', $operator, 'Another person: different country and birth year.');
    expect($held->refresh()->status)->toBe(SepaPaymentStatus::Submitted);

    // The cleared match covers that payee only; another account is held again.
    $refused = swiftSend($this->user, $this->account, ['creditorName' => 'Sanctioned Person', 'creditorAccount' => 'DE89370400440532013000', 'idempotencyKey' => 'swift-key-2']);
    expect($refused->status)->toBe(SepaPaymentStatus::Held);
    app(FinventiSwiftPayments::class)->decideHeld($refused, 'rejected', $operator, 'The same person as the listed one.');
    expect($refused->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(swiftBalance($this->account))->toBe(374950);
});

it('sends a held transfer only after a second approval while four eyes are on', function (): void {
    config(['sepa.four_eyes_required' => true]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9002, 'status' => 'Created']),
    ]);
    $maker = User::factory()->create();
    $maker->assignRole('admin');
    $checker = User::factory()->create();
    $checker->assignRole('admin');
    $checker->assignRole('compliance_officer');
    $held = swiftSend($this->user, $this->account, ['creditorName' => 'Sanctioned Person']);

    expect(fn () => app(FinventiSwiftPayments::class)->decideHeld($held, 'sent', $checker, 'Directly.'))
        ->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class, 'second approval');
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v2/transactions/swift'));

    $approval = app(App\Domain\Sepa\Services\SepaApprovals::class)->request(App\Domain\Sepa\Services\SepaApprovals::SEND_HELD, $held, 'Another person: different birth year.', $maker, 'panel');
    app(App\Domain\Sepa\Services\SepaApprovals::class)->approve($approval, $checker, 'Agreed.');

    expect($held->refresh()->status)->toBe(SepaPaymentStatus::Submitted);

    // Refusing a held transfer stays a decision of one administrator.
    $refused = swiftSend($this->user, $this->account, ['creditorName' => 'Sanctioned Person', 'creditorAccount' => 'DE89370400440532013000', 'idempotencyKey' => 'swift-key-3']);
    app(FinventiSwiftPayments::class)->decideHeld($refused, 'rejected', $maker, 'The same person as the listed one.');
    expect($refused->refresh()->status)->toBe(SepaPaymentStatus::Rejected);
});

it('does not record a held transfer as approved when another operator refused it at the same moment', function (): void {
    config(['sepa.four_eyes_required' => true]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9003, 'status' => 'Created']),
    ]);
    $maker = User::factory()->create();
    $maker->assignRole('admin');
    $checker = User::factory()->create();
    $checker->assignRole('admin');
    $checker->assignRole('compliance_officer');
    $held = swiftSend($this->user, $this->account, ['creditorName' => 'Sanctioned Person']);
    $approval = app(App\Domain\Sepa\Services\SepaApprovals::class)->request(App\Domain\Sepa\Services\SepaApprovals::SEND_HELD, $held, 'A namesake.', $maker, 'panel');

    // The other operator's refusal lands while the approval checks the payer.
    App\Domain\Sepa\Models\SepaCustomerScreening::retrieved(function () use ($held): void {
        SepaPayment::query()->whereKey($held->id)->toBase()->update(['status' => SepaPaymentStatus::Rejected->value, 'reason_code' => 'LEGL']);
    });

    expect(fn () => app(App\Domain\Sepa\Services\SepaApprovals::class)->approve($approval, $checker, 'Agreed.'))
        ->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class, 'did not change');
    expect($approval->refresh()->status)->toBe(App\Domain\Sepa\Models\SepaApproval::FAILED)
        ->and(App\Domain\Compliance\Models\AuditLog::query()->where('action', 'sepa.approval_approved')->count())->toBe(0);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v2/transactions/swift'));
});

it('refunds a transfer Finventi refuses at creation', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['code' => 'INVALID_BIC'], 400),
    ]);

    $payment = swiftSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('NOT_SENT')
        ->and(swiftBalance($this->account))->toBe(500000);
});

it('keeps a transfer without an answer submitted and the money taken', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => fn () => throw new ConnectionException('timed out'),
    ]);

    $payment = swiftSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(swiftBalance($this->account))->toBe(374950);
});

it('settles a completed transfer and refunds a rejected one once', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::sequence()->push(['transactionId' => 9001, 'status' => 'Created'])->push(['transactionId' => 9002, 'status' => 'Created']),
    ]);
    $settled = swiftSend($this->user, $this->account);
    $rejected = swiftSend($this->user, $this->account, ['idempotencyKey' => 'swift-key-2']);
    Http::fake([
        FinventiTestKit::API . '/v3/payments/9001' => Http::response(swiftDetails($settled, ['status' => 'COMPLETED'])),
        FinventiTestKit::API . '/v3/payments/9002' => Http::response(swiftDetails($rejected, ['id' => 9002, 'status' => 'REJECTED', 'statusReason' => ['code' => 'AC01']])),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(swiftNotice(9001, 'Completed', endToEndId: $settled->end_to_end_id));
    $sync->apply(swiftNotice(9002, 'Rejected', endToEndId: $rejected->end_to_end_id));
    $sync->apply(swiftNotice(9002, 'Rejected', endToEndId: $rejected->end_to_end_id));

    expect($settled->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and($rejected->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($rejected->reason_code)->toBe('AC01')
        ->and(swiftBalance($this->account))->toBe(374950)
        ->and(SepaPayment::query()->where('direction', 'incoming')->count())->toBe(0);
});

it('refunds the returned amount once when the bank sends a transfer back', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);
    $payment = swiftSend($this->user, $this->account);
    Http::fake([
        FinventiTestKit::API . '/v3/payments/9001' => Http::response(swiftDetails($payment, ['status' => 'COMPLETED'])),
        FinventiTestKit::API . '/v3/payments/9010' => Http::response(swiftDetails($payment, ['id' => 9010, 'type' => 'PAYMENT_RETURN', 'direction' => 'INBOUND', 'status' => 'COMPLETED', 'parentPaymentId' => 9001, 'settlementAmount' => 124000, 'originReasonCode' => 'AC04'])),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(swiftNotice(9001, 'Completed', endToEndId: $payment->end_to_end_id));
    $return = swiftNotice(9010, 'Completed', 'Payment return', 'INBOUND', $payment->end_to_end_id);
    $sync->apply($return);
    $sync->apply($return);

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Returned)
        ->and($payment->reason_code)->toBe('AC04')
        ->and(swiftBalance($this->account))->toBe(374950 + 124000)
        ->and(SepaPayment::query()->where('direction', 'incoming')->count())->toBe(0);
});

it('links the transfer from the documented transactionId and from a result wrapper', function (array $answer): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response($answer),
    ]);

    $payment = swiftSend($this->user, $this->account);

    expect(App\Domain\Sepa\Models\SepaFinventiTransaction::query()->where('finventi_id', 9001)->value('sepa_payment_uuid'))->toBe($payment->uuid);
})->with([
    'documented' => [['transactionId' => 9001, 'status' => 'Created', 'amount' => 125050, 'currency' => 'USD']],
    'wrapped'    => [['result' => ['id' => 9001, 'status' => 'Created']]],
]);

it('holds a transfer that waits for a second signature for the operator, and refunds it once when an admin cancels it', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    Http::fake([
        FinventiTestKit::TOKEN_URL                          => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift'     => Http::response(['transactionId' => 9001, 'status' => 'Created']),
        FinventiTestKit::API . '/v3/payments/cancellations' => Http::response(['results' => [['paymentId' => 9001, 'status' => 'ACCEPTED']]]),
    ]);
    $payment = swiftSend($this->user, $this->account);
    Http::fake([
        FinventiTestKit::API . '/v3/payments/9001' => fn () => Http::response(swiftDetails($payment, [
            'status' => Http::recorded(fn (Request $sent): bool => str_ends_with($sent->url(), '/v3/payments/cancellations'))->isEmpty() ? 'TO_SIGN' : 'CANCELLED',
        ])),
    ]);

    app(FinventiStatusSync::class)->apply(swiftNotice(9001, 'TO_SIGN', endToEndId: $payment->end_to_end_id));

    expect($payment->refresh()->metadata['awaiting_signature'] ?? null)->toBeTrue()
        ->and($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(SepaException::query()->where('type', 'finventi_awaiting_signature')->where('sepa_payment_id', $payment->id)->count())->toBe(1)
        ->and(app(FinventiSigning::class)->waiting()->pluck('id')->all())->toBe([$payment->id]);

    app(FinventiSigning::class)->cancel($payment, $admin);

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(swiftBalance($this->account))->toBe(500000)
        ->and(LedgerPosting::query()->where('reference', "finventi:swift:{$payment->uuid}:refund")->count())->toBe(1);
});

it('refuses to recall a settled SWIFT transfer as if it were a SEPA credit transfer', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);
    $payment = swiftSend($this->user, $this->account);
    Http::fake([FinventiTestKit::API . '/v3/payments/9001' => Http::response(swiftDetails($payment, ['status' => 'COMPLETED']))]);
    app(FinventiStatusSync::class)->apply(swiftNotice(9001, 'Completed', endToEndId: $payment->end_to_end_id));
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled);
    $sent = count(Http::recorded());

    expect(fn () => app(SepaRecallService::class)->recallOutgoing($payment, 'DUPL', $admin))->toThrow(SepaRecallRefused::class);

    expect($payment->refresh()->metadata['recall'] ?? null)->toBeNull()
        ->and(count(Http::recorded()))->toBe($sent);
});

it('refuses a transfer from a customer without a completed identity check', function (): void {
    config(['sepa.identity_check_required' => true]);

    expect(fn () => swiftSend($this->user, $this->account))->toThrow(SepaPaymentRefused::class, 'Complete the identity check')
        ->and(SepaPayment::query()->count())->toBe(0)
        ->and(App\Domain\Sepa\Models\SepaAccountIban::query()->count())->toBe(0);
});

it('holds a transfer to a bank in a blocked country whatever the names, and stores no clearance when it is sent', function (array $overrides): void {
    config(['sepa.screening.blocked_countries' => ['RU']]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);
    $operator = User::factory()->create();
    $operator->assignRole('admin');

    $held = swiftSend($this->user, $this->account, $overrides);

    expect($held->status)->toBe(SepaPaymentStatus::Held)
        ->and($held->metadata['screening_hit']['list'])->toBe('Country measure')
        ->and($held->metadata['screening_hit']['entity_key'])->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v2/transactions/swift'));

    app(FinventiSwiftPayments::class)->decideHeld($held, 'sent', $operator, 'Humanitarian payment, licence checked.');
    expect(App\Domain\Sepa\Models\SepaScreeningClearance::query()->count())->toBe(0);
})->with([
    'the creditor country' => [['creditorName' => 'Romashka Trading', 'creditorAccount' => '40702810000000001234', 'creditorBic' => 'SABRRUMM', 'creditorCountry' => 'RU', 'creditorTown' => 'Moscow']],
    'only the BIC'         => [['creditorName' => 'Romashka Trading', 'creditorAccount' => '40702810000000001234', 'creditorBic' => 'SABRRUMMXXX', 'creditorCountry' => 'GB']],
]);

it('marks a hit found in the purpose text, and stores no clearance when it is sent', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);
    $operator = User::factory()->create();
    $operator->assignRole('admin');

    $held = swiftSend($this->user, $this->account, ['remittanceInfo' => 'For Sanctioned Person']);
    $case = SepaException::query()->where('type', 'screening_hit')->where('sepa_payment_id', $held->id)->sole();
    expect($held->status)->toBe(SepaPaymentStatus::Held)
        ->and($held->metadata['screening_hit']['via'])->toBe('remittance')
        ->and($case->details['via'])->toBe('remittance');

    app(FinventiSwiftPayments::class)->decideHeld($held, 'sent', $operator, 'A namesake, checked with the customer.');
    expect(App\Domain\Sepa\Models\SepaScreeningClearance::query()->count())->toBe(0);
});
