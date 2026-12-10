<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 100000);
});

function sepaSendInstant(User $user, Account $account, string $amount = '25.00', string $name = 'Hans Muster', string $key = 'inst-k-1'): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: $name,
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: $amount,
        remittanceInfo: null,
        idempotencyKey: $key,
        scheme: SepaScheme::SctInst,
    ));
}

function sepaInstantBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

it('settles an instant payment within the same call', function (): void {
    $payment = sepaSendInstant($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Settled)
        ->and($payment->scheme)->toBe(SepaScheme::SctInst)
        ->and(sepaInstantBalance($this->account))->toBe(97500);

    $sent = SimulatorMessage::query()->where('direction', 'to_system')->firstOrFail();
    $message = app(MessageParser::class)->parseXml($sent->xml);
    assert($message instanceof Pacs008);
    expect($message->localInstrument)->toBe('INST')
        ->and($sent->xml)->toContain('<LclInstrm><Cd>INST</Cd></LclInstrm>');
});

it('writes no instant marker on an ordinary transfer', function (): void {
    app(SepaPaymentService::class)->send($this->user, new OutgoingPayment(
        accountUuid: $this->account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '5.00',
        remittanceInfo: null,
        idempotencyKey: 'sct-k-1',
    ));

    $message = app(MessageParser::class)->parseXml(SimulatorMessage::query()->where('direction', 'to_system')->firstOrFail()->xml);
    assert($message instanceof Pacs008);
    expect($message->localInstrument)->toBeNull();
});

it('rejects an instant payment within the same call and gives the money back', function (): void {
    $payment = sepaSendInstant($this->user, $this->account, name: 'REJECT AM04');

    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('AM04')
        ->and(sepaInstantBalance($this->account))->toBe(100000);
});

it('refuses an instant payment above the own limit before any debit', function (): void {
    config(['sepa.instant.max_amount' => '100.00']);

    expect(fn () => sepaSendInstant($this->user, $this->account, amount: '100.01'))
        ->toThrow(SepaPaymentRefused::class, 'This amount is above the limit for instant payments.');
    expect(SepaPayment::query()->count())->toBe(0)
        ->and(sepaInstantBalance($this->account))->toBe(100000);

    expect(sepaSendInstant($this->user, $this->account, amount: '100.00', key: 'inst-k-2')->status)->toBe(SepaPaymentStatus::Settled);
});

it('has no own limit when none is set', function (): void {
    config(['sepa.instant.max_amount' => '']);

    expect(sepaSendInstant($this->user, $this->account, amount: '999.99')->status)->toBe(SepaPaymentStatus::Settled);
});

it('leaves an unanswered instant payment submitted with its deadline', function (): void {
    $this->freezeTime();
    $payment = sepaSendInstant($this->user, $this->account, name: 'TIMEOUT');

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and($payment->metadata['instant_deadline_at'] ?? null)->toBe(now()->addSeconds(10)->toIso8601String())
        ->and(sepaInstantBalance($this->account))->toBe(97500);
});

it('refuses instant payments while the own limit is set to something that is not an amount', function (): void {
    config(['sepa.instant.max_amount' => '15 000']);

    expect(fn () => sepaSendInstant($this->user, $this->account, amount: '1.00'))
        ->toThrow(SepaPaymentRefused::class, 'This amount is above the limit for instant payments.');
    expect(sepaInstantBalance($this->account))->toBe(100000);
});
