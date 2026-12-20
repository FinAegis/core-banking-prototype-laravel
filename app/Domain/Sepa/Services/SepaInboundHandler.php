<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\ISO20022\ValueObjects\Camt053;
use App\Domain\ISO20022\ValueObjects\Camt056;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs004;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Contracts\SettlesInstantLater;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Screening\CounterpartyCountry;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Takes the messages the payment system sends us: status reports (pacs.002)
 * returns (pacs.004) and recall answers (camt.029) for the transfers we
 * sent, recalls (camt.056) of the transfers we received, and credit transfers
 * (pacs.008, ordinary or instant) from other banks to our customers, and
 * the daily statement (camt.053), which goes to reconciliation.
 *
 * An incoming transfer is recorded once per (message id, end-to-end id),
 * credited with the ledger reference sepa:in:{message_id}:{end_to_end_id},
 * and answered with a pacs.002: ACSC, or RJCT with AC01 (no such account),
 * AC06 (account frozen), AM03 (not euro) or AM12 (amount not valid).
 */
final class SepaInboundHandler implements InboundMessageSink
{
    public const string BANNED_NOTE = 'The payment was refused under the Annex XIX transaction ban (RR04), so no money was taken and nothing is frozen. Check the match. Record on its task under SEPA sanctions reports whether the attempt is reported to the authority.';

    private const string FROZEN_NOTE = 'The payment is frozen and is not on the customer\'s balance. Its report task is under SEPA sanctions reports. Release it only after clearance (sepa:decide credited); never send it back without the authority\'s permission.';

    public function __construct(
        private readonly MessageParser $parser,
        private readonly SepaPaymentService $payments,
        private readonly IbanAllocator $ibans,
        private readonly LedgerPostingService $ledger,
        private readonly SepaTransport $transport,
        private readonly SepaRecallService $recalls,
        private readonly SepaExceptionQueue $exceptions,
        private readonly SepaReconciliationService $reconciliation,
        private readonly ScreeningGate $screening,
        private readonly CustomerScreening $customers,
        private readonly ScreeningClearances $clearances,
    ) {
    }

    public function handle(string $xml): void
    {
        try {
            $message = $this->parser->parseXml($xml);
        } catch (Throwable $e) {
            Log::warning('SEPA: an incoming message could not be read.', ['error' => $e->getMessage()]);

            return;
        }

        if ($message instanceof Pacs002) {
            foreach ($message->transactionStatuses as $status) {
                $this->payments->applyStatus(
                    $message->originalMessageId,
                    (string) $status['original_end_to_end_id'],
                    (string) $status['status'],
                    isset($status['reason_code']) ? (string) $status['reason_code'] : null,
                );
            }

            return;
        }

        if ($message instanceof Camt053) {
            $this->reconciliation->reconcile($message);

            return;
        }

        if ($message instanceof Camt056) {
            $this->recalls->receive($message);

            return;
        }

        if ($message instanceof Camt029) {
            $this->recalls->applyAnswer($message);

            return;
        }

        if ($message instanceof Pacs004) {
            $cents = $message->returnedCurrency === 'EUR' ? $this->cents($message->returnedAmount) : null;
            $this->payments->applyReturn($message->originalMessageId, $message->originalEndToEndId, $cents ?? 0, $message->returnReasonCode, $message->messageId);

            return;
        }

        if ($message instanceof Pacs008) {
            $this->receive($message);
        }
    }

