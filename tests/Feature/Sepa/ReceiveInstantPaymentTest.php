<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->account = Account::factory()->create();
    LedgerBalances::seed($this->account->uuid, 'EUR', 0);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account);
});

it('credits an incoming instant payment within the same call', function (): void {
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Petras Petraitis',
        Iban::fromString('DE89370400440532013000'),
        $this->iban,
        '40.00',
        'Rent',
        SepaScheme::SctInst,
    );

    $payment = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
    expect($payment->status)->toBe(SepaPaymentStatus::Credited)
        ->and($payment->scheme)->toBe(SepaScheme::SctInst)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(4000);

    $answers = SimulatorMessage::query()->where('direction', 'to_system')->where('message_type', 'pacs.002')->get()
        ->map(fn (SimulatorMessage $m): object => app(MessageParser::class)->parseXml($m->xml));
    expect($answers)->toHaveCount(1);
    $answer = $answers->first();
    assert($answer instanceof Pacs002);
    expect($answer->transactionStatuses[0]['status'])->toBe('ACSC')
        ->and($answer->transactionStatuses[0]['original_end_to_end_id'])->toBe($endToEndId);
});

it('keeps an ordinary incoming transfer for the next cycle', function (): void {
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming('Petras Petraitis', Iban::fromString('DE89370400440532013000'), $this->iban, '40.00', 'Rent');

    expect(SepaPayment::query()->where('end_to_end_id', $endToEndId)->exists())->toBeFalse();

    app(SimulatorTransport::class)->runCycle();

    $payment = SepaPayment::query()->where('end_to_end_id', $endToEndId)->firstOrFail();
    expect($payment->scheme)->toBe(SepaScheme::Sct)
        ->and($payment->status)->toBe(SepaPaymentStatus::Credited);
});
