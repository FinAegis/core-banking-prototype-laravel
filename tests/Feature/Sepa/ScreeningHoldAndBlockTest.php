<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Tests\Support\LedgerBalances;

/*
 * A listed customer sends and receives no SEPA money; an ordinary payment to
 * a listed name waits for an operator, who sends or refuses it.
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD'],
    ]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

/**
 * @return array{0: User, 1: Account}
 */
function holdCustomer(string $name): array
{
    $user = User::factory()->create(['name' => $name]);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    return [$user, $account];
}

function holdBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function holdSend(User $user, Account $account, string $creditor, SepaScheme $scheme, string $key): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: $creditor,
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '12.50',
        remittanceInfo: null,
        idempotencyKey: $key,
        scheme: $scheme,
        payeeCheckAccepted: true,
    ));
}

function holdPacs008Count(): int
{
    return SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'pacs.008')->count();
}

it('refuses every payment of a listed customer, instant ones too', function (SepaScheme $scheme): void {
    [$user, $account] = holdCustomer('Sanctioned Person');

    expect(fn () => holdSend($user, $account, 'Hans Muster', $scheme, 'block-' . $scheme->value))
        ->toThrow(SepaPaymentRefused::class, 'SEPA payments are stopped for this account while a compliance check is open. Please contact support.');

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(holdBalance($account))->toBe(10000)
        ->and(SepaException::query()->where('type', 'customer_screening_hit')->count())->toBe(1);
})->with([
    'ordinary' => [SepaScheme::Sct],
    'instant'  => [SepaScheme::SctInst],
]);

it('freezes money for a listed customer, instant payments too', function (SepaScheme $scheme): void {
    [, $account] = holdCustomer('Sanctioned Person');

    $endToEndId = app(SimulatorTransport::class)->deliverIncoming('Petras Petraitis', Iban::fromString('DE89370400440532013000'), app(IbanAllocator::class)->forAccount($account), '40.00', 'Rent', $scheme);
    if ($scheme === SepaScheme::Sct) {
        app(SimulatorTransport::class)->runCycle();
    }
    $payment = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();

    expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(holdBalance($account))->toBe(10000)
        ->and($payment->metadata['sanctions_hit']['kind'] ?? null)->toBe('customer');
})->with([
    'ordinary' => [SepaScheme::Sct],
    'instant'  => [SepaScheme::SctInst],
]);

it('sends a held payment once when the operator clears it, and does not hold the next one', function (): void {
    [$user, $account] = holdCustomer('Ona Onaite');
    $payment = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-1');
    expect($payment->status)->toBe(SepaPaymentStatus::Held);

    $actions = app(SepaOperatorActions::class);
    expect(SepaOperatorActions::outcomesFor($payment))->toBe(['sent', 'rejected'])
        ->and($actions->decide($payment, 'sent', $this->admin, 'Another person: a German shop of that name.'))->toBeTrue()
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(holdPacs008Count())->toBe(1)
        ->and(fn () => $actions->decide($payment, 'sent', $this->admin, 'Again.'))->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class);

    expect(holdPacs008Count())->toBe(1)
        ->and(SepaScreeningClearance::query()->where('kind', 'counterparty')->count())->toBe(1)
        ->and(SepaException::query()->where('type', 'screening_hit')->value('status'))->toBe(SepaException::RESOLVED);

    $next = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-2');
    expect($next->status)->toBe(SepaPaymentStatus::Submitted);
});

it('refunds a held payment the operator refuses, once', function (): void {
    [$user, $account] = holdCustomer('Ona Onaite');
    $payment = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-3');
    expect(holdBalance($account))->toBe(8750);

    expect(app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->admin, 'The listed company itself.'))->toBeTrue();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('LEGL')
        ->and(holdBalance($account))->toBe(10000)
        ->and(LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}:refund")->count())->toBe(1)
        ->and(holdPacs008Count())->toBe(0)
        ->and(SepaException::query()->where('type', 'screening_hit')->value('status'))->toBe(SepaException::RESOLVED);
});

it('returns the held payment again for the same idempotency key', function (): void {
    [$user, $account] = holdCustomer('Ona Onaite');
    $first = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-4');
    $again = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-4');

    expect($again->id)->toBe($first->id)
        ->and(holdBalance($account))->toBe(8750)
        ->and(SepaException::query()->where('type', 'screening_hit')->count())->toBe(1);
});

it('opens the case of a held payment that lost it in a crash', function (): void {
    [$user, $account] = holdCustomer('Ona Onaite');
    $payment = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-5');
    SepaException::query()->delete();

    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    $case = SepaException::query()->sole();
    expect($case->type)->toBe('screening_hit')
        ->and($case->sepa_payment_id)->toBe($payment->id)
        ->and($case->details['matched_name'] ?? null)->toBe('SANCTIONED PERSON');
});

it('tells the customer why a payment is held', function (): void {
    [$user, $account] = holdCustomer('Ona Onaite');
    $payment = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-6');

    $this->actingAs($user)->get('/wallet/sepa/payments/' . $payment->uuid)
        ->assertOk()
        ->assertSee('Held for a compliance check')
        ->assertSee('The money has left your balance.');
});

it('never sends a held payment of a customer who was listed meanwhile', function (): void {
    [$user, $account] = holdCustomer('Ona Onaite');
    $payment = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-payer');

    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD', 'ONA ONAITE']]);

    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'sent', $this->admin, 'The payee is another person.'))
        ->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class);
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Held)
        ->and(holdPacs008Count())->toBe(0)
        ->and(SepaScreeningClearance::query()->count())->toBe(0);
});

it('keeps the case of a held payment open until the payment is decided', function (): void {
    [$user, $account] = holdCustomer('Ona Onaite');
    holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-case');
    $case = SepaException::query()->where('type', 'screening_hit')->sole();

    expect(fn () => app(App\Domain\Sepa\Services\SepaExceptionQueue::class)->resolve($case, $this->admin, 'Done.'))
        ->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class);
    expect($case->refresh()->status)->toBe(SepaException::OPEN);
});

it('lets the stuck scan find a released payment that a crash left unsent', function (): void {
    [$user, $account] = holdCustomer('Ona Onaite');
    $payment = holdSend($user, $account, 'Sanctioned Person', SepaScheme::Sct, 'held-crash');
    $this->travel(2)->hours();

    // A release that died after taking the payment and before handing it over.
    expect($payment->moveTo(SepaPaymentStatus::Pending))->toBeTrue();

    // Its sanctions case is still open, so the operator sees it at once; the
    // stuck scan counts from the release, not from the payment's creation.
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    expect(SepaException::query()->where('type', 'stuck_pending')->count())->toBe(0)
        ->and(SepaException::query()->where('type', 'screening_hit')->value('status'))->toBe(SepaException::OPEN)
        ->and(SepaOperatorActions::outcomesFor($payment->refresh()))->toBe(['settled', 'rejected']);

    $this->travel(16)->minutes();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    expect(SepaException::query()->where('type', 'stuck_pending')->count())->toBe(1);
});