    private function receive(Pacs008 $message): void
    {
        $found = $this->accountFor($message->creditorIban);
        $payment = $this->record($message, $found, $this->cents($message->amount) ?? 0);
        if (! $payment instanceof SepaPayment) {
            return;
        }

        // Decide from the stored row, never from a repeat's own content: a
        // repeat that finishes a half-handled payment must book exactly what
        // the first delivery recorded.
        $account = $payment->account_uuid !== null
            ? Account::query()->withoutGlobalScopes()->where('uuid', $payment->account_uuid)->first()
            : null;

        // A repeat of a payment whose credit was already booked only
        // finishes it. Screening or a reject now would leave the customer
        // money from a payment we answered with a rejection.
        if ($this->ledger->find("sepa:in:{$payment->message_id}:{$payment->end_to_end_id}") !== null) {
            if ($payment->moveTo(SepaPaymentStatus::Credited, ['settled_at' => now()]) && $payment->scheme === SepaScheme::Sct) {
                $this->answer($payment, 'ACSC', null);
            }

            return;
        }

        // An instant payment we already accepted is credited once it settles
        // (settleAcceptedInstant). A repeat neither screens it again nor sends
        // a second answer.
        if ($this->awaitsSettlement($payment)) {
            return;
        }

        // Screening comes before any credit or answer. Without an answer the
        // payment is rejected (MS03) rather than credited unchecked. A hit is
        // frozen: EU sanctions rules forbid making money available to a
        // listed person, and sending it back would do exactly that. A payment
        // already marked as a hit is never screened again: a changed list
        // must not credit it. A payment we cannot read (not euro, no amount)
        // never settles, so it is rejected even on a hit.
        //
        // Our customer is checked first (their stored daily result). The
        // other party and the purpose text are then checked one by one, except
        // for an instant payment from a bank in the European Union: its own
        // bank checks it (Regulation (EU) No 260/2012, Article 5d(2); legal
        // review of 2026-12-18, point M3). A bank in a blocked country counts
        // as a hit whatever the names (point M9). The bank's country is the
        // debtor IBAN's: the message we store names no debtor bank.
        $hit = self::sanctionsHit($payment);
        $unavailable = false;
        if ($hit === null && $account instanceof Account) {
            [$hit, $unavailable] = $this->screenCustomer($account);
        }
        // The payer's bank: the IBAN, and the BIC of the bank that sent it.
        // A blocked country needs no list, so it counts even when our
        // customer cannot be screened now.
        $bic = $payment->metadata['instructing_agent_bic'] ?? null;
        $countries = CounterpartyCountry::of($payment->debtor_iban, is_string($bic) ? $bic : null);
        $blocked = CounterpartyCountry::blocked($countries);
        // A transaction ban refuses the money, an asset freeze keeps it. The
        // freeze wins, so a ban hit still lets the other checks run (point
        // S3): returning money to a listed payer would make it available.
        if (($hit === null || self::isBan($hit)) && $blocked !== null) {
            $hit = CounterpartyCountry::measureHit($blocked);
        }
        if (($hit === null || self::isBan($hit)) && ! $unavailable && ($payment->scheme !== SepaScheme::SctInst || ! CounterpartyCountry::instantScreeningBanned($countries))) {
            $screened = $this->screening->check(new ScreeningSubject(
                'incoming',
                $payment->debtor_name,
                $payment->debtor_iban,
                $payment->amount_cents,
                $payment->remittance_info,
                null,
                $this->clearances->keysFor(ScreeningClearances::counterpartyKey($payment->debtor_iban, $payment->debtor_name)),
            ));
            if ($screened->outcome === ScreeningResult::HIT && ($hit === null || ! ManualDesignations::isTransactionBan($screened->listName))) {
                $hit = ['list' => $screened->listName, 'matched_name' => $screened->matchedName, 'entity_key' => $screened->entityKey, 'kind' => 'counterparty', 'via' => $screened->via];
            }
            $unavailable = $hit === null && $screened->outcome === ScreeningResult::UNAVAILABLE;
        }

        $reason = match (true) {
            $payment->currency !== 'EUR'  => 'AM03',
            $payment->amount_cents <= 0   => 'AM12',
            $hit !== null                 => null,
            $unavailable                  => 'MS03',
            ! $account instanceof Account => 'AC01',
            $account->frozen              => 'AC06',
            default                       => null,
        };

        if ($reason === null && $hit !== null) {
            if (self::isBan($hit)) {
                $this->refuseBanned($payment, $hit);
            } else {
                $this->freeze($payment, $hit);
            }

            return;
        }

        if ($reason !== null) {
            if ($payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => $reason, 'rejected_at' => now()])) {
                $this->answer($payment, 'RJCT', $reason);
            }

