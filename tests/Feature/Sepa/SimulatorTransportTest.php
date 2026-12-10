<?php

declare(strict_types=1);

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Transport\CentrolinkTransport;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;

final class RecordingSink implements InboundMessageSink
{
    /** @var list<string> */
    public array $received = [];

    public function handle(string $xml): void
    {
        $this->received[] = $xml;
    }
}

beforeEach(function (): void {
    config(['sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->sink = new RecordingSink();
    $this->app->instance(InboundMessageSink::class, $this->sink);
});

function simulatorOutgoing(string $creditorName, string $creditorIban): string
{
    return (new Pacs008(
        messageId: 'FAE' . bin2hex(random_bytes(8)),
        creationDateTime: new DateTimeImmutable(),
        numberOfTransactions: 1,
        settlementMethod: 'CLRG',
        instructingAgentBic: 'FINALT21XXX',
        instructedAgentBic: 'COBADEFFXXX',
        endToEndId: 'E2E-' . bin2hex(random_bytes(4)),
        uetr: (string) Illuminate\Support\Str::uuid(),
        amount: '25.00',
        currency: 'EUR',
        debtorName: 'Ona Onaite',
        debtorIban: 'LT121000011101001000',
        creditorName: $creditorName,
        creditorIban: $creditorIban,
    ))->toXml();
}

/** @return list<Pacs002> */
function simulatorAnswers(RecordingSink $sink): array
{
    return array_values(array_filter(
        array_map(fn (string $xml): object => app(MessageParser::class)->parseXml($xml), $sink->received),
        fn (object $m): bool => $m instanceof Pacs002,
    ));
}

it('stores what we send and answers a valid transfer with ACSC', function (): void {
    $transport = app(SimulatorTransport::class);
    $transport->submit(simulatorOutgoing('Hans Muster', 'DE89370400440532013000'), SepaScheme::Sct);

    expect(SimulatorMessage::query()->where('direction', 'to_system')->count())->toBe(1)
        ->and($transport->runCycle())->toBeGreaterThan(0);

    $answers = simulatorAnswers($this->sink);
    expect($answers)->toHaveCount(1)
        ->and($answers[0]->transactionStatuses[0]['status'])->toBe('ACSC');
});

it('rejects a transfer to an invalid IBAN with AC01', function (): void {
    $transport = app(SimulatorTransport::class);
    $transport->submit(simulatorOutgoing('Hans Muster', 'DE00370400440532013000'), SepaScheme::Sct);
    $transport->runCycle();

    $status = simulatorAnswers($this->sink)[0]->transactionStatuses[0];
    expect($status['status'])->toBe('RJCT')->and($status['reason_code'] ?? null)->toBe('AC01');
});

it('rejects the magic name with AC04', function (): void {
    $transport = app(SimulatorTransport::class);
    $transport->submit(simulatorOutgoing('REJECT AC04', 'DE89370400440532013000'), SepaScheme::Sct);
    $transport->runCycle();

    $status = simulatorAnswers($this->sink)[0]->transactionStatuses[0];
    expect($status['status'])->toBe('RJCT')->and($status['reason_code'] ?? null)->toBe('AC04');
});

it('processes each message once', function (): void {
    $transport = app(SimulatorTransport::class);
    $transport->submit(simulatorOutgoing('Hans Muster', 'DE89370400440532013000'), SepaScheme::Sct);
    $transport->runCycle();

    expect($transport->runCycle())->toBe(0)
        ->and($this->sink->received)->toHaveCount(1);
});

it('delivers a payment from the other bank to us', function (): void {
    $transport = app(SimulatorTransport::class);
    $ours = Iban::lithuanian('12345', '00000000007');

    $endToEndId = $transport->deliverIncoming('Petras Petraitis', Iban::fromString('DE89370400440532013000'), $ours, '40.00', 'Rent');
    $transport->runCycle();

    $message = app(MessageParser::class)->parseXml($this->sink->received[0]);
    assert($message instanceof Pacs008);
    expect($message->endToEndId)->toBe($endToEndId)
        ->and($message->creditorIban)->toBe($ours->value())
        ->and($message->amount)->toBe('40.00');
});

it('never runs in production', function (): void {
    $this->app['env'] = 'production';

    try {
        app(SimulatorTransport::class);
    } finally {
        $this->app['env'] = 'testing';
    }
})->throws(RuntimeException::class);

it('refuses to send through an unconfigured CENTROlink connection', function (): void {
    try {
        app(CentrolinkTransport::class)->submit('<xml/>', SepaScheme::Sct);
        $this->fail('Expected a TransportException.');
    } catch (TransportException $e) {
        expect($e->notSent())->toBeTrue()
            ->and($e->getMessage())->toContain('not configured');
    }
});

it('binds the transport named in the configuration', function (): void {
    config(['sepa.transport' => 'simulator']);
    expect(app(App\Domain\Sepa\Contracts\SepaTransport::class))->toBeInstanceOf(SimulatorTransport::class);

    config(['sepa.transport' => 'centrolink']);
    expect(app(App\Domain\Sepa\Contracts\SepaTransport::class))->toBeInstanceOf(CentrolinkTransport::class);
});

it('runs the cycle command only while SEPA is on with the simulator', function (): void {
    app(SimulatorTransport::class)->submit(simulatorOutgoing('Hans Muster', 'DE89370400440532013000'), SepaScheme::Sct);

    config(['sepa.enabled' => false]);
    $this->artisan('sepa:simulator-cycle')->assertSuccessful();
    expect($this->sink->received)->toBeEmpty();

    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator']);
    $this->artisan('sepa:simulator-cycle')->assertSuccessful();
    expect($this->sink->received)->toHaveCount(1);
});
