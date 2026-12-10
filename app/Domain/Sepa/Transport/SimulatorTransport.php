<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Transport;

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\Services\MessageRegistry;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\ValueObjects\Iban;
use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * A stand-in for CENTROlink, for the demo and tests. It moves no real money.
 *
 * Each cycle it answers every credit transfer we sent with a pacs.002:
 * accepted and settled (ACSC), or rejected (RJCT) with AC01 when the
 * creditor IBAN is not a valid SEPA IBAN. A creditor named "REJECT <code>"
 * is rejected with that code, so a demo can show a rejection. It then hands
 * every message for us (its answers and the payments of the simulated other
 * bank) to the InboundMessageSink.
 */
final class SimulatorTransport implements SepaTransport
{
    private const string MAGIC_REJECT = '/^REJECT ([A-Z0-9]{4})$/';

    public function __construct(
        private readonly MessageParser $parser,
        private readonly MessageRegistry $registry,
    ) {
        if (app()->environment('production')) {
            throw new RuntimeException('The CENTROlink simulator moves no real money and never runs in production.');
        }
    }

    public function submit(string $xml, SepaScheme $scheme): void
    {
        $this->store(SimulatorMessage::TO_SYSTEM, $xml);
    }

    /**
     * Pay one of our IBANs from the simulated other bank. The payment reaches
     * us in the next cycle. Returns its end-to-end id.
     */
    public function deliverIncoming(string $debtorName, Iban $debtorIban, Iban $creditorIban, string $amount, ?string $remittance): string
    {
        $endToEndId = 'SIM-' . strtoupper(Str::random(20));

        $message = new Pacs008(
            messageId: 'SIM' . bin2hex(random_bytes(16)),
            creationDateTime: new DateTimeImmutable(),
            numberOfTransactions: 1,
            settlementMethod: 'CLRG',
            instructingAgentBic: (string) config('sepa.simulator.counterparty_bic', 'SIMULTXXXXX'),
            instructedAgentBic: (string) config('sepa.participant_bic', ''),
            endToEndId: $endToEndId,
            uetr: (string) Str::uuid(),
            amount: $amount,
            currency: 'EUR',
            debtorName: $debtorName,
            debtorIban: $debtorIban->value(),
            creditorName: '',
            creditorIban: $creditorIban->value(),
            remittanceInfo: $remittance,
        );

        $this->store(SimulatorMessage::FROM_SYSTEM, $message->toXml());

        return $endToEndId;
    }

    /**
     * Run one settlement cycle. Returns how many messages it processed.
     */
    public function runCycle(): int
    {
        $processed = 0;

        foreach ($this->unprocessed(SimulatorMessage::TO_SYSTEM) as $row) {
            $this->answer($row->xml);
            $this->markProcessed($row);
            $processed++;
        }

        foreach ($this->unprocessed(SimulatorMessage::FROM_SYSTEM) as $row) {
            // Mark first, so a failing handler never makes the system deliver
            // the same message twice in a row.
            $this->markProcessed($row);
            app(InboundMessageSink::class)->handle($row->xml);
            $processed++;
        }

        return $processed;
    }

    private function answer(string $xml): void
    {
        try {
            $message = $this->parser->parseXml($xml);
        } catch (Throwable) {
            return;
        }

        // Our pacs.002 answers to incoming payments need nothing more.
        if (! $message instanceof Pacs008) {
            return;
        }

        [$status, $reason] = $this->decide($message);

        $statusLine = ['original_end_to_end_id' => $message->endToEndId, 'status' => $status];
        if ($reason !== null) {
            $statusLine['reason_code'] = $reason;
        }

        $answer = new Pacs002(
            messageId: 'SIM' . bin2hex(random_bytes(16)),
            creationDateTime: new DateTimeImmutable(),
            originalMessageId: $message->messageId,
            originalMessageType: 'pacs.008.001.08',
            groupStatus: $status,
            transactionStatuses: [$statusLine],
        );

        $this->store(SimulatorMessage::FROM_SYSTEM, $answer->toXml());
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function decide(Pacs008 $message): array
    {
        if (preg_match(self::MAGIC_REJECT, $message->creditorName, $m) === 1) {
            return ['RJCT', $m[1]];
        }

        try {
            Iban::fromString($message->creditorIban);
        } catch (InvalidArgumentException) {
            return ['RJCT', 'AC01'];
        }

        return ['ACSC', null];
    }

    private function store(string $direction, string $xml): void
    {
        SimulatorMessage::query()->create([
            'direction'    => $direction,
            'message_type' => (string) ($this->registry->detectMessageType($xml) ?? 'unknown'),
            'xml'          => $xml,
        ]);
    }

    /**
     * @return iterable<SimulatorMessage>
     */
    private function unprocessed(string $direction): iterable
    {
        return SimulatorMessage::query()->where('direction', $direction)->whereNull('processed_at')->orderBy('id')->get();
    }

    private function markProcessed(SimulatorMessage $row): void
    {
        SimulatorMessage::query()->whereKey($row->id)->update(['processed_at' => now()]);
    }
}
