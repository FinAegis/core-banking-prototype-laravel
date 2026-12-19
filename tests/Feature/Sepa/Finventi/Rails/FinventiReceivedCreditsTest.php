<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Finventi\Rails\FinventiRailRouter;
use App\Domain\Sepa\Finventi\Rails\FinventiReceivedCredits;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiTransaction;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaFreezeDecisions;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    FinventiTestKit::enable();
    config(['sepa.finventi.swift.enabled' => true, 'sepa.finventi.swift.currencies' => 'EUR,USD', 'sepa.finventi.t2.enabled' => true]);
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'USD', 1000);
    LedgerBalances::seed($this->account->uuid, 'EUR', 1000);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
});

/**
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function receivedDetails(string $iban, array $overrides = []): array
{
    return FinventiTestKit::payment(array_replace([
        'id'                               => 9501,
        'scheme'                           => 'SWIFT',
        'type'                             => 'PAYMENT',
        'direction'                        => 'INBOUND',
        'status'                           => 'COMPLETED',
        'endToEndId'                       => 'INV-77',
        'instructedAmount'                 => 250000,
        'instructedCurrency'               => 'USD',
        'settlementAmount'                 => 250000,
        'settlementCurrency'               => 'USD',
        'settlementCurrencyFractionDigits' => 2,
        'debtor'                           => ['name' => 'Payer Inc', 'account' => ['otherAccount' => ['id' => '0012345678']], 'agent' => ['bic' => 'CHASUS33XXX']],
        'creditor'                         => ['name' => 'Ona Onaite', 'account' => ['iban' => $iban]],
        'purpose'                          => 'Invoice 77',
    ], $overrides));
}

function receivedNotice(int $id, string $status, string $method = 'SWIFT', string $type = 'Payment', string $direction = 'INBOUND'): FinventiNotice
{
    return FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => $id, 'type' => $type, 'direction' => $direction, 'status' => $status, 'method' => $method, 'end_to_end_id' => 'INV-77', 'currency' => 'USD', 'amount' => 250000]));
}

function receivedRow(): SepaPayment
{
    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('message_id', FinventiIds::railMessageId('FNVX', 9501))->firstOrFail();
}

function receivedBalance(Account $account, string $asset = 'USD'): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance($asset);
}

it('credits a received SWIFT payment once, in its own currency', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban)),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(receivedNotice(9501, 'Completed'));
    $sync->apply(receivedNotice(9501, 'Completed'));

    $row = receivedRow();
    expect($row->scheme)->toBe(SepaScheme::Swift)
        ->and($row->status)->toBe(SepaPaymentStatus::Credited)
        ->and($row->currency)->toBe('USD')
        ->and($row->debtor_iban)->toBe('0012345678')
        ->and(receivedBalance($this->account))->toBe(251000)
        ->and(LedgerPosting::query()->where('reference', 'finventi:in:' . FinventiIds::railMessageId('FNVX', 9501))->count())->toBe(1)
        ->and(SepaPayment::query()->count())->toBe(1);
});

it('credits a received T2 payment in euro', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban, ['scheme' => 'T2', 'settlementCurrency' => 'EUR', 'instructedCurrency' => 'EUR', 'settlementAmount' => 70000])),
    ]);

    app(FinventiReceivedCredits::class)->receive(FinventiNotice::fromPayment(receivedDetails($this->iban, ['scheme' => 'T2', 'settlementCurrency' => 'EUR', 'settlementAmount' => 70000])), receivedDetails($this->iban, ['scheme' => 'T2', 'settlementCurrency' => 'EUR', 'settlementAmount' => 70000]));

    expect(receivedRow()->scheme)->toBe(SepaScheme::T2)
        ->and(receivedRow()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(receivedBalance($this->account, 'EUR'))->toBe(71000);
});

it('sends a payment for an IBAN we do not have back with AC01', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                         => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501/returns' => Http::response(['id' => 9502], 201),
        FinventiTestKit::API . '/v3/payments/9501'         => Http::response(receivedDetails('LT601234500000099999')),
    ]);

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(receivedRow()->reason_code)->toBe('AC01');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/9501/returns')
        && $request['reason'] === 'AC01' && ($request->header('Idempotency-Key')[0] ?? '') !== '');
});

it('sends a payment in a currency we do not hold back with a narrative', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                         => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501/returns' => Http::response(['id' => 9502], 201),
        FinventiTestKit::API . '/v3/payments/9501'         => Http::response(receivedDetails($this->iban, ['settlementCurrency' => 'CHF'])),
    ]);

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(receivedRow()->reason_code)->toBe('NARR');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/9501/returns')
        && $request['reason'] === 'NARR' && is_string($request['additionalInfo']) && mb_strlen($request['additionalInfo']) <= 105);
});

it('freezes a payment from a listed payer, never crediting or returning it', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban, ['debtor' => ['name' => 'Sanctioned Person', 'account' => ['iban' => 'DE89370400440532013000']]])),
    ]);

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(receivedBalance($this->account))->toBe(1000)
        ->and(SepaException::query()->where('type', 'screening_hit')->count())->toBe(1);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/returns'));
});

it('completes a payment held for review once the checks pass, and credits it on completion', function (): void {
    $held = receivedDetails($this->iban, ['status' => 'ACCEPTED', 'statusReason' => ['code' => 'pending_review', 'message' => null]]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501/review-action' => Http::response([], 200),
        FinventiTestKit::API . '/v3/payments/9501'               => Http::sequence()->push($held)->push(receivedDetails($this->iban)),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(receivedNotice(9501, 'Accepted'));
    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Received)
        ->and(receivedBalance($this->account))->toBe(1000);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/review-action') && $request['action'] === 'COMPLETE');

    $sync->apply(receivedNotice(9501, 'Completed'));
    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(receivedBalance($this->account))->toBe(251000);
});

it('returns a payment held for review when the account is frozen, and never credits it on completion', function (): void {
    Account::query()->where('uuid', $this->account->uuid)->update(['frozen' => true]);
    $held = receivedDetails($this->iban, ['status' => 'ACCEPTED', 'statusReason' => ['code' => 'pending_review']]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501/review-action' => Http::response([], 200),
        FinventiTestKit::API . '/v3/payments/9501'               => Http::sequence()->push($held)->push(receivedDetails($this->iban)),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(receivedNotice(9501, 'Accepted'));
    $sync->apply(receivedNotice(9501, 'Completed'));

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(receivedRow()->reason_code)->toBe('AC06')
        ->and(receivedBalance($this->account))->toBe(1000);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/review-action') && $request['action'] === 'RETURN' && $request['returnReason'] === 'AC06');
});

it('waits for the cover of a payment awaiting cover', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban, ['status' => 'ACCEPTED', 'statusReason' => ['code' => 'awaiting_cover']])),
    ]);

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Accepted'));

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Received);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'review-action'));
});

it('returns a credited payment for an operator, taking the money first', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    Http::fake([
        FinventiTestKit::TOKEN_URL                         => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501/returns' => Http::response(['id' => 9502], 201),
        FinventiTestKit::API . '/v3/payments/9501'         => Http::response(receivedDetails($this->iban)),
        FinventiTestKit::API . '/v3/payments/9502'         => Http::response(receivedDetails($this->iban, ['id' => 9502, 'type' => 'PAYMENT_RETURN', 'direction' => 'OUTBOUND', 'status' => 'COMPLETED', 'parentPaymentId' => 9501])),
    ]);
    $sync = app(FinventiStatusSync::class);
    $sync->apply(receivedNotice(9501, 'Completed'));

    app(FinventiReceivedCredits::class)->returnCredited(receivedRow(), 'DUPL', null, $operator);
    expect(receivedBalance($this->account))->toBe(1000);

    $sync->apply(receivedNotice(9502, 'Completed', 'SWIFT', 'Payment return', 'OUTBOUND'));
    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Returned)
        ->and(receivedRow()->reason_code)->toBe('DUPL')
        ->and(receivedBalance($this->account))->toBe(1000);
});

it('leaves received SWIFT payments to the operator case while the switch is off', function (): void {
    config(['sepa.finventi.swift.enabled' => false]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban)),
    ]);
    $details = receivedDetails($this->iban);

    expect(app(FinventiRailRouter::class)->claim(FinventiNotice::fromPayment($details), $details))->toBeFalse();

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(receivedBalance($this->account))->toBe(1000)
        ->and(LedgerPosting::query()->where('reference', 'like', 'finventi:in:%')->count())->toBe(0)
        ->and(SepaException::query()->where('type', 'finventi_not_sepa')->count())->toBe(1);
});

it('keeps the same Finventi id of two tenants apart as two received payments', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban)),
    ]);

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));
    $sandboxId = FinventiIds::railMessageId('FNVX', 9501);

    config(['sepa.finventi.environment' => 'production']);
    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));
    $productionId = FinventiIds::railMessageId('FNVX', 9501);

    expect($productionId)->not->toBe($sandboxId)
        ->and(SepaPayment::query()->whereIn('message_id', [$sandboxId, $productionId])->count())->toBe(2)
        ->and(receivedBalance($this->account))->toBe(501000)
        ->and(SepaFinventiTransaction::query()->withoutGlobalScopes()->where('finventi_id', 9501)->count())->toBe(2);
});

it('keeps the UETR of a received T2 payment, and of a received SWIFT payment', function (string $scheme, string $block): void {
    $uetr = 'f81d4fae-7dec-41d0-a765-00a0c91e6bf6';
    $details = receivedDetails($this->iban, ['scheme' => $scheme, 'settlementCurrency' => 'EUR', $block => ['uetr' => $uetr]]);

    app(FinventiReceivedCredits::class)->receive(FinventiNotice::fromPayment($details), $details);

    expect(receivedRow()->uetr)->toBe($uetr);
})->with([
    'T2'    => ['T2', 't2'],
    'SWIFT' => ['SWIFT', 'swift'],
]);

it('freezes a payment from a bank in a blocked country whatever the names, and marks why', function (): void {
    config(['sepa.screening.blocked_countries' => ['RU']]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban, ['debtor' => ['name' => 'Payer Inc', 'account' => ['otherAccount' => ['id' => '40702810000000001234']], 'agent' => ['bic' => 'SABRRUMMXXX']]])),
    ]);

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));

    $case = SepaException::query()->where('type', 'screening_hit')->sole();
    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(receivedRow()->metadata['sanctions_hit']['list'])->toBe('Country measure')
        ->and($case->details['via'])->toBe('country');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/returns'));
});

it('marks a hit found in the purpose text of a received payment', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban, ['purpose' => 'On behalf of Sanctioned Person'])),
    ]);

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(receivedRow()->metadata['sanctions_hit']['via'])->toBe('remittance');
});

it('releases a frozen payment only to a customer who is clear now', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban, ['debtor' => ['name' => 'Sanctioned Person', 'account' => ['iban' => 'DE89370400440532013000']]])),
    ]);
    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'ONA ONAITE']]);
    app(CustomerScreening::class)->screen($this->user);

    expect(fn () => app(FinventiReceivedCredits::class)->release(receivedRow(), $operator, 'The payer is another person.'))
        ->toThrow(SepaOperatorRefused::class, 'not cleared by the sanctions check')
        ->and(receivedBalance($this->account))->toBe(1000);

    app(CustomerScreening::class)->decide($this->user, 'cleared', $operator, 'Another person: other birth date.');
    app(FinventiReceivedCredits::class)->release(receivedRow(), $operator, 'The payer is another person.');

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(receivedBalance($this->account))->toBe(251000);
});

it('releases a frozen payment whose freeze was confirmed only with the number of the authority\'s authorisation', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban, ['debtor' => ['name' => 'Sanctioned Person', 'account' => ['iban' => 'DE89370400440532013000']]])),
    ]);
    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));
    $officer = User::factory()->create(['email' => 'officer@example.test']);
    $officer->assignRole('admin');
    $officer->assignRole('compliance_officer');
    app(SepaFreezeDecisions::class)->confirm(receivedRow(), $officer, 'The payer is the listed person.', SepaFreezeDecisions::NOTICE_SANCTIONS);

    $this->artisan('sepa:finventi-rail-action', ['action' => 'release', 'payment' => receivedRow()->uuid, '--note' => 'Allowed.', '--operator-email' => 'officer@example.test'])
        ->expectsOutputToContain('authorisation from the Financial Crime Investigation Service')
        ->assertFailed();
    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(receivedBalance($this->account))->toBe(1000);

    $this->artisan('sepa:finventi-rail-action', ['action' => 'release', 'payment' => receivedRow()->uuid, '--note' => 'Allowed.', '--operator-email' => 'officer@example.test', '--authorisation' => 'FNTT-2026-30'])
        ->assertSuccessful();

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(receivedBalance($this->account))->toBe(251000)
        ->and(receivedRow()->metadata['release_authorisation']['reference'] ?? null)->toBe('FNTT-2026-30')
        ->and(((array) AuditLog::query()->where('action', 'sepa.finventi_received_released')->sole()->metadata)['authorisation'] ?? null)->toBe('FNTT-2026-30');
});

it('freezes a payment for a confirmed listed customer whose accounts are frozen, never sending it back', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban)),
    ]);
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'ONA ONAITE']]);
    app(CustomerScreening::class)->screen($this->user);
    app(CustomerScreening::class)->decide($this->user, 'confirmed', $operator, 'Same person as the listed one.');
    expect($this->account->refresh()->frozen)->toBeTrue();

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));

    expect(receivedRow()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(receivedBalance($this->account))->toBe(1000);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/returns'));
});

it('opens a sanctions case for money that arrives for a confirmed listed customer, so its report task opens', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban)),
    ]);
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'ONA ONAITE']]);
    app(CustomerScreening::class)->screen($this->user);
    app(CustomerScreening::class)->decide($this->user, 'confirmed', $operator, 'Same person as the listed one.');

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    $payment = receivedRow();
    expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(SepaException::query()->where('sepa_payment_id', $payment->id)->where('type', 'screening_hit')->count())->toBe(1)
        ->and(App\Domain\Sepa\Models\SepaSanctionsReport::query()->where('sepa_payment_id', $payment->id)->value('kind'))->toBe('frozen_account_credit');
});

it('treats money for a member account of a confirmed business like money for the confirmed customer', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9501' => Http::response(receivedDetails($this->iban)),
    ]);
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    $owner = User::factory()->create(['name' => 'Rasa Steponaviciute']);
    $team = App\Models\Team::factory()->create(['user_id' => $owner->id, 'personal_team' => true, 'is_business_organization' => true]);
    $team->users()->attach($this->user, ['role' => 'editor']);
    $this->account->forceFill(['team_id' => $team->id])->save();
    config(['sepa.screening.simulated_names' => ['LISTED OWNER']]);
    $business = app(App\Domain\Sepa\Services\SepaBusinessCustomers::class);
    $business->saveDetails($operator, $team, 'UAB Pavyzdys', '305123456', 'LT');
    $business->addPerson($operator, $team, App\Domain\Sepa\Models\SepaBusinessPerson::BENEFICIAL_OWNER, 'Listed Owner', '1961-05-06', '100', 'LT');
    app(CustomerScreening::class)->screen($owner);
    app(CustomerScreening::class)->decide($owner, 'confirmed', $operator, 'The owner is the listed person.');

    app(FinventiStatusSync::class)->apply(receivedNotice(9501, 'Completed'));
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    $payment = receivedRow();
    $case = SepaException::query()->where('sepa_payment_id', $payment->id)->where('type', 'screening_hit')->sole();
    expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
        ->and($case->details['matched_name'] ?? null)->toBe('LISTED OWNER')
        ->and($case->details['business_owner_id'] ?? null)->toBe($owner->id)
        ->and(App\Domain\Sepa\Models\SepaSanctionsReport::query()->where('sepa_payment_id', $payment->id)->value('kind'))->toBe('frozen_account_credit');
});
