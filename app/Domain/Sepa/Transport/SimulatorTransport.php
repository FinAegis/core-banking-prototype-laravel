<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Transport;

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\Services\MessageRegistry;
use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\ISO20022\ValueObjects\Camt056;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs004;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\ISO20022\ValueObjects\Pacs028;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaPayment;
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

    /** An instant payment to this creditor gets no answer in time. */
    private const string MAGIC_TIMEOUT = 'TIMEOUT';

    /** A payment to this creditor settles, then comes back in the next cycle. */
    private const string MAGIC_RETURN = '/^RETURN ([A-Z0-9]{4})$/';

    public function __construct(
        private readonly MessageParser $parser,
        private readonly MessageRegistry $registry,
    ) {
        if (app()->environment('production')) {
            throw new RuntimeException('The CENTROlink simulator moves no real money and never runs in production.');
        }
    }

    /**
     * An ordinary transfer waits for the next cycle. An instant payment is
     * answered inside this call, as the real system answers within seconds,
     * unless its creditor is named TIMEOUT.
     */
    public function submit(string $xml, SepaScheme $scheme): void
    {
        $row = $this->store(SimulatorMessage::TO_SYSTEM, $xml);

        if ($scheme !== SepaScheme::SctInst) {
            return;
        }

        $this->markProcessed($row);
        $answer = $this->answer($xml);

        if ($answer !== null) {
            $this->markProcessed($this->store(SimulatorMessage::FROM_SYSTEM, $answer));
            app(InboundMessageSink::class)->handle($answer);
        }
    }

    /**
     * Pay one of our IBANs from the simulated other bank. The payment reaches
     * us in the next cycle. Returns its end-to-end id.
     */
    public function deliverIncoming(string $debtorName, Iban $debtorIban, Iban $creditorIban, string $amount, ?string $remittance, SepaScheme $scheme = SepaScheme::Sct): string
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
            localInstrument: $scheme === SepaScheme::SctInst ? 'INST' : null,
        );

        $row = $this->store(SimulatorMessage::FROM_SYSTEM, $message->toXml());

        // An instant payment reaches us at once, not in the next cycle.
        if ($scheme === SepaScheme::SctInst) {
            $this->markProcessed($row);
            app(InboundMessageSink::class)->handle($message->toXml());
        }

        return $endToEndId;
    }

    /**
     * The simulated other bank recalls a payment it sent to one of our
     * customers. The camt.056 reaches us in the next cycle.
     */
    public function recallIncoming(SepaPayment $payment): void
    {
        $this->store(SimulatorMessage::FROM_SYSTEM, (new Camt056(
            messageId: 'SIM' . bin2hex(random_bytes(16)),
            creationDateTime: new DateTimeImmutable(),
            caseId: 'SIM-RCL-' . strtoupper(Str::random(12)),
            originalMessageId: $payment->message_id,
            originalMessageType: 'pacs.008.001.08',
            originalEndToEndId: $payment->end_to_end_id,
            originalUetr: $payment->uetr,
            amount: bcdiv((string) $payment->amount_cents, '100', 2),
            currency: $payment->currency,
            reasonCode: 'DUPL',
            reasonInfo: 'Sent twice by mistake.',
        ))->toXml());
    }

    /**
     * Run one settlement cycle. Returns how many messages it processed.
     */
    public function runCycle(): int
    {
        $processed = 0;

        // Payments to "RETURN <code>" settled in an earlier cycle come back now.
        $this->queueReturns();

        foreach ($this->unprocessed(SimulatorMessage::TO_SYSTEM) as $row) {
            $answer = $this->answer($row->xml);
            if ($answer !== null) {
                $this->store(SimulatorMessage::FROM_SYSTEM, $answer);
            }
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

    /**
     * The system's pacs.002 for one of our messages, or null when it gives
     * none.
     */
    private function answer(string $xml): ?string
    {
        try {
            $message = $this->parser->parseXml($xml);
        } catch (Throwable) {
            return null;
        }

        if ($message instanceof Camt056) {
            return $this->answerRecall($message);
        }

        if ($message instanceof Pacs028) {
            $message = $this->original($message->originalMessageId, $message->originalEndToEndId);
            if ($message === null) {
                return null;
            }
        } elseif (! $message instanceof Pacs008) {
            // Our pacs.002 answers to incoming payments need nothing more.
            return null;
        } elseif ($message->localInstrument === 'INST' && $message->creditorName === self::MAGIC_TIMEOUT) {
            return null;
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

        return $answer->toXml();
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

    /**
     * The simulated receiving bank answers our recall: the money comes back
     * in a pacs.004, unless the creditor's name starts with "REFUSE RECALL",
     * which refuses it with a camt.029.
     */
    private function answerRecall(Camt056 $recall): ?string
    {
        $payment = $this->original($recall->originalMessageId, $recall->originalEndToEndId);
        if ($payment === null) {
            return null;
        }

        if (str_starts_with($payment->creditorName, 'REFUSE RECALL')) {
            return (new Camt029(
                messageId: 'SIM' . bin2hex(random_bytes(16)),
                creationDateTime: new DateTimeImmutable(),
                caseId: $recall->caseId,
                originalMessageId: $payment->messageId,
                originalEndToEndId: $payment->endToEndId,
                status: 'RJCR',
                reasonCode: 'CUST',
            ))->toXml();
        }

        return (new Pacs004(
            messageId: 'SIM' . bin2hex(random_bytes(16)),
            creationDateTime: new DateTimeImmutable(),
            originalMessageId: $payment->messageId,
            originalMessageType: 'pacs.008.001.08',
            originalEndToEndId: $payment->endToEndId,
            returnedAmount: $payment->amount,
            returnedCurrency: $payment->currency,
            returnReasonCode: 'FOCR',
            returnReasonInfo: 'Returned after the recall was accepted.',
        ))->toXml();
    }

    /**
     * Send a pacs.004 for every payment to "RETURN <code>" that this
     * simulated system already settled and has not returned yet.
     */
    private function queueReturns(): void
    {
        $sent = SimulatorMessage::query()
            ->where('direction', SimulatorMessage::TO_SYSTEM)
            ->where('message_type', 'pacs.008')
            ->whereNotNull('processed_at')
            ->where('xml', 'like', '%<Cdtr><Nm>RETURN %')
            ->get();

        foreach ($sent as $row) {
            $payment = $this->parser->parseXml($row->xml);
            if (! $payment instanceof Pacs008 || preg_match(self::MAGIC_RETURN, $payment->creditorName, $m) !== 1) {
                continue;
            }

            $alreadyReturned = SimulatorMessage::query()
                ->where('direction', SimulatorMessage::FROM_SYSTEM)
                ->where('message_type', 'pacs.004')
                ->where('xml', 'like', '%<OrgnlEndToEndId>' . $payment->endToEndId . '</OrgnlEndToEndId>%')
                ->exists();
            if ($alreadyReturned) {
                continue;
            }

            $this->store(SimulatorMessage::FROM_SYSTEM, (new Pacs004(
                messageId: 'SIM' . bin2hex(random_bytes(16)),
                creationDateTime: new DateTimeImmutable(),
                originalMessageId: $payment->messageId,
                originalMessageType: 'pacs.008.001.08',
                originalEndToEndId: $payment->endToEndId,
                returnedAmount: $payment->amount,
                returnedCurrency: $payment->currency,
                returnReasonCode: $m[1],
                returnReasonInfo: 'Returned by the simulated receiving bank.',
            ))->toXml());
        }
    }

    /**
     * The payment a status inquiry asks about, as the system received it. The
     * system answers an inquiry with the payment's own outcome; a payment it
     * never saw gets no answer.
     */
    private function original(string $messageId, string $endToEndId): ?Pacs008
    {
        $rows = SimulatorMessage::query()
            ->where('direction', SimulatorMessage::TO_SYSTEM)
            ->where('message_type', 'pacs.008')
            ->where('xml', 'like', '%' . $endToEndId . '%')
            ->get();

        foreach ($rows as $row) {
            $payment = $this->parser->parseXml($row->xml);
            if (
                $payment instanceof Pacs008
                && $payment->messageId === $messageId
                && $payment->endToEndId === $endToEndId
            ) {
                return $payment;
            }
        }

        return null;
    }

    private function store(string $direction, string $xml): SimulatorMessage
    {
        return SimulatorMessage::query()->create([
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
