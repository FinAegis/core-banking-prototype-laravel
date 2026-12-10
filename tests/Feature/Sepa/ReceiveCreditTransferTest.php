<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaInboundHandler;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use Illuminate\Support\Facades\Log;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->account = Account::factory()->create();
    LedgerBalances::seed($this->account->uuid, 'EUR', 0);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account);
});

function sepaIncoming(Iban $to, string $amount = '40.00'): string
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming('Petras Petraitis', Iban::fromString('DE89370400440532013000'), $to, $amount, 'Rent');
    app(SimulatorTransport::class)->runCycle();

    return $endToEndId;
}

/** @return array<int, Pacs002> */
function sepaAnswersToSystem(): array
{
    return SimulatorMessage::query()->where('direction', 'to_system')->get()
        ->map(fn (SimulatorMessage $m): object => app(MessageParser::class)->parseXml($m->xml))
        ->filter(fn (object $m): bool => $m instanceof Pacs002)
        ->values()->all();

}

function sepaEurBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

it('credits a payment to one of our IBANs and answers ACSC', function (): void {
    $endToEndId = sepaIncoming($this->iban);

    $payment = SepaPayment::query()->where('end_to_end_id', $endToEndId)->firstOrFail();
    expect($payment->direction)->toBe(SepaDirection::Incoming)
        ->and($payment->status)->toBe(SepaPaymentStatus::Credited)
        ->and($payment->amount_cents)->toBe(4000)
        ->and($payment->remittance_info)->toBe('Rent')
        ->and(sepaEurBalance($this->account))->toBe(4000);

    $answers = sepaAnswersToSystem();
    expect($answers)->toHaveCount(1)
        ->and($answers[0]->transactionStatuses[0]['status'])->toBe('ACSC')
        ->and($answers[0]->transactionStatuses[0]['original_end_to_end_id'])->toBe($endToEndId);
});

it('credits the same message once', function (): void {
    sepaIncoming($this->iban);
    $xml = SimulatorMessage::query()->where('direction', 'from_system')->orderBy('id')->firstOrFail()->xml;

    app(SepaInboundHandler::class)->handle($xml);

    expect(sepaEurBalance($this->account))->toBe(4000)
        ->and(SepaPayment::query()->where('direction', 'incoming')->count())->toBe(1);
});

it('rejects an unknown IBAN with AC01', function (): void {
    $endToEndId = sepaIncoming(Iban::lithuanian('12345', '99999999999'));

    $payment = SepaPayment::query()->where('end_to_end_id', $endToEndId)->firstOrFail();
    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('AC01')
        ->and(LedgerPosting::query()->where('reference', 'like', 'sepa:in:%')->count())->toBe(0)
        ->and(sepaAnswersToSystem()[0]->transactionStatuses[0]['reason_code'] ?? null)->toBe('AC01');
});

it('rejects a frozen account with AC06', function (): void {
    Account::query()->where('uuid', $this->account->uuid)->update(['frozen' => true]);

    $endToEndId = sepaIncoming($this->iban);

    $payment = SepaPayment::query()->where('end_to_end_id', $endToEndId)->firstOrFail();
    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('AC06')
        ->and(sepaEurBalance($this->account))->toBe(0);
});

it('rejects a payment in another currency with AM03', function (): void {
    $xml = (new Pacs008(
        messageId: 'SIMX1',
        creationDateTime: new DateTimeImmutable(),
        numberOfTransactions: 1,
        settlementMethod: 'CLRG',
        instructingAgentBic: 'SIMULTXXXXX',
        instructedAgentBic: 'FINALT21XXX',
        endToEndId: 'E2E-USD',
        uetr: '3f1c2b4a-1d2e-4f5a-8b6c-7d8e9f0a1b2c',
        amount: '40.00',
        currency: 'USD',
        debtorName: 'Petras',
        debtorIban: 'DE89370400440532013000',
        creditorName: '',
        creditorIban: $this->iban->value(),
    ))->toXml();

    app(SepaInboundHandler::class)->handle($xml);

    expect(SepaPayment::query()->where('end_to_end_id', 'E2E-USD')->firstOrFail()->reason_code)->toBe('AM03')
        ->and(sepaEurBalance($this->account))->toBe(0);
});

it('logs a malformed message and changes nothing', function (): void {
    $log = Log::spy();

    app(SepaInboundHandler::class)->handle('<Document><broken');

    $log->shouldHaveReceived('warning')->once();
    expect(SepaPayment::query()->count())->toBe(0);
});

it('finishes a half-handled incoming payment from the stored row', function (): void {
    SepaPayment::query()->create([
        'uuid'          => (string) Illuminate\Support\Str::uuid(), 'direction' => 'incoming', 'scheme' => 'sct', 'status' => 'received',
        'account_uuid'  => $this->account->uuid, 'amount_cents' => 4000, 'currency' => 'EUR',
        'debtor_name'   => 'Petras', 'debtor_iban' => 'DE89370400440532013000', 'creditor_name' => '',
        'creditor_iban' => $this->iban->value(), 'end_to_end_id' => 'E2E-HALF', 'message_id' => 'SIMHALF',
        'uetr'          => '3f1c2b4a-1d2e-4f5a-8b6c-7d8e9f0a1b2c', 'metadata' => [],
    ]);
    $other = Account::factory()->create();
    LedgerBalances::seed($other->uuid, 'EUR', 0);

    $xml = (new Pacs008(
        messageId: 'SIMHALF',
        creationDateTime: new DateTimeImmutable(),
        numberOfTransactions: 1,
        settlementMethod: 'CLRG',
        instructingAgentBic: 'SIMULTXXXXX',
        instructedAgentBic: 'FINALT21XXX',
        endToEndId: 'E2E-HALF',
        uetr: '3f1c2b4a-1d2e-4f5a-8b6c-7d8e9f0a1b2c',
        amount: '99.00',
        currency: 'EUR',
        debtorName: 'Petras',
        debtorIban: 'DE89370400440532013000',
        creditorName: '',
        creditorIban: app(IbanAllocator::class)->forAccount($other)->value(),
    ))->toXml();

    app(SepaInboundHandler::class)->handle($xml);

    expect(sepaEurBalance($this->account))->toBe(4000)
        ->and(sepaEurBalance($other))->toBe(0)
        ->and(SepaPayment::query()->where('message_id', 'SIMHALF')->firstOrFail()->status)->toBe(SepaPaymentStatus::Credited);
});