            return;
        }

        assert($account instanceof Account);

        // An instant payment is credited only after our positive answer went
        // out: without it the system rejects the payment after its time
        // limit and the money never reaches us.
        if ($payment->scheme === SepaScheme::SctInst) {
            $sent = $this->answer($payment, 'ACSC', null);
            if ($sent === false) {
                $payment->moveTo(SepaPaymentStatus::Rejected, ['rejected_at' => now()]);

                return;
            }
            if ($sent === null) {
                // It may have reached the system. The payment stays received
                // and uncredited, and the operator checks it from the case.
                return;
            }

            // Some systems settle an accepted payment a moment later and say
            // so. Until then the customer is not credited.
            if ($this->transport instanceof SettlesInstantLater && ! $this->transport->isInstantSettled($payment)) {
                $payment->mergeMetadata(['instant_accepted_at' => now()->toIso8601String()]);

                return;
            }

            $this->credit($payment, $account);
            $payment->moveTo(SepaPaymentStatus::Credited, ['settled_at' => now()]);

            return;
        }

        $this->credit($payment, $account);

        if ($payment->moveTo(SepaPaymentStatus::Credited, ['settled_at' => now()])) {
            $this->answer($payment, 'ACSC', null);
        }
    }

    /**
     * The stored check of the customer who owns the account: a hit when they
     * are blocked, or "unavailable" when they could not be checked.
     *
     * @return array{0: array<string, mixed>|null, 1: bool}
     */
    private function screenCustomer(Account $account): array
    {
        $owner = User::query()->where('uuid', $account->user_uuid)->first();
        if (! $owner instanceof User) {
            return [null, true];
        }

        $status = $this->customers->status($owner);
        if ($status === CustomerScreening::BLOCKED) {
            // The row that blocks: the holder's own, or that of the owner of
            // the holder's business (point M5).
            $row = CustomerScreening::blockingRow($owner);

            return [[
                'list'         => $row?->list_name,
                'matched_name' => $row?->matched_name,
                'entity_key'   => $row?->entity_key,
                'kind'         => 'customer',
            ] + ($row !== null && $row->user_id !== $owner->id ? ['business_owner_id' => $row->user_id] : []), false];
        }

        return [null, $status !== CustomerScreening::CLEAR];
    }

    /**
     * The sanctions hit recorded on this payment, if any.
     *
     * @return array<string, mixed>|null
     */
    public static function sanctionsHit(SepaPayment $payment): ?array
    {
        $hit = $payment->metadata['sanctions_hit'] ?? null;

        return is_array($hit) ? $hit : null;
    }

    /**
     * Accept the payment from the system, so the money reaches our position,
     * but book nothing on the customer's balance. The compliance officer
     * reports it and decides; only a release (sepa:decide credited) books it.
     * The hit is recorded on the payment and the case opened before any
     * answer leaves, so a crash cannot lose either.
     *
     * @param array<string, mixed> $hit
     */
    private function freeze(SepaPayment $payment, array $hit): void
    {
        $case = $this->openHitCase($payment, $hit);

        // An ordinary transfer is already in settlement: it is frozen, then
        // accepted, and an answer that fails is sent again from its own case.
        if ($payment->scheme === SepaScheme::Sct) {
            if ($payment->moveTo(SepaPaymentStatus::Frozen, ['settled_at' => now()])) {
                $this->answer($payment, 'ACSC', null);
                $this->exceptions->note($case, self::FROZEN_NOTE);
            }

            return;
        }

        $sent = $this->answer($payment, 'ACSC', null);
        if ($sent === false) {
            // Our acceptance never left: the system rejects the payment after
            // its time limit and the money never reaches us.
            $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'RR04', 'rejected_at' => now()]);
            $this->exceptions->note($case, 'Our acceptance was not sent, so the payment did not reach us. Report the attempt to the authority on its task under SEPA sanctions reports.');
        } elseif ($sent === true) {
            $payment->moveTo(SepaPaymentStatus::Frozen, ['settled_at' => now()]);
            $this->exceptions->note($case, self::FROZEN_NOTE);
        } else {
            $this->exceptions->note($case, 'It is not known whether our acceptance reached the system. If the statement shows the money, freeze the payment (sepa:decide frozen); if not, reject it. Never credit it.');
        }
    }

    /**
     * Refuse a payment that hit only the Annex XIX transaction ban (legal
     * review point S3). No transaction may run with the entity, so the
     * money is neither credited nor kept: the payment is rejected with
     * RR04 before our acceptance. The hit is recorded and the case opened
     * first, so the report task sees it.
     *
     * @param array<string, mixed> $hit
     */
    private function refuseBanned(SepaPayment $payment, array $hit): void
    {
        $case = $this->openHitCase($payment, $hit);
        if ($payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'RR04', 'rejected_at' => now()])) {
            $this->answer($payment, 'RJCT', 'RR04');
        }
        $this->exceptions->note($case, self::BANNED_NOTE);
    }

    /**
     * Whether a hit comes only from the Annex XIX transaction ban.
     *
     * @param array<string, mixed> $hit
     */
    public static function isBan(array $hit): bool
    {
        return ManualDesignations::isTransactionBan($hit['list'] ?? null);
    }

    /**
     * Record the hit on the payment and open its case.
     *
     * @param array<string, mixed> $hit
     */
    private function openHitCase(SepaPayment $payment, array $hit): SepaException
    {
        if (self::sanctionsHit($payment) === null) {
            $payment->mergeMetadata(['sanctions_hit' => $hit]);
        }

        return $this->exceptions->open('screening_hit', $payment, [
            'direction'    => 'incoming',
            'name'         => $payment->debtor_name,
            'iban'         => $payment->debtor_iban,
            'amount'       => bcdiv((string) $payment->amount_cents, '100', 2),
            'list'         => $hit['list'] ?? null,
            'matched_name' => $hit['matched_name'] ?? null,
            'kind'         => $hit['kind'] ?? 'counterparty',
            'via'          => $hit['via'] ?? null,
        ] + array_filter([
            'entity_key'        => $hit['entity_key'] ?? null,
            'business_owner_id' => $hit['business_owner_id'] ?? null,
        ], fn ($value): bool => $value !== null));
    }

    /**
     * Credit a received instant payment that we accepted earlier and that the
     * transport now reports as settled. Returns true when the payment is
     * credited (now or before), false when it does not wait for this, for
     * example because it was frozen or rejected. The ledger reference is the
     * same as for any incoming payment, so a repeat books nothing more.
     */
    public function settleAcceptedInstant(SepaPayment $payment): bool
    {
        $payment->refresh();
        if ($payment->status === SepaPaymentStatus::Credited) {
            return true;
        }
        if (! $this->awaitsSettlement($payment)) {
            return false;
        }

        $account = $payment->account_uuid !== null
            ? Account::query()->withoutGlobalScopes()->where('uuid', $payment->account_uuid)->first()
            : null;
        if (! $account instanceof Account) {
            $this->exceptions->openOnce('instant_settle_failed', $payment, ['error' => 'The account of this payment no longer exists.']);

            return false;
        }

        $this->credit($payment, $account);
        $payment->moveTo(SepaPaymentStatus::Credited, ['settled_at' => now()]);

        return true;
    }

    private function awaitsSettlement(SepaPayment $payment): bool
    {
        return $payment->status === SepaPaymentStatus::Received
            && $payment->scheme === SepaScheme::SctInst
            && is_string($payment->metadata['instant_accepted_at'] ?? null);
    }

    private function credit(SepaPayment $payment, Account $account): void
    {
        $this->ledger->post(new PostingRequest(
            reference: "sepa:in:{$payment->message_id}:{$payment->end_to_end_id}",
            kind: 'deposit',
            legs: [new PostingLeg($account->uuid, 'EUR', $payment->amount_cents, 'deposit', 'SEPA transfer from ' . mb_substr($payment->debtor_name, 0, 100))],
            metadata: ['sepa_payment' => $payment->uuid],
        ));
    }

    /**
     * Record the incoming payment once. Returns null when it was already
     * handled; returns the row still in received when an earlier attempt
     * stopped before the end, so this one finishes it.
     */
    private function record(Pacs008 $message, ?Account $account, int $cents): ?SepaPayment
    {
        try {
            return SepaPayment::open([
                'uuid'            => (string) Str::uuid(),
                'direction'       => SepaDirection::Incoming,
                'scheme'          => $message->localInstrument === 'INST' ? SepaScheme::SctInst : SepaScheme::Sct,
                'status'          => SepaPaymentStatus::Received,
                'account_uuid'    => $account?->uuid,
                'user_id'         => $account instanceof Account ? User::query()->where('uuid', $account->user_uuid)->value('id') : null,
                'amount_cents'    => $cents,
                'currency'        => mb_substr($message->currency, 0, 3),
                'debtor_name'     => mb_substr($message->debtorName, 0, 140),
                'debtor_iban'     => mb_substr($message->debtorIban, 0, 34),
                'creditor_name'   => mb_substr($message->creditorName, 0, 140),
                'creditor_iban'   => mb_substr($message->creditorIban, 0, 34),
                'creditor_bic'    => null,
                'remittance_info' => $message->remittanceInfo !== null ? mb_substr($message->remittanceInfo, 0, 140) : null,
                'end_to_end_id'   => mb_substr($message->endToEndId, 0, 35),
                'message_id'      => mb_substr($message->messageId, 0, 35),
                'uetr'            => mb_substr($message->uetr, 0, 36),
                'metadata'        => ['instructing_agent_bic' => $message->instructingAgentBic],
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = SepaPayment::query()
                ->where('direction', SepaDirection::Incoming->value)
                ->where('message_id', mb_substr($message->messageId, 0, 35))
                ->where('end_to_end_id', mb_substr($message->endToEndId, 0, 35))
                ->first();

            return $existing instanceof SepaPayment && $existing->status === SepaPaymentStatus::Received ? $existing : null;
        }
    }

    private function accountFor(string $iban): ?Account
    {
        try {
            return $this->ibans->accountFor(Iban::fromString($iban));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function cents(string $amount): ?int
    {
        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $amount) !== 1 || ! is_numeric($amount)) {
            return null;
        }

        $cents = (int) bcmul($amount, '100', 0);

        return $cents > 0 ? $cents : null;
    }

    /**
     * Send our status answer. Returns true when it was sent, false when it
     * certainly was not, and null when it is not known; the last two open an
     * answer_not_sent case.
     */
    private function answer(SepaPayment $payment, string $status, ?string $reason): ?bool
    {
        $line = ['original_end_to_end_id' => $payment->end_to_end_id, 'status' => $status];
        if ($reason !== null) {
            $line['reason_code'] = $reason;
        }

        $report = new Pacs002(
            messageId: 'FAE' . bin2hex(random_bytes(16)),
            creationDateTime: new DateTimeImmutable(),
            originalMessageId: $payment->message_id,
            originalMessageType: 'pacs.008.001.08',
            groupStatus: $status,
            transactionStatuses: [$line],
        );

        try {
            $this->transport->submit($report->toXml(), $payment->scheme);

            return true;
        } catch (Throwable $e) {
            // The money is already decided; the system still needs our answer,
            // so an operator sends it again from the case.
            Log::error('SEPA: the status answer to an incoming transfer could not be sent.', [
                'message_id'    => $payment->message_id,
                'end_to_end_id' => $payment->end_to_end_id,
                'error'         => $e->getMessage(),
            ]);
            $notSent = $e instanceof TransportException && $e->notSent();
            $this->exceptions->open('answer_not_sent', $payment, [
                'xml'     => $report->toXml(),
                'outcome' => $notSent ? 'not_sent' : 'unknown',
                'error'   => mb_substr($e->getMessage(), 0, 500),
            ]);

            return $notSent ? false : null;
        }
    }
}
